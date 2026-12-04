<?php

namespace Apple;

class AppleCommandController extends \MobileDeviceCommandControllerBase {

	private $vpp;
	private $debug;

	function __construct(\DatabaseController $db, bool $debug=false) {
		$this->db = $db;
		$this->vpp = new VolumePurchaseProgram($db);
		$this->debug = $debug;
	}

	function syncAppsProfiles(\Models\MobileDevice $md) {
		$force = false;
		if($this->iosProfiles($md)) $force = true;
		if($this->iosAppInstalls($md)) $force = true;
		$this->iosInventoryJobs($md, $force);

		$syncTokens = $this->iosSyncTokens($md);
		if($syncTokens['DeclarationsToken'] != $md->policy) {
			$result = $this->db->insertMobileDeviceCommand($md->id, 'DeclarativeManagement', json_encode([
				'RequestType' => 'DeclarativeManagement',
				'Data' => base64_encode(json_encode([
					'SyncTokens' => $syncTokens
				])),
				'_data' => ['Data'],
			]));
			if($result) {
				$this->db->updateMobileDevice(
					$md->id, $md->udid, $md->state, $md->device_name, $md->serial, $md->vendor_description,
					$md->model, $md->os, $md->device_family, $md->color,
					$md->profile_uuid, $md->push_token, $md->push_magic, $md->push_sent,
					$md->unlock_token, $md->info, $syncTokens['DeclarationsToken']/*policy*/, $md->parameters, $md->notes, $md->force_update
				);
				echo('Created command for updating declarations on device '.$md->id."\n");
			}
		}
	}

	function associateLicenses() {
		// assign licenses in bulk request
		try {
			foreach($this->appDeviceAssociation as $appStoreId => $deviceSerials) {
				$this->vpp->associateAssets(
					[ [ 'adamId' => $appStoreId ] ],
					[/*user-ids*/], $deviceSerials
				);
				unset($this->appDeviceAssociation[$appStoreId]);
			}
			$this->appDeviceAssociation = [];
		} catch(\TooManyRequestsException $e) {
			error_log($e->getMessage());
		}
	}

	private function iosProfiles(\Models\MobileDevice $md) {
		$changed = false;
		// check if every assigned profile is installed, otherwise create command to install it
		$handledProfileUuids = [];
		$installedProfileUuids = $this->db->selectAllMobileDeviceProfileUuidByMobileDeviceId($md->id);
		foreach($this->getProfilesByMobileDeviceId($md->id) as $p) {
			if($p->type != \Models\Profile::TYPE_IOS) continue;
			$uuid = $p->getUuid();
			if(!$uuid) continue;
			if(in_array($uuid, $handledProfileUuids)) continue; // handle 1 profile only once if assigned via 2 groups
			if(!array_key_exists($uuid, $installedProfileUuids)) {
				// parse the plist into array and replace parameters
				$plist = new \CFPropertyList\CFPropertyList();
				$plist->parse($p->payload);
				$payload = $plist->toArray();
				if(!self::replacePlaceholders($payload, json_decode($md->parameters, true)??[])) {
					echo('Cannot install profile '.$p->name.' because a parameter is missing'."\n");
					continue;
				}
				// convert processed array back to plist
				$td = new \CFPropertyList\CFTypeDetector();
				$plist = new \CFPropertyList\CFPropertyList();
				$plist->add( $td->toCFType( $payload ) );
				$result = $this->db->insertMobileDeviceCommand($md->id, 'InstallProfile', json_encode([
					'RequestType' => 'InstallProfile',
					'Payload' => base64_encode($plist->toXML(true)),
					'_data' => ['Payload']
				]));
				if($result) {
					$changed = true;
					echo('Created command for installing profile '.$uuid.' on device '.$md->id."\n");
				}
			}
			// remove it from array - so we can determine which profiles needs to be removed in the next step
			unset($installedProfileUuids[$uuid]);
			$handledProfileUuids[] = $uuid;
		}
		// remove all left installed profiles
		foreach($installedProfileUuids as $uuid => $profile) {
			$requestPlist = new \CFPropertyList\CFPropertyList();
			$requestPlist->parse($profile->content);
			$profileValues = $requestPlist->toArray();

			if(!$profileValues) continue;
			if(!$profileValues['IsManaged']) continue; // do not try to uninstall profiles which are not managed by us
			foreach($profileValues['PayloadContent']??[] as $payload) { // do not uninstall MDM profiles
				if($payload['PayloadType'] == 'com.apple.mdm') continue 2;
			}
			$result = $this->db->insertMobileDeviceCommand($md->id, 'RemoveProfile', json_encode([
				'RequestType' => 'RemoveProfile',
				'Identifier' => $profile->identifier
			]));
			if($result) {
				$changed = true;
				echo('Created command for deleting profile '.$uuid.' on device '.$md->id."\n");
			}
		}
		return $changed;
	}

	private $appDeviceAssociation = [];
	private function iosAppInstalls(\Models\MobileDevice $md) {
		$changed = false;
		// check if every assigned app is installed, otherwise create job
		$installedApps = $this->db->selectAllMobileDeviceAppIdentifierByMobileDeviceId($md->id);
		$deliveredConfigHashes = null; $commands = null;
		foreach($this->getManagedAppsByMobileDeviceId($md->id) as $app) {
			if($app->type != \Models\ManagedApp::TYPE_IOS) continue;
			if(array_key_exists($app->identifier, $installedApps)) {
				// app already installed - check if the managed app config needs to be updated
				if($deliveredConfigHashes === null) {
					$deliveredConfigHashes = $this->db->selectAllMobileDeviceManagedAppConfigHashByMobileDeviceId($md->id);
					$commands = $this->db->selectAllMobileDeviceCommandByMobileDevice($md->id);
				}
				if($this->iosAppConfigUpdate($md, $app, $deliveredConfigHashes, $commands))
					$changed = true;
				continue;
			}

			// create install command
			$flagRemoveOnMdmRemove = $app->remove_on_mdm_remove ? 1 : 0;
			$flagPreventBackup = $app->disable_cloud_backup ? 4 : 0;
			$result = $this->db->insertMobileDeviceCommand($md->id, 'InstallApplication', json_encode([
				'RequestType' => 'InstallApplication',
				'iTunesStoreID' => $app->store_id,
				'ManagementFlags' => $flagRemoveOnMdmRemove + $flagPreventBackup,
				'Options' => [ 'PurchaseMethod' => ($app->vpp_amount ? 1 : 0) ],
				'InstallAsManaged' => true,
				'Attributes' => [ 'Removable' => boolval($app->removable) ],
				'Configuration' => self::decodeAppConfig($app->config)
			]));
			if($result) {
				$changed = true;
				echo('Created command for installing app '.$app->identifier.' on device '.$md->id."\n");

				// if the same command already exists pending, the command ID is returned
				// if a new command was created, True is returned - in this case,
				// we assign the licenses here once, not on every cron run again
				if(!is_numeric($result) && $app->vpp_amount) {
					// make note of VPP license to assign it later in bulk request (to avoid API rate limit)
					if(isset($this->appDeviceAssociation[$app->store_id]))
						$this->appDeviceAssociation[$app->store_id][] = $md->serial;
					else
						$this->appDeviceAssociation[$app->store_id] = [$md->serial];
					$this->appDeviceAssociation[$app->store_id] = array_unique($this->appDeviceAssociation[$app->store_id]);
				}
			}
		}
		return $changed;
	}

	private function iosAppConfigUpdate(\Models\MobileDevice $md, \Models\ManagedApp $app, array $deliveredConfigHashes, array $commands) {
		$config = self::decodeAppConfig($app->config);
		$hash = self::appConfigHash($config);
		// no stored hash means: no config delivered yet (or app installed before this tracking existed)
		if(($deliveredConfigHashes[$app->id] ?? self::appConfigHash([])) === $hash) return false;

		$setting = [
			'Item' => 'ApplicationConfiguration',
			'Identifier' => $app->identifier,
		];
		// omitting the Configuration key removes the current config from the app
		if($config) $setting['Configuration'] = $config;
		$parameter = json_encode([
			'RequestType' => 'Settings',
			'Settings' => [ $setting ]
		]);

		// do not create the same command again if the latest config command for this app
		// already finished without the config being stored as delivered (e.g. app is not managed),
		// otherwise a new failing command would be created on every sync
		$latestCommand = null;
		foreach($commands as $mdc) {
			if($mdc->name !== 'Settings') continue;
			$p = json_decode($mdc->parameter, true);
			if(($p['Settings'][0]['Item'] ?? null) !== 'ApplicationConfiguration'
			|| ($p['Settings'][0]['Identifier'] ?? null) !== $app->identifier) continue;
			if(!$latestCommand || $mdc->id > $latestCommand->id) $latestCommand = $mdc;
		}
		if($latestCommand && $latestCommand->parameter === $parameter
		&& ($latestCommand->state == \Models\MobileDeviceCommand::STATE_SUCCESS
			|| $latestCommand->state == \Models\MobileDeviceCommand::STATE_FAILED)) {
			return false;
		}

		$result = $this->db->insertMobileDeviceCommand($md->id, 'Settings', $parameter);
		if($result && !is_numeric($result)) {
			echo('Created command for updating config of app '.$app->identifier.' on device '.$md->id."\n");
			return true;
		}
		return false;
	}

	// called when the device acknowledged an InstallApplication or Settings command:
	// remember which managed app config was delivered to the device
	function storeDeliveredAppConfig(\Models\MobileDevice $md, array $parameter, array $response) {
		$rt = $parameter['RequestType'] ?? '';
		$iosApps = $this->db->selectAllManagedAppByType(\Models\ManagedApp::TYPE_IOS);
		if($rt === 'InstallApplication') {
			foreach($iosApps as $app) {
				if(strval($app->store_id) !== strval($parameter['iTunesStoreID'] ?? '')) continue;
				$this->db->insertOrUpdateMobileDeviceManagedAppConfigHash(
					$md->id, $app->id, self::appConfigHash($parameter['Configuration'] ?? [])
				);
			}
		} elseif($rt === 'Settings') {
			foreach($parameter['Settings'] ?? [] as $i => $setting) {
				if(($setting['Item'] ?? '') !== 'ApplicationConfiguration') continue;
				// check the per-item status, the overall command may be acknowledged although an item failed
				$itemStatus = $response['Settings'][$i]['Status'] ?? 'Acknowledged';
				if($itemStatus !== 'Acknowledged') continue;
				foreach($iosApps as $app) {
					if($app->identifier !== ($setting['Identifier'] ?? null)) continue;
					$this->db->insertOrUpdateMobileDeviceManagedAppConfigHash(
						$md->id, $app->id, self::appConfigHash($setting['Configuration'] ?? [])
					);
				}
			}
		}
	}

	static function decodeAppConfig($config) {
		$decoded = $config ? json_decode($config, true) : null;
		return is_array($decoded) ? $decoded : [];
	}
	static function appConfigHash(array $config) {
		return hash('sha256', $config ? json_encode($config) : '');
	}

	private function iosInventoryJobs(\Models\MobileDevice $md, bool $force) {
		// check if device should update inventory data and if so, create a job command for that
		if(time() - strtotime($md->last_update??'') > intval($this->db->settings->get('agent-update-interval'))
		|| $md->info === null
		|| !empty($md->force_update)
		|| $force) {
			$hasUpdateJob = false;
			foreach($this->db->selectAllMobileDeviceCommandByMobileDevice($md->id) as $mdc) {
				if($mdc->name == MdmCommand::DEVICE_INFO['RequestType']
				&& $mdc->state == \Models\MobileDeviceCommand::STATE_QUEUED) {
					$hasUpdateJob = true;
					break;
				}
			}
			if(!$hasUpdateJob) {
				echo('Add mobile device info update job for device '.$md->id."\n");
				$this->db->insertMobileDeviceCommand($md->id, MdmCommand::DEVICE_INFO['RequestType'], json_encode(MdmCommand::DEVICE_INFO));
				$this->db->insertMobileDeviceCommand($md->id, MdmCommand::APPS_INFO['RequestType'], json_encode(MdmCommand::APPS_INFO));
				$this->db->insertMobileDeviceCommand($md->id, MdmCommand::PROFILE_INFO['RequestType'], json_encode(MdmCommand::PROFILE_INFO));
			}
		}
	}

	function iosPush(array|null $deviceIds=null) {
		// get which devices should be contacted via push
		$wakeMdIds = [];
		foreach($this->db->selectAllMobileDeviceCommand() as $mdc) {
			if($mdc->state != \Models\MobileDeviceCommand::STATE_QUEUED
			&& $mdc->state != \Models\MobileDeviceCommand::STATE_SENT)
				continue;
			if(in_array($mdc->mobile_device_id, $wakeMdIds))
				continue;
			$md = $this->db->selectMobileDevice($mdc->mobile_device_id);
			if($md->getOsType() != \Models\MobileDevice::OS_TYPE_IOS) continue;
			if(empty($md->push_sent) || time() - strtotime($md->push_sent) > 60*60) {
				$wakeMdIds[] = $md->id;
			}
		}
		// send push notification to selected devices
		if($wakeMdIds) {
			$ade = new AutomatedDeviceEnrollment($this->db);
			$apnCert = $ade->getMdmApnCert();
			$apn = new PushNotificationService($this->db, $ade->getMdmApnCert()['certinfo']['subject']['UID'], $apnCert['cert'], $apnCert['privkey']);
			foreach($wakeMdIds as $mdId) {
				if(!empty($deviceIds) && !in_array($mdId, $deviceIds)) continue;
				$md = $this->db->selectMobileDevice($mdId);
				if(empty($md->push_token) || empty($md->push_magic)) continue;
				echo('Sending push notification to device '.$md->id.' '.$md->serial."\n");
				$apn->send($md->push_token, $md->push_magic);
				$this->db->updateMobileDevice($md->id,
					$md->udid, $md->state, $md->device_name, $md->serial, $md->vendor_description,
					$md->model, $os??$md->os, $md->device_family, $md->color,
					$md->profile_uuid, $md->push_token, $md->push_magic, date('Y-m-d H:i:s'), $md->unlock_token,
					$md->info, $md->policy, $md->parameters, $md->notes, 0/*force_update*/
				);
			}
		}
	}

	function iosDeclarations(\Models\MobileDevice $md) {
		$declarations = [];
		foreach($this->getProfilesByMobileDeviceId($md->id) as $p) {
			if($p->type != \Models\Profile::TYPE_IOS_DECLARATION) continue;
			$declarations[] = $p;
		}
		return $declarations;
	}
	function iosSyncTokens(\Models\MobileDevice $md) {
		$lastUpdateTime = 0; $overallHash = '';
		foreach($this->iosDeclarations($md) as $p) {
			$overallHash .= $p->getToken();
			// ignore the timezone (= force to UTC) when comparing lastUpdate time because PHP timezone config for Apache and CLI (cron job) can differ!
			$lastUpdate = strtotime(($p->updated ?? $p->created).' UTC');
			if($lastUpdate > $lastUpdateTime) $lastUpdateTime = $lastUpdate;
		}
		return [
			'Timestamp' => date('Y-m-d\TH:i:s\Z', $lastUpdateTime),
			'DeclarationsToken' => md5($overallHash)
		];
	}

}
