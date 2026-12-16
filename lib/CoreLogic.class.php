<?php

class CoreLogic {

	/*
		Class CoreLogic
		Database Abstraction Layer Wrapper

		Adds additional (permission) checks & logic before the database is accessed and sanitizes user input.
		It's public functions are used by the web frontend and the client API.

		Function naming (intentionally different from DatabaseController to easily distinguish if we operate directly with the database or with (permission) checks):
		 - prefix oriented on frontend (JS) command: get, create, edit, remove, add (for group memberships)
		 - entity name singular for single objects (e.g. "Computer") or plural if an array is returned (e.g. "Computers")
	*/

	protected /*DatabaseController*/ $db;
	protected /*Models\SystemUser*/ $su;
	protected /*Models\DomainUser*/ $du;
	protected /*PermissionManager*/ $pm;

	function __construct(DatabaseController $db, Models\SystemUser $systemUser=null, Models\DomainUser $domainUser=null) {
		$this->db = $db;
		$this->su = $systemUser;
		$this->du = $domainUser;
	}

	/*** Permission Check Logic ***/
	public function checkPermission($ressource, String $method, Bool $throw=true, $ressourceParentGroups=null) {
		// do not check permissions if CoreLogic is used in system context (e.g. cron jobs)
		if($this->su !== null && $this->su instanceof Models\SystemUser) {
			if($this->pm === null) $this->pm = new \PermissionManager($this->db, $this->su);
			$checkResult = $this->pm->hasPermission($ressource, $method, $ressourceParentGroups);
			if(!$checkResult && $throw) throw new \PermissionException();
			return $checkResult;
		} else {
			return true;
		}
	}
	public function getPermissionEntry($ressource, String $method) {
		if($this->pm === null) $this->pm = new \PermissionManager($this->db, $this->su);
		return $this->pm->getPermissionEntry($ressource, $method);
	}
	public function formatLoginDate(string $date) {
		$permissionEntry = $this->getPermissionEntry(PermissionManager::SPECIAL_PERMISSION_DOMAIN_USER, PermissionManager::METHOD_READ);
		$format = $permissionEntry['login_display_date_format'] ?? 'Y-m-d H:i:s';
		return date($format, strtotime($date));
	}

	/*** Mobile Device Operations ***/
	public function getMobileDevices(Object $filterRessource=null) {
		if($filterRessource === null) {
			$mdFiltered = [];
			foreach($this->db->selectAllMobileDevice() as $md) {
				if($this->checkPermission($md, PermissionManager::METHOD_READ, false))
					$mdFiltered[] = $md;
			}
			return $mdFiltered;
		} elseif($filterRessource instanceof Models\MobileDeviceGroup) {
			$group = $this->db->selectMobileDeviceGroup($filterRessource->id);
			if(empty($group)) throw new NotFoundException();
			$this->checkPermission($group, PermissionManager::METHOD_READ);
			return $this->db->selectAllMobileDeviceByMobileDeviceGroupId($group->id);
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getMobileDeviceGroups($parentId=null) {
		$mdGroupsFiltered = [];
		foreach($this->db->selectAllMobileDeviceGroupByParentMobileDeviceGroupId($parentId) as $mdGroup) {
			if($this->checkPermission($mdGroup, PermissionManager::METHOD_READ, false))
				$mdGroupsFiltered[] = $mdGroup;
		}
		return $mdGroupsFiltered;
	}
	public function getMobileDevice($id) {
		$md = $this->db->selectMobileDevice($id);
		if(empty($md)) throw new NotFoundException();
		$this->checkPermission($md, PermissionManager::METHOD_READ);
		return $md;
	}
	public function getMobileDeviceGroup($id) {
		$mdGroup = $this->db->selectMobileDeviceGroup($id);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($mdGroup, PermissionManager::METHOD_READ);
		return $mdGroup;
	}
	public function createMobileDevice($deviceName, $os, $serial, $notes='') {
		$this->checkPermission(new Models\MobileDevice(), PermissionManager::METHOD_CREATE);

		$finalDeviceName = trim($deviceName);
		if(empty($finalDeviceName)) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$finalSerial = trim($serial);
		if($this->db->selectMobileDeviceBySerialNumber($finalSerial) !== null) {
			throw new InvalidRequestException(LANG('serial_already_exists'));
		}
		$insertId = $this->db->insertMobileDevice(
			null/*udid*/, null/*state*/, $finalDeviceName, $finalSerial, ''/*vendor_description*/,
			''/*model*/, $os, ''/*device_family*/, ''/*color*/,
			null/*profile_uuid*/, null/*push_token*/, null/*push_magic*/, null/*push_sent*/,
			null/*unlock_token*/, null/*info*/, $notes, 0/*force_update*/
		);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.mobile_device.create', [
			'name'=>$finalDeviceName,
			'notes'=>$notes,
		]);
		return $insertId;
	}
	public function editMobileDevice($id, $deviceName, $notes, $forceUpdate=null, $parameters=null) {
		$md = $this->db->selectMobileDevice($id);
		if(empty($md)) throw new NotFoundException();
		$this->checkPermission($md, PermissionManager::METHOD_WRITE);

		if($deviceName != $md->device_name
		&& $md->getOsType() === Models\MobileDevice::OS_TYPE_IOS) {
			$this->createMobileDeviceCommand($md->id, 'Settings', json_encode([
				'RequestType' => 'Settings',
				'Settings' => [
					['Item'=>'DeviceName', 'DeviceName'=>$deviceName]
				]
			]), null);
			$this->createMobileDeviceCommand($md->id, Apple\MdmCommand::DEVICE_INFO['RequestType'], json_encode(Apple\MdmCommand::DEVICE_INFO), null);
			$deviceName = $md->device_name;
		}

		if($forceUpdate === null) $forceUpdate = $md->force_update;
		if($parameters === null) $parameters = $md->parameters;
		$result = $this->db->updateMobileDevice($md->id,
			$md->udid, $md->state, $deviceName, $md->serial, $md->vendor_description, $md->model, $md->os, $md->device_family, $md->color,
			$md->profile_uuid, $md->push_token, $md->push_magic, $md->push_sent, $md->unlock_token, $md->info, $md->policy, $parameters,
			$notes, $forceUpdate, false/*update last_update*/
		);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $md->id, 'oco.mobile_device.update', [
			'device_name'=>$deviceName,
			'notes'=>$notes,
			'force_update'=>$forceUpdate,
		]);
		return $result;
	}
	public function removeMobileDevice($id, $force=false) {
		$md = $this->db->selectMobileDevice($id);
		if(empty($md)) throw new NotFoundException();
		$this->checkPermission($md, PermissionManager::METHOD_DELETE);

		try {
			if($md->getOsType() === Models\MobileDevice::OS_TYPE_IOS) {
				$ade = new Apple\AutomatedDeviceEnrollment($this->db);
				$ade->disownDevices([$md->serial]);
			} elseif($md->getOsType() === Models\MobileDevice::OS_TYPE_ANDROID) {
				$ae = new Android\AndroidEnrollment($this->db);
				$ae->deleteDevice($md->udid);
			} else {
				throw new Exception('Unkown device type');
			}
		} catch(Exception $e) {
			if($force)
				echo $e->getMessage();
			else
				throw $e;
		}

		$result = $this->db->deleteMobileDevice($md->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $md->id, 'oco.mobile_device.delete', json_encode($md,JSON_PARTIAL_OUTPUT_ON_ERROR));
		return $result;
	}
	public function createMobileDeviceGroup($name, $parentGroupId=null) {
		if($parentGroupId == null) {
			$this->checkPermission(new Models\MobileDeviceGroup(), PermissionManager::METHOD_CREATE);
		} else {
			$mdGroup = $this->db->selectMobileDeviceGroup($parentGroupId);
			if(empty($mdGroup)) throw new NotFoundException();
			$this->checkPermission($mdGroup, PermissionManager::METHOD_CREATE);
		}

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$insertId = $this->db->insertMobileDeviceGroup($name, $parentGroupId);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.mobile_device_group.create', ['name'=>$name, 'parent_mobile_device_group_id'=>$parentGroupId]);
		return $insertId;
	}
	public function renameMobileDeviceGroup($id, $newName) {
		$mdGroup = $this->db->selectMobileDeviceGroup($id);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		if(empty(trim($newName))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$this->db->updateMobileDeviceGroup($mdGroup->id, $newName);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $mdGroup->id, 'oco.mobile_device_group.update', ['name'=>$newName]);
	}
	public function addMobileDeviceToGroup($mdId, $groupId) {
		$md = $this->db->selectMobileDevice($mdId);
		if(empty($md)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($md, PermissionManager::METHOD_WRITE);
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		if(count($this->db->selectAllMobileDeviceByIdAndMobileDeviceGroupId($md->id, $mdGroup->id)) == 0) {
			$this->db->insertMobileDeviceGroupMember($md->id, $mdGroup->id);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $mdGroup->id, 'oco.mobile_device_group.add_member', ['mobile_device_id'=>$md->id]);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $md->id, 'oco.mobile_device.add_to_group', ['mobile_device_group_id'=>$mdGroup->id]);
		}
	}
	public function removeMobileDeviceFromGroup($mdId, $groupId) {
		$md = $this->db->selectMobileDevice($mdId);
		if(empty($md)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		$this->db->deleteMobileDeviceGroupMember($md->id, $mdGroup->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $mdGroup->id, 'oco.mobile_device_group.remove_member', ['mobile_device_id'=>$md->id]);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $md->id, 'oco.mobile_device.remove_from_group', ['mobile_device_group_id'=>$mdGroup->id]);
	}
	public function removeMobileDeviceGroup($id, $force=false) {
		$mdGroup = $this->db->selectMobileDeviceGroup($id);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($mdGroup, PermissionManager::METHOD_DELETE);

		if(!$force) {
			$subgroups = $this->db->selectAllMobileDeviceGroupByParentMobileDeviceGroupId($id);
			if(count($subgroups) > 0) throw new InvalidRequestException(LANG('delete_failed_subgroups'));
		}
		$result = $this->db->deleteMobileDeviceGroup($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $mdGroup->id, 'oco.mobile_device_group.delete', json_encode($mdGroup));
		return $result;
	}

	public function getManagedApps(string $type) {
		$pFiltered = [];
		foreach($this->db->selectAllManagedAppByType($type) as $p) {
			if($this->checkPermission($p, PermissionManager::METHOD_READ, false))
				$pFiltered[] = $p;
		}
		return $pFiltered;
	}
	public function createOrEditManagedApp($type, $identifier, $storeId, $name, $vppAmount, $configurations) {
		$this->checkPermission(new Models\ManagedApp(), PermissionManager::METHOD_CREATE);
		$id = $this->db->insertOrUpdateManagedApp($type, $identifier, $storeId, $name, $vppAmount, $configurations);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.managed_app.update', json_encode([
			'type'=>$type,
			'identifier'=>$identifier,
			'storeId'=>$storeId,
			'name'=>$name,
			'vppAmount'=>$vppAmount,
			'configurations'=>$configurations,
		]));
	}
	public function removeManagedApp($id, $force=false) {
		$ma = $this->db->selectManagedApp($id);
		if(empty($ma)) throw new NotFoundException();
		$this->checkPermission($ma, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteManagedApp($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $ma->id, 'oco.mobile_device_group.delete', json_encode($ma));
		return $result;
	}
	public function assignManagedAppToMobileDeviceGroup($maId, $groupId, $removable, $disableCloudBackup, $removeOnMdmRemove, $installType, $configId, $config, array $delegatedScopes) {
		$ma = $this->db->selectManagedApp($maId);
		if(empty($ma)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($ma, PermissionManager::METHOD_DEPLOY);
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		list($configId, $config) = self::normalizeManagedAppConfig($configId, $config);
		$strDelegatedScopes = implode("\n", $delegatedScopes);

		$this->db->insertMobileDeviceGroupManagedApp($mdGroup->id, $ma->id, $removable, $disableCloudBackup, $removeOnMdmRemove, $installType, $configId, $config, $strDelegatedScopes);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $ma->id, 'oco.managed_app.assign', [
			'mobile_device_group_id'=>$mdGroup->id,
			'managed_app_id'=>$maId,
			'removable'=>$removable,
			'disable_cloud_backup'=>$disableCloudBackup,
			'removeOnMdmRemove'=>$removeOnMdmRemove,
			'install_type'=>$installType,
			'config_id'=>$configId,
			'config'=>$config,
			'delegatedScopes'=>$strDelegatedScopes,
		]);

		$mdcc = new MobileDeviceCommandController($this->db);
		$mdcc->syncAppsProfiles();
	}
	public function editManagedAppAssignment($maId, $groupId, $removable, $disableCloudBackup, $removeOnMdmRemove, $installType, $configId, $config, array $delegatedScopes) {
		$ma = $this->db->selectManagedApp($maId);
		if(empty($ma)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($ma, PermissionManager::METHOD_DEPLOY);
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		// ensure the assignment exists
		$assigned = false;
		foreach($this->db->selectAllManagedAppByMobileDeviceGroupId($mdGroup->id) as $a) {
			if($a->id == $ma->id) $assigned = true;
		}
		if(!$assigned) throw new NotFoundException();

		list($configId, $config) = self::normalizeManagedAppConfig($configId, $config);
		$strDelegatedScopes = implode("\n", $delegatedScopes);

		if(!$this->db->updateMobileDeviceGroupManagedApp($mdGroup->id, $ma->id, $removable, $disableCloudBackup, $removeOnMdmRemove, $installType, $configId, $config, $strDelegatedScopes))
			throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $ma->id, 'oco.managed_app.assignment_update', [
			'mobile_device_group_id'=>$mdGroup->id,
			'managed_app_id'=>$maId,
			'removable'=>$removable,
			'disable_cloud_backup'=>$disableCloudBackup,
			'removeOnMdmRemove'=>$removeOnMdmRemove,
			'install_type'=>$installType,
			'config_id'=>$configId,
			'config'=>$config,
			'delegatedScopes'=>$strDelegatedScopes,
		]);

		// pushes config changes to devices (Android: policy update, iOS: Settings command)
		$mdcc = new MobileDeviceCommandController($this->db);
		$mdcc->syncAppsProfiles();
	}
	private static function normalizeManagedAppConfig($configId, $config) {
		if(empty($configId)) {
			$configId = null;
		}
		if(empty($config)) {
			$config = null;
		} else {
			$decoded = json_decode($config, true);
			if(!$decoded || !is_array($decoded))
				throw new InvalidArgumentException('Invalid JSON config');
		}
		return [$configId, $config];
	}
	public function removeManagedAppFromMobileDeviceGroup($maId, $groupId) {
		$mdcc = new MobileDeviceCommandController($this->db);
		$amdcc = new Apple\AppleCommandController($this->db);

		$ma = $this->db->selectManagedApp($maId);
		if(empty($ma)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($ma, PermissionManager::METHOD_DEPLOY);
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		// for iOS: get all assigned apps before changes
		// (directly removing the managed app from all devices of the group is not a good idea
		// since the same app is may still assigned to the device by another group)
		$deviceAppMap = [];
		foreach($this->db->selectAllMobileDeviceByMobileDeviceGroupId($groupId) as $md) {
			if($md->getOsType() != Models\MobileDevice::OS_TYPE_IOS) continue;
			$deviceAppMap[$md->id] = $amdcc->getManagedAppsByMobileDeviceId($md->id);
		}

		// remove the app from the group
		$this->db->deleteMobileDeviceGroupManagedApp($mdGroup->id, $ma->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $ma->id, 'oco.managed_app.unassign', ['mobile_device_group_id'=>$mdGroup->id]);

		// for iOS: get all assigned apps after changes - then uninstall the difference
		foreach($deviceAppMap as $mdId => $mdApps) {
			$uninstallApps = array_udiff($mdApps, $amdcc->getManagedAppsByMobileDeviceId($mdId), function($a,$b){
				return $a->id - $b->id;
			});
			foreach($uninstallApps as $app) {
				$result = $this->db->insertMobileDeviceCommand($mdId, 'RemoveApplication', json_encode([
					'RequestType' => 'RemoveApplication',
					'Identifier' => $app->identifier,
				]));
				if($result) {
					$changed = true;
					echo('Created command for uninstalling app '.$app->identifier.' on device '.$mdId."\n");
				}
			}
		}

		$mdcc->syncAppsProfiles();
	}

	public function getProfilesByType($type) {
		$pFiltered = [];
		foreach($this->db->selectAllProfileByType($type) as $p) {
			if($this->checkPermission($p, PermissionManager::METHOD_READ, false))
				$pFiltered[] = $p;
		}
		return $pFiltered;
	}
	public function getProfile($id) {
		$p = $this->db->selectProfile($id);
		if(empty($p)) throw new NotFoundException();
		$this->checkPermission($p, PermissionManager::METHOD_READ);
		return $p;
	}
	private function checkProfileUnique($type, $uuid, $identifier, $ignoreId=null) {
		if(empty($uuid))
			throw new InvalidRequestException('Profile has no PayloadUUID');
		if(empty($identifier))
			throw new InvalidRequestException('Profile has no PayloadIdentifier');
		foreach($this->db->selectAllProfileByType($type) as $p) {
			if($p->id === $ignoreId) continue;
			if($p->getUuid() == $uuid)
				throw new InvalidRequestException(str_replace('%1', $p->name, LANG('uuid_aready_used_by_profile')));
			if($p->getPayloadIdentifier() == $identifier)
				throw new InvalidRequestException(str_replace('%1', $p->name, LANG('payload_identifier_aready_used_by_profile')));
		}
	}
	public function createProfile($type, $name, $declarationType, $payload, $notes) {
		$this->checkPermission(new Models\Profile(), PermissionManager::METHOD_CREATE);

		if(empty($name) || empty($payload)
		|| ($type == Models\Profile::TYPE_IOS_DECLARATION && empty($declarationType))) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}
		if($type == Models\Profile::TYPE_IOS) {
			try {
				$plist = new CFPropertyList\CFPropertyList();
				$plist->parse($payload);
				$newUuid = $plist->toArray()['PayloadUUID'] ?? null;
				$newIdentifier = $plist->toArray()['PayloadIdentifier'] ?? null;
				$this->checkProfileUnique($type, $newUuid, $newIdentifier);
			} catch(DOMException|TypeError $e) {
				throw new InvalidRequestException('Payload is no valid XML');
			}
		} elseif($type == Models\Profile::TYPE_ANDROID
		|| $type == Models\Profile::TYPE_IOS_DECLARATION) {
			if(!is_string($payload) || json_decode($payload) === null)
				throw new InvalidRequestException('Payload is no valid JSON');
		} else {
			throw new InvalidRequestException('Unknown type');
		}

		$result = $this->db->insertProfile($type, $name, $declarationType, $payload, $notes, $this->su->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $result, 'oco.profile.create', [
			'type' => $type, 'name' => $name, 'payload' => $payload, 'notes' => $notes
		]);
		return $result;
	}
	public function editProfile($id, $type, $name, $declarationType, $payload, $notes) {
		$p = $this->db->selectProfile($id);
		if(empty($p)) throw new NotFoundException();
		$this->checkPermission($p, PermissionManager::METHOD_WRITE);

		if(empty($name) || empty($payload)
		|| ($type == Models\Profile::TYPE_IOS_DECLARATION && empty($declarationType))) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}
		if($type == Models\Profile::TYPE_IOS) {
			try {
				$plist = new CFPropertyList\CFPropertyList();
				$plist->parse($payload);
				$data = $plist->toArray();
			} catch(DOMException|TypeError $e) {
				throw new InvalidRequestException('Payload is no valid XML');
			}
			// generate new UUID
			foreach($plist->getValue(true) as $key => $value) {
				if($key == 'PayloadUUID')
					$value->setValue(
						vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4))
					);
			}
			// check unique
			$newUuid = $plist->toArray()['PayloadUUID'] ?? null;
			$newIdentifier = $plist->toArray()['PayloadIdentifier'] ?? null;
			$this->checkProfileUnique($type, $newUuid, $newIdentifier, $p->id);
			$payload = $plist->toXML(true);
		} elseif($type == Models\Profile::TYPE_ANDROID
		|| $type == Models\Profile::TYPE_IOS_DECLARATION) {
			if(!is_string($payload) || json_decode($payload) === null)
				throw new InvalidRequestException('Payload is no valid JSON');
		} else {
			throw new InvalidRequestException('Unknown type');
		}

		$result = $this->db->updateProfile($id, $type, $name, $declarationType, $payload, $notes, $this->su->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $result, 'oco.profile.edit', [
			'id' => $id, 'type' => $type, 'name' => $name, 'payload' => $payload, 'notes' => $notes
		]);
		return $result;
	}
	public function assignProfileToMobileDeviceGroup($pId, $groupId) {
		$profile = $this->db->selectProfile($pId);
		if(empty($profile)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($profile, PermissionManager::METHOD_DEPLOY);
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		$this->db->insertMobileDeviceGroupProfile($mdGroup->id, $profile->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $profile->id, 'oco.profile.assign', ['mobile_device_group_id'=>$mdGroup->id]);

		$mdcc = new MobileDeviceCommandController($this->db);
		$mdcc->syncAppsProfiles();
	}
	public function removeProfileFromMobileDeviceGroup($pId, $groupId) {
		$profile = $this->db->selectProfile($pId);
		if(empty($profile)) throw new NotFoundException();
		$mdGroup = $this->db->selectMobileDeviceGroup($groupId);
		if(empty($mdGroup)) throw new NotFoundException();
		$this->checkPermission($profile, PermissionManager::METHOD_DEPLOY);
		$this->checkPermission($mdGroup, PermissionManager::METHOD_WRITE);

		$this->db->deleteMobileDeviceGroupProfile($mdGroup->id, $profile->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $profile->id, 'oco.profile.unassign', ['profile_id'=>$profile->id, 'mobile_device_group_id'=>$mdGroup->id]);

		$mdcc = new MobileDeviceCommandController($this->db);
		$mdcc->syncAppsProfiles();
	}
	public function removeProfile($id, $force=false) {
		$profile = $this->db->selectProfile($id);
		if(empty($profile)) throw new NotFoundException();
		$this->checkPermission($profile, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteProfile($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $profile->id, 'oco.profile.delete', json_encode($profile));
		return $result;
	}

	public function createMobileDeviceCommand($mobileDeviceId, $name, $parameter, $externalId) {
		$md = $this->db->selectMobileDevice($mobileDeviceId);
		if(empty($md)) throw new NotFoundException();
		$this->checkPermission($md, PermissionManager::METHOD_DEPLOY);

		if(empty($mobileDeviceId) || empty($name)) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}

		$result = $this->db->insertMobileDeviceCommand($mobileDeviceId, $name, $parameter, $externalId);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $result, 'oco.mobile_device_command.create', [
			'mobile_device_id'=>$mobileDeviceId,
			'name'=>$name,
			'parameter'=>$parameter,
			'external_id'=>$externalId,
		]);

		$mdcc = new MobileDeviceCommandController($this->db);
		$mdcc->syncAppsProfiles();

		return $result;
	}
	public function removeMobileDeviceCommand($id) {
		$mdc = $this->db->selectMobileDeviceCommand($id);
		if(empty($mdc)) throw new NotFoundException();
		$this->checkPermission($mdc, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteMobileDeviceCommand($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $mdc->id, 'oco.mobile_device_command.delete', json_encode($mdc));
		return $result;
	}

	/*** Computer Operations ***/
	public function getComputers(Object $filterRessource=null) {
		if($filterRessource === null) {
			$computersFiltered = [];
			foreach($this->db->selectAllComputer() as $computer) {
				if($this->checkPermission($computer, PermissionManager::METHOD_READ, false))
					$computersFiltered[] = $computer;
			}
			return $computersFiltered;
		} elseif($filterRessource instanceof Models\ComputerGroup) {
			$group = $this->db->selectComputerGroup($filterRessource->id);
			if(empty($group)) throw new NotFoundException();
			$this->checkPermission($group, PermissionManager::METHOD_READ);
			return $this->db->selectAllComputerByComputerGroupId($group->id);
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getComputerGroups($parentId=null) {
		$computerGroupsFiltered = [];
		foreach($this->db->selectAllComputerGroupByParentComputerGroupId($parentId) as $computerGroup) {
			if($this->checkPermission($computerGroup, PermissionManager::METHOD_READ, false))
				$computerGroupsFiltered[] = $computerGroup;
		}
		return $computerGroupsFiltered;
	}
	public function getComputer($id) {
		$computer = $this->db->selectComputer($id);
		if(empty($computer)) throw new NotFoundException();
		$this->checkPermission($computer, PermissionManager::METHOD_READ);
		return $computer;
	}
	public function getComputerGroup($id) {
		$computerGroup = $this->db->selectComputerGroup($id);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computerGroup, PermissionManager::METHOD_READ);
		return $computerGroup;
	}
	public function createComputer($hostname, $notes='', $agentKey='', $serverKey='') {
		$this->checkPermission(new Models\Computer(), PermissionManager::METHOD_CREATE);

		$finalHostname = trim($hostname);
		if(empty($finalHostname)) {
			throw new InvalidRequestException(LANG('hostname_cannot_be_empty'));
		}
		if($this->db->selectComputerByHostname($finalHostname) !== null) {
			throw new InvalidRequestException(LANG('hostname_already_exists'));
		}
		$insertId = $this->db->insertComputer($finalHostname, ''/*Agent Version*/, []/*Networks*/, $notes, $agentKey, $serverKey, $this->su->id);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.computer.create', ['hostname'=>$finalHostname, 'notes'=>$notes]);
		return $insertId;
	}
	public function editComputer($id, $hostname, $notes) {
		$computer = $this->db->selectComputer($id);
		if(empty($computer)) throw new NotFoundException();
		$this->checkPermission($computer, PermissionManager::METHOD_WRITE);

		$finalHostname = trim($hostname);
		if(empty($finalHostname)) {
			throw new InvalidRequestException(LANG('hostname_cannot_be_empty'));
		}
		$checkComputer = $this->db->selectComputerByHostname($finalHostname);
		if($checkComputer !== null && intval($checkComputer->id) !== intval($id)) {
			throw new InvalidRequestException(LANG('hostname_already_exists'));
		}
		$result = $this->db->updateComputer($computer->id, $finalHostname, $notes);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computer->id, 'oco.computer.update', ['hostname'=>$finalHostname]);
		return $result;
	}
	public function addComputerPackage($computerId, $packageId) {
		$computer = $this->db->selectComputer($computerId);
		if(empty($computer)) throw new NotFoundException();
		$this->checkPermission($computer, PermissionManager::METHOD_WRITE);
		$this->checkPermission($computer, PermissionManager::METHOD_DEPLOY);

		$package = $this->db->selectPackage($packageId);
		if(empty($package)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_DEPLOY);

		$result = $this->db->insertComputerPackage($package->id, $computer->id, $this->su->id, null, 'MANUAL');
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computer->id, 'oco.computer_package.create', ['package_id'=>$package->id, 'computer_id'=>$computer->id]);
		return $result;
	}
	public function editComputerForceUpdate($id, $newValue) {
		$computer = $this->db->selectComputer($id);
		if(empty($computer)) throw new NotFoundException();
		$this->checkPermission($computer, PermissionManager::METHOD_WRITE);

		$result = $this->db->updateComputerForceUpdate($computer->id, $newValue);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computer->id, 'oco.computer.update', ['force_update'=>$newValue]);
		return $result;
	}
	public function wolComputers($computerIds, $debugOutput=true) {
		$wolMacAdresses = [];
		foreach($computerIds as $id) {
			$computer = $this->db->selectComputer($id);
			if(empty($computer)) throw new NotFoundException();
			$this->checkPermission($computer, PermissionManager::METHOD_WOL);

			foreach($this->db->selectAllComputerNetworkByComputerId($computer->id) as $n) {
				if(empty($n->mac) || $n->mac == '-' || $n->mac == '?') continue;
				$wolMacAdresses[] = $n->mac;
			}
		}
		if(count($wolMacAdresses) == 0) {
			throw new Exception(LANG('no_mac_addresses_for_wol'));
		}
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, null, 'oco.computer.wol', $wolMacAdresses);
		$wolController = new WakeOnLan($this->db);
		$wolController->wol($wolMacAdresses, $debugOutput);
		return true;
	}
	public function removeComputer($id, $force=false) {
		$computer = $this->db->selectComputer($id);
		if(empty($computer)) throw new NotFoundException();
		$this->checkPermission($computer, PermissionManager::METHOD_DELETE);

		if(!$force) {
			$jobs = $this->db->selectAllPendingJobByComputerId($id);
			if(count($jobs) > 0) throw new InvalidRequestException(LANG('delete_failed_active_jobs'));
		}
		$result = $this->db->deleteComputer($computer->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computer->id, 'oco.computer.delete', json_encode($computer));
		return $result;
	}
	public function createComputerGroup($name, $parentGroupId=null) {
		if($parentGroupId == null) {
			$this->checkPermission(new Models\ComputerGroup(), PermissionManager::METHOD_CREATE);
		} else {
			$computerGroup = $this->db->selectComputerGroup($parentGroupId);
			if(empty($computerGroup)) throw new NotFoundException();
			$this->checkPermission($computerGroup, PermissionManager::METHOD_CREATE);
		}

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$insertId = $this->db->insertComputerGroup($name, $parentGroupId);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.computer_group.create', ['name'=>$name, 'parent_computer_group_id'=>$parentGroupId]);
		return $insertId;
	}
	public function renameComputerGroup($id, $newName) {
		$computerGroup = $this->db->selectComputerGroup($id);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);

		if(empty(trim($newName))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$this->db->updateComputerGroup($computerGroup->id, $newName);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computerGroup->id, 'oco.computer_group.update', ['name'=>$newName]);
	}
	public function addComputerToGroup($computerId, $groupId) {
		$computer = $this->db->selectComputer($computerId);
		if(empty($computer)) throw new NotFoundException();
		$computerGroup = $this->db->selectComputerGroup($groupId);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computer, PermissionManager::METHOD_WRITE);
		$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);

		if(count($this->db->selectAllComputerByIdAndComputerGroupId($computer->id, $computerGroup->id)) == 0) {
			// adding a computer to a group targeted by deployment rules deploys the rules' packages to it
			foreach($this->db->selectAllDeploymentRuleByComputerGroupId($computerGroup->id) as $dr) {
				$this->assertDeploymentRuleDeployable($dr->name,
					[$computer], $this->db->selectAllPackageByPackageGroupId($dr->package_group_id)
				);
			}
			$this->db->insertComputerGroupMember($computer->id, $computerGroup->id);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computerGroup->id, 'oco.computer_group.add_member', ['computer_id'=>$computer->id]);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computer->id, 'oco.computer.add_to_group', ['computer_group_id'=>$computerGroup->id]);
		}
	}
	public function removeComputerFromGroup($computerId, $groupId) {
		$computer = $this->db->selectComputer($computerId);
		if(empty($computer)) throw new NotFoundException();
		$computerGroup = $this->db->selectComputerGroup($groupId);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);

		$this->db->deleteComputerGroupMember($computer->id, $computerGroup->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computerGroup->id, 'oco.computer_group.remove_member', ['computer_id'=>$computer->id]);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computer->id, 'oco.computer.remove_from_group', ['computer_group_id'=>$computerGroup->id]);
	}
	public function removeComputerGroup($id, $force=false) {
		$computerGroup = $this->db->selectComputerGroup($id);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computerGroup, PermissionManager::METHOD_DELETE);

		if(!$force) {
			$subgroups = $this->db->selectAllComputerGroupByParentComputerGroupId($id);
			if(count($subgroups) > 0) throw new InvalidRequestException(LANG('delete_failed_subgroups'));
		}
		$result = $this->db->deleteComputerGroup($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $computerGroup->id, 'oco.computer_group.delete', json_encode($computerGroup));
		return $result;
	}

	/*** Package Operations ***/
	public function getPackages(Object $filterRessource=null) {
		if($filterRessource === null) {
			$packagesFiltered = [];
			foreach($this->db->selectAllPackage() as $package) {
				if($this->checkPermission($package, PermissionManager::METHOD_READ, false))
					$packagesFiltered[] = $package;
			}
			return $packagesFiltered;
		} elseif($filterRessource instanceof Models\PackageFamily) {
			$family = $this->db->selectPackageFamily($filterRessource->id);
			if(empty($family)) throw new NotFoundException();
			$this->checkPermission($family, PermissionManager::METHOD_READ);
			return $this->db->selectAllPackageByPackageFamilyId($family->id);
		} elseif($filterRessource instanceof Models\PackageGroup) {
			$group = $this->db->selectPackageGroup($filterRessource->id);
			if(empty($group)) throw new NotFoundException();
			$this->checkPermission($group, PermissionManager::METHOD_READ);
			return $this->db->selectAllPackageByPackageGroupId($group->id);
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getPackageGroups($parentId=null) {
		$packageGroupsFiltered = [];
		foreach($this->db->selectAllPackageGroupByParentPackageGroupId($parentId) as $packageGroup) {
			if($this->checkPermission($packageGroup, PermissionManager::METHOD_READ, false))
				$packageGroupsFiltered[] = $packageGroup;
		}
		return $packageGroupsFiltered;
	}
	public function getPackageFamilies(Object $filterRessource=null, $binaryAsBase64=false, $orderByCreated=false) {
		if($filterRessource === null) {
			$packageFamiliesFiltered = [];
			foreach($this->db->selectAllPackageFamily($binaryAsBase64, $orderByCreated) as $packageFamily) {
				if($this->checkPermission($packageFamily, PermissionManager::METHOD_READ, false))
					$packageFamiliesFiltered[] = $packageFamily;
			}
			return $packageFamiliesFiltered;
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getPackage($id) {
		$package = $this->db->selectPackage($id);
		if(empty($package)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_READ);
		return $package;
	}
	public function getPackageGroup($id) {
		$packageGroup = $this->db->selectPackageGroup($id);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_READ);
		return $packageGroup;
	}
	public function getPackageFamily($id) {
		$packageFamily = $this->db->selectPackageFamily($id);
		if(empty($packageFamily)) throw new NotFoundException();
		$this->checkPermission($packageFamily, PermissionManager::METHOD_READ);
		return $packageFamily;
	}
	public function createPackage($name, $version, $notes,
		$installProcedure, $installProcedureSuccessReturnCodes, $installProcedurePostAction, $upgradeBehavior,
		$uninstallProcedure, $uninstallProcedureSuccessReturnCodes, $downloadForUninstall, $uninstallProcedurePostAction,
		$lineEndings, $compatibleOs, $compatibleOsVersion, $compatibleArchitecture, $licenseCount, $tmpFiles) {

		// permission/input checks
		$license = new LicenseCheck($this->db);
		if(!$license->isValid()) throw new Exception(LANG('your_license_is_invalid'));

		$this->checkPermission(new Models\Package(), PermissionManager::METHOD_CREATE);

		if(empty($name) || empty($installProcedure) || empty($version)) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}
		if(!empty($this->db->selectAllPackageByPackageFamilyNameAndVersion($name, $version))) {
			throw new InvalidRequestException(LANG('package_exists_with_version'));
		}
		if($licenseCount < 0) {
			$licenseCount = null;
		}
		if(empty($lineEndings)) {
			$lineEndings = null;
		}

		// decide what to do with uploaded files
		$tmpArchivePath = null;
		if(count($tmpFiles) == 1 && file_exists(array_values($tmpFiles)[0])) {
			// create zip with uploaded file if uploaded file is not already a single zip file
			$filePath = array_values($tmpFiles)[0];
			$fileName = array_keys($tmpFiles)[0];
			$mimeType = mime_content_type($filePath);
			if($mimeType != 'application/zip') {
				$newTmpFilePath = '/tmp/oco-'.uniqid().'.tmp.zip';
				$zip = new ZipArchive();
				if(!$zip->open($newTmpFilePath, ZipArchive::CREATE)) {
					throw new Exception(LANG('cannot_create_zip_file'));
				}
				$zip->addFile($filePath, basename($fileName));
				$zip->close();
				$tmpArchivePath = $newTmpFilePath;
			} else {
				$tmpArchivePath = $filePath;
			}
		} elseif(count($tmpFiles) > 1) {
			// create zip with uploaded files
			$newTmpFilePath = '/tmp/oco-'.uniqid().'.tmp.zip';
			$zip = new ZipArchive();
			if(!$zip->open($newTmpFilePath, ZipArchive::CREATE)) {
				throw new Exception(LANG('cannot_create_zip_file'));
			}
			$atleastOne = false;
			foreach($tmpFiles as $fileName => $filePath) {
				if(!file_exists($filePath)) continue;
				$zip->addFile($filePath, $fileName);
				$atleastOne = true;
			}
			$zip->close();
			if($atleastOne) $tmpArchivePath = $newTmpFilePath;
		}

		// resolve MSI placeholder if set
		if(!empty($tmpFiles)) {
			$replaced = MsiInfo::resolvePlaceholders($tmpFiles, [
				'installProcedure' => $installProcedure,
				'uninstallProcedure' => $uninstallProcedure,
				'version' => $version,
				'description' => $notes,
			]);
			$installProcedure = $replaced['installProcedure'];
			$uninstallProcedure = $replaced['uninstallProcedure'];
			$version = $replaced['version'];
			$notes = $replaced['description'];
			if(empty($name) || empty($installProcedure) || empty($version)) {
				throw new InvalidRequestException(LANG('please_fill_required_fields'));
			}
		}

		// insert into database
		$packageFamilyId = null;
		$existingPackageFamily = $this->db->selectPackageFamilyByName($name);
		if($existingPackageFamily === null) {
			$this->checkPermission(new Models\PackageFamily(), PermissionManager::METHOD_CREATE);

			$packageFamilyId = $this->db->insertPackageFamily($name, '');
		} else {
			$this->checkPermission($existingPackageFamily, PermissionManager::METHOD_CREATE);

			$packageFamilyId = $existingPackageFamily->id;
		}
		if(!$packageFamilyId) {
			throw new Exception(LANG('database_error'));
		}
		$insertId = $this->db->insertPackage(
			$packageFamilyId, $version, $notes,
			$installProcedure,
			$installProcedureSuccessReturnCodes,
			$installProcedurePostAction,
			$upgradeBehavior,
			$uninstallProcedure,
			$uninstallProcedureSuccessReturnCodes,
			$downloadForUninstall,
			$uninstallProcedurePostAction,
			$lineEndings,
			$compatibleOs, $compatibleOsVersion, $compatibleArchitecture,
			$licenseCount,
			$this->su->id
		);
		if(!$insertId) {
			throw new Exception(LANG('database_error'));
		}

		// move file to payload dir
		if($tmpArchivePath != null && file_exists($tmpArchivePath)) {
			$finalFileName = intval($insertId).'.zip';
			$finalFilePath = PACKAGE_PATH.'/'.$finalFileName;
			$result = rename($tmpArchivePath, $finalFilePath);
			if(!$result) {
				error_log('Can not move uploaded file to: '.$finalFilePath);
				$this->db->deletePackage($insertId);
				throw new Exception(LANG('cannot_move_uploaded_file'));
			}
		}

		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.package.create', ['package_family_id'=>$packageFamilyId, 'version'=>$version]);
		return $insertId;
	}
	public function addPackageToGroup($packageId, $groupId) {
		$package = $this->db->selectPackage($packageId);
		if(empty($package)) throw new NotFoundException();
		$packageGroup = $this->db->selectPackageGroup($groupId);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_WRITE);
		$this->checkPermission($packageGroup, PermissionManager::METHOD_WRITE);

		if(count($this->db->selectAllPackageByIdAndPackageGroupId($package->id, $packageGroup->id)) == 0) {
			// adding a package to a group targeted by deployment rules deploys it to the rules' computers
			foreach($this->db->selectAllDeploymentRuleByPackageGroupId($packageGroup->id) as $dr) {
				$this->assertDeploymentRuleDeployable($dr->name,
					$this->db->selectAllComputerByComputerGroupId($dr->computer_group_id), [$package]
				);
			}
			$this->db->insertPackageGroupMember($package->id, $packageGroup->id);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageGroup->id, 'oco.package_group.add_member', ['package_id'=>$package->id]);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.add_to_group', ['package_group_id'=>$packageGroup->id]);
		}
	}
	public function removePackageFromGroup($packageId, $groupId) {
		$package = $this->db->selectPackage($packageId);
		if(empty($package)) throw new NotFoundException();
		$packageGroup = $this->db->selectPackageGroup($groupId);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_WRITE);

		$this->db->deletePackageFromGroup($package->id, $packageGroup->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageGroup->id, 'oco.package_group.remove_member', ['package_id'=>$package->id]);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.remove_from_group', ['package_group_id'=>$packageGroup->id]);
	}
	public function removePackage($id, $force=false) {
		$package = $this->db->selectPackage($id);
		if(empty($package)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_DELETE);

		if(!$force) {
			$jobs = $this->db->selectAllPendingJobByPackageId($id);
			if(count($jobs) > 0) throw new InvalidRequestException(LANG('delete_failed_active_jobs'));

			$dependentPackages = $this->db->selectAllPackageDependencyByDependentPackageId($id);
			if(count($dependentPackages) > 0) throw new InvalidRequestException(LANG('delete_failed_dependent_packages'));
		}

		$path = $package->getFilePath();
		if(!empty($path)) unlink($path);

		$result = $this->db->deletePackage($package->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.delete', json_encode($package));
		return $result;
	}
	public function removePackageFamily($id) {
		$packageFamily = $this->db->selectPackageFamily($id);
		if(empty($packageFamily)) throw new NotFoundException();
		$this->checkPermission($packageFamily, PermissionManager::METHOD_DELETE);

		$packages = $this->db->selectAllPackageByPackageFamilyId($id);
		if(count($packages) > 0) throw new InvalidRequestException(LANG('delete_failed_package_family_contains_packages'));

		$result = $this->db->deletePackageFamily($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageFamily->id, 'oco.package_family.delete', json_encode($packageFamily));
		return $result;
	}
	public function createPackageGroup($name, $parentGroupId=null) {
		if($parentGroupId == null) {
			$this->checkPermission(new Models\PackageGroup(), PermissionManager::METHOD_CREATE);
		} else {
			$packageGroup = $this->db->selectPackageGroup($parentGroupId);
			if(empty($packageGroup)) throw new NotFoundException();
			$this->checkPermission($packageGroup, PermissionManager::METHOD_CREATE);
		}

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$insertId = $this->db->insertPackageGroup($name, $parentGroupId);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.package_group.create', ['name'=>$name, 'parent_packge_group_id'=>$parentGroupId]);
		return $insertId;
	}
	public function removePackageGroup($id, $force=false) {
		$packageGroup = $this->db->selectPackageGroup($id);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_DELETE);

		if(!$force) {
			$subgroups = $this->db->selectAllPackageGroupByParentPackageGroupId($id);
			if(count($subgroups) > 0) throw new InvalidRequestException(LANG('delete_failed_subgroups'));
		}

		$result = $this->db->deletePackageGroup($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageGroup->id, 'oco.package_group.delete', json_encode($packageGroup));
		return $result;
	}
	public function editPackageFamily($id, $name, $licenseCount, $notes) {
		$packageFamily = $this->db->selectPackageFamily($id);
		if(empty($packageFamily)) throw new NotFoundException();
		$this->checkPermission($packageFamily, PermissionManager::METHOD_WRITE);

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if($licenseCount < 0) {
			$licenseCount = null;
		}
		$this->db->updatePackageFamily($packageFamily->id, $name, $licenseCount, $notes, $packageFamily->icon);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageFamily->id, 'oco.package_family.update', ['name'=>$name, 'notes'=>$notes]);
	}
	public function editPackageFamilyIcon($id, $icon) {
		$packageFamily = $this->db->selectPackageFamily($id);
		if(empty($packageFamily)) throw new NotFoundException();
		$this->checkPermission($packageFamily, PermissionManager::METHOD_WRITE);

		$this->db->updatePackageFamily($packageFamily->id, $packageFamily->name, $packageFamily->license_count, $packageFamily->notes, $icon);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageFamily->id, 'oco.package_family.update', ['icon'=>base64_encode($icon)]);
	}
	public function addPackageDependency($packageId, $dependentPackageId) {
		$package = $this->db->selectPackage($packageId);
		if(empty($package)) throw new NotFoundException();
		$dependentPackage = $this->db->selectPackage($dependentPackageId);
		if(empty($dependentPackage)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_WRITE);
		$this->checkPermission($dependentPackage, PermissionManager::METHOD_WRITE);

		$this->db->insertPackageDependency($package->id, $dependentPackage->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.add_dependency', ['dependent_package_id'=>$dependentPackage->id]);
	}
	public function removePackageDependency($packageId, $dependentPackageId) {
		$package = $this->db->selectPackage($packageId);
		if(empty($package)) throw new NotFoundException();
		$dependentPackage = $this->db->selectPackage($dependentPackageId);
		if(empty($dependentPackage)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_WRITE);
		$this->checkPermission($dependentPackage, PermissionManager::METHOD_WRITE);

		$this->db->deletePackageDependencyByPackageIdAndDependentPackageId($package->id, $dependentPackage->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.remove_dependency', ['dependent_package_id'=>$dependentPackage->id]);
	}
	public function editPackage($id, $packageFamilyId, $version, $notes, $installProcedure, $installProcedureSuccessReturnCodes, $installProcedurePostAction, $upgradeBehavior, $uninstallProcedure, $uninstallProcedureSuccessReturnCodes, $downloadForUninstall, $uninstallProcedurePostAction, $lineEndings, $compatibleOs, $compatibleOsVersion, $compatibleArchitecture, $licenseCount, $tmpFiles) {
		$package = $this->db->selectPackage($id);
		if(empty($package)) throw new NotFoundException();
		$this->checkPermission($package, PermissionManager::METHOD_WRITE);

		$package_family = $this->db->selectPackageFamily($packageFamilyId);
		if(empty($package_family)) throw new NotFoundException();
		$this->checkPermission($package_family, PermissionManager::METHOD_WRITE);

		if(empty(trim($version))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if($licenseCount < 0) {
			$licenseCount = null;
		}
		if(empty($lineEndings)) {
			$lineEndings = null;
		}
		if(!is_numeric($installProcedurePostAction)
		|| !in_array($installProcedurePostAction, [Models\Package::POST_ACTION_NONE, Models\Package::POST_ACTION_RESTART, Models\Package::POST_ACTION_SHUTDOWN, Models\Package::POST_ACTION_EXIT])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(!is_numeric($upgradeBehavior)
		|| !in_array($upgradeBehavior, [Models\Package::UPGRADE_BEHAVIOR_NONE, Models\Package::UPGRADE_BEHAVIOR_IMPLICIT_REMOVES_PREV_VERSION, Models\Package::UPGRADE_BEHAVIOR_EXPLICIT_UNINSTALL_JOBS])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(!is_numeric($uninstallProcedurePostAction)
		|| !in_array($uninstallProcedurePostAction, [Models\Package::POST_ACTION_NONE, Models\Package::POST_ACTION_RESTART, Models\Package::POST_ACTION_SHUTDOWN])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(intval($downloadForUninstall) !== 0 && intval($downloadForUninstall) !== 1) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		$existenceCheck = $this->db->selectAllPackageByPackageFamilyNameAndVersion($package_family->name, $version);
		if(!empty($existenceCheck) && $existenceCheck[0]->id != $id) {
			throw new InvalidRequestException(LANG('package_exists_with_version'));
		}

		// deployment rules copy the current package procedures/payload into their jobs on (re-)evaluation,
		// so changing these attributes of a package used by a rule is equivalent to deploying it
		$norm = function($v) { return is_array($v) ? json_encode($v) : (string)$v; };
		if($tmpFiles !== null
		|| $norm($packageFamilyId) !== $norm($package->package_family_id)
		|| $norm($installProcedure) !== $norm($package->install_procedure)
		|| $norm($installProcedureSuccessReturnCodes) !== $norm($package->install_procedure_success_return_codes)
		|| intval($installProcedurePostAction) !== intval($package->install_procedure_post_action)
		|| intval($upgradeBehavior) !== intval($package->upgrade_behavior)
		|| $norm($uninstallProcedure) !== $norm($package->uninstall_procedure)
		|| $norm($uninstallProcedureSuccessReturnCodes) !== $norm($package->uninstall_procedure_success_return_codes)
		|| intval($downloadForUninstall) !== intval($package->download_for_uninstall)
		|| intval($uninstallProcedurePostAction) !== intval($package->uninstall_procedure_post_action)
		|| $norm($lineEndings) !== $norm($package->line_endings)
		|| $norm($compatibleOs) !== $norm($package->compatible_os)
		|| $norm($compatibleOsVersion) !== $norm($package->compatible_os_version)
		|| $norm($compatibleArchitecture) !== $norm($package->compatible_architecture)) {
			$this->assertDeploymentRulesAllowPackageEdit($package, $packageFamilyId);
		}

		// decide what to do with uploaded files
		$tmpArchivePath = null;
		if($tmpFiles !== null) {
			if(count($tmpFiles) == 1 && file_exists(array_values($tmpFiles)[0])) {
				// create zip with uploaded file if uploaded file is not already a single zip file
				$filePath = array_values($tmpFiles)[0];
				$fileName = array_keys($tmpFiles)[0];
				$mimeType = mime_content_type($filePath);
				if($mimeType != 'application/zip') {
					$newTmpFilePath = '/tmp/oco-'.uniqid().'.tmp.zip';
					$zip = new ZipArchive();
					if(!$zip->open($newTmpFilePath, ZipArchive::CREATE)) {
						throw new Exception(LANG('cannot_create_zip_file'));
					}
					$zip->addFile($filePath, basename($fileName));
					$zip->close();
					$tmpArchivePath = $newTmpFilePath;
				} else {
					$tmpArchivePath = $filePath;
				}
			} elseif(count($tmpFiles) > 1) {
				// create zip with uploaded files
				$newTmpFilePath = '/tmp/oco-'.uniqid().'.tmp.zip';
				$zip = new ZipArchive();
				if(!$zip->open($newTmpFilePath, ZipArchive::CREATE)) {
					throw new Exception(LANG('cannot_create_zip_file'));
				}
				$atleastOne = false;
				foreach($tmpFiles as $fileName => $filePath) {
					if(!file_exists($filePath)) continue;
					$zip->addFile($filePath, $fileName);
					$atleastOne = true;
				}
				$zip->close();
				if($atleastOne) $tmpArchivePath = $newTmpFilePath;
			}

			// resolve MSI placeholder if set
			$replaced = MsiInfo::resolvePlaceholders($tmpFiles, [
				'installProcedure' => $installProcedure,
				'uninstallProcedure' => $uninstallProcedure,
				'version' => $version,
				'description' => $notes,
			]);
			$installProcedure = $replaced['installProcedure'];
			$uninstallProcedure = $replaced['uninstallProcedure'];
			$version = $replaced['version'];
			$notes = $replaced['description'];
		}

		// update in database
		$this->db->updatePackage($package->id,
			$packageFamilyId,
			$version,
			$notes,
			$installProcedure,
			$installProcedureSuccessReturnCodes,
			intval($installProcedurePostAction),
			intval($upgradeBehavior),
			$uninstallProcedure,
			$uninstallProcedureSuccessReturnCodes,
			intval($downloadForUninstall),
			intval($uninstallProcedurePostAction),
			$lineEndings,
			$compatibleOs,
			$compatibleOsVersion,
			$compatibleArchitecture,
			$licenseCount,
			$this->su->id,
		);

		// replace file in payload dir
		if($tmpFiles !== null) {
			$finalFileName = intval($package->id).'.zip';
			$finalFilePath = PACKAGE_PATH.'/'.$finalFileName;
			if(file_exists($finalFilePath)) {
				unlink($finalFilePath);
			}
			if($tmpArchivePath != null && file_exists($tmpArchivePath)) {
				$result = rename($tmpArchivePath, $finalFilePath);
				if(!$result) {
					error_log('Can not move uploaded file to: '.$finalFilePath);
					throw new Exception(LANG('cannot_move_uploaded_file'));
				}
			}
		}

		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.update', [
			'version'=>$version,
			'compatible_os'=>$compatibleOs,
			'compatible_os_version'=>$compatibleOsVersion,
			'compatible_architecture'=>$compatibleArchitecture,
			'notes'=>$notes,
			'install_procedure'=>$installProcedure,
			'install_procedure_success_return_codes'=>$installProcedureSuccessReturnCodes,
			'install_procedure_post_action'=>$installProcedurePostAction,
			'uninstall_procedure'=>$uninstallProcedure,
			'uninstall_procedure_success_return_codes'=>$uninstallProcedureSuccessReturnCodes,
			'uninstall_procedure_post_action'=>$uninstallProcedurePostAction,
			'download_for_uninstall'=>$downloadForUninstall,
		]);
	}
	public function reorderPackageInGroup($groupId, $oldPos, $newPos) {
		$packageGroup = $this->db->selectPackageGroup($groupId);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_WRITE);

		$this->db->reorderPackageInGroup($packageGroup->id, intval($oldPos), intval($newPos));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageGroup->id, 'oco.package_group.reorder', ['old_pos'=>$oldPos, 'new_pos'=>$newPos]);
	}
	public function renamePackageGroup($id, $newName) {
		$packageGroup = $this->db->selectPackageGroup($id);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_DELETE);

		if(empty(trim($newName))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$this->db->updatePackageGroup($packageGroup->id, $newName);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $packageGroup->id, 'oco.package_group.update', ['name'=>$newName]);
	}

	/*** Deployment / Job Container Operations ***/
	public function getDeploymentRules(Object $filterRessource=null) {
		if($filterRessource === null) {
			$deploymentRulesFiltered = [];
			foreach($this->db->selectAllDeploymentRule() as $deploymentRule) {
				if($this->checkPermission($deploymentRule, PermissionManager::METHOD_READ, false))
					$deploymentRulesFiltered[] = $deploymentRule;
			}
			return $deploymentRulesFiltered;
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getDeploymentRule($id) {
		$deploymentRule = $this->db->selectDeploymentRule($id);
		if(empty($deploymentRule)) throw new NotFoundException();
		$this->checkPermission($deploymentRule, PermissionManager::METHOD_READ);
		return $deploymentRule;
	}
	public function evaluateDeploymentRule($id) {
		$deploymentRule = $this->db->selectDeploymentRule($id);
		if(empty($deploymentRule)) throw new NotFoundException();
		$this->checkPermission($deploymentRule, PermissionManager::METHOD_WRITE);
		return $this->db->evaluateDeploymentRule($deploymentRule->id);
	}
	public function createDeploymentRule($name, $notes, $enabled, $computer_group_id, $package_group_id, $priority) {
		$this->checkPermission(new Models\DeploymentRule(), PermissionManager::METHOD_CREATE);

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!in_array($enabled, ['0', '1'])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(!is_numeric($priority) || intval($priority) < -100 || intval($priority) > 100) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		$computerGroup = $this->db->selectComputerGroup($computer_group_id);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);
		$packageGroup = $this->db->selectPackageGroup($package_group_id);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_WRITE);
		$this->assertDeploymentRuleDeployable($name,
			$this->db->selectAllComputerByComputerGroupId($computerGroup->id),
			$this->db->selectAllPackageByPackageGroupId($packageGroup->id)
		);

		$insertId = $this->db->insertDeploymentRule($name, $notes, $this->su->id, $enabled, $computer_group_id, $package_group_id, $priority);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.deployment_rule.create', [
			'name'=>$name,
			'notes'=>$notes,
			'enabled'=>$enabled,
			'computer_group_id'=>$computer_group_id,
			'package_group_id'=>$package_group_id,
			'priority'=>$priority,
		]);
		return $insertId;
	}
	public function editDeploymentRule($id, $name, $notes, $enabled, $computer_group_id, $package_group_id, $priority) {
		$dr = $this->db->selectDeploymentRule($id);
		if(empty($dr)) throw new NotFoundException();
		$this->checkPermission($dr, PermissionManager::METHOD_WRITE);

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!in_array($enabled, ['0', '1'])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(!is_numeric($priority) || intval($priority) < -100 || intval($priority) > 100) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		$computerGroup = $this->db->selectComputerGroup($computer_group_id);
		if(empty($computerGroup)) throw new NotFoundException();
		$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);
		$packageGroup = $this->db->selectPackageGroup($package_group_id);
		if(empty($packageGroup)) throw new NotFoundException();
		$this->checkPermission($packageGroup, PermissionManager::METHOD_WRITE);
		$this->assertDeploymentRuleDeployable($name,
			$this->db->selectAllComputerByComputerGroupId($computerGroup->id),
			$this->db->selectAllPackageByPackageGroupId($packageGroup->id)
		);

		$this->db->updateDeploymentRule($dr->id, $name, $notes, $enabled, $computer_group_id, $package_group_id, $priority);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $dr->id, 'oco.deployment_rule.update', [
			'name'=>$name,
			'notes'=>$notes,
			'enabled'=>$enabled,
			'computer_group_id'=>$computer_group_id,
			'package_group_id'=>$package_group_id,
			'priority'=>$priority,
		]);
	}
	public function renewDeploymentRuleJob($renewDeploymentRuleId, $renewJobIds) {
		$container = $this->db->selectDeploymentRule($renewDeploymentRuleId);
		if(!$container) throw new NotFoundException();
		$this->checkPermission($container, PermissionManager::METHOD_WRITE);
		$jobIds = [];
		foreach($this->db->selectAllDynamicJobByDeploymentRuleId($container->id) as $job) {
			if(!empty($renewJobIds) && !in_array($job->id, $renewJobIds)) continue;
			// check compatibility
			$package = $this->db->selectPackage($job->package_id);
			$computer = $this->db->selectComputer($job->computer_id);
			if(!CoreLogic::isAttributeCompatible($computer, 'os', $package->compatible_os)
			|| !CoreLogic::isAttributeCompatible($computer, 'os_version', $package->compatible_os_version)
			|| !CoreLogic::isAttributeCompatible($computer, 'architecture', $package->compatible_architecture)) {
				continue;
			}
			if($job->isFailed()) {
				// renewing a job deploys the package again
				$this->assertDeploymentRuleDeployable($container->name, [$computer], [$package]);
				$jobIds[] = $job->id;
			}
		}
		if(!$this->db->updateDynamicJob($jobIds, Models\Job::STATE_WAITING_FOR_AGENT, null/*download_progress*/, null/*return_code*/, ''/*messgae*/))
			throw new InvalidRequestException(LANG('no_failed_jobs'));
	}
	/* A deployment rule turns group membership into jobs. Every change which makes a rule
	   create (or update) jobs therefore requires deploy permission for all affected computers
	   and packages, equal to the checks in deploy(). The check uses the permissions of the
	   user making the change. */
	private function assertDeploymentRuleDeployable(string $ruleName, array $computers, array $packages) {
		foreach($packages as $p) {
			if(!$this->checkPermission($p, PermissionManager::METHOD_DEPLOY, false))
				throw new DeploymentRulePermissionException(strtr(LANG('deployment_rule_package_deploy_denied'), [
					'%1' => $ruleName, '%2' => $p->getFullName(),
				]));
		}
		foreach($computers as $c) {
			if(!$this->checkPermission($c, PermissionManager::METHOD_DEPLOY, false))
				throw new DeploymentRulePermissionException(strtr(LANG('deployment_rule_computer_deploy_denied'), [
					'%1' => $ruleName, '%2' => $c->hostname,
				]));
		}
	}
	private function assertDeploymentRulesAllowPackageEdit(Models\Package $package, $newPackageFamilyId) {
		$installedOnComputerIds = [];
		foreach($this->db->selectAllComputerPackageByPackageId($package->id) as $cp) {
			$installedOnComputerIds[$cp->computer_id] = true;
		}
		// rules containing this package: create install jobs for all their computers
		$rules = [];
		foreach($this->db->selectAllPackageGroupByPackageId($package->id) as $pg) {
			foreach($this->db->selectAllDeploymentRuleByPackageGroupId($pg->id) as $dr) {
				$rules[$dr->id] = ['rule'=>$dr, 'installed_only'=>false];
			}
		}
		// rules containing other packages of the (old or new) family: may create uninstall
		// jobs (with this package's uninstall procedure) on computers where it is installed
		if(!empty($installedOnComputerIds)) {
			foreach(array_unique([intval($package->package_family_id), intval($newPackageFamilyId)]) as $familyId) {
				foreach($this->db->selectAllPackageByPackageFamilyId($familyId) as $fp) {
					foreach($this->db->selectAllPackageGroupByPackageId($fp->id) as $pg) {
						foreach($this->db->selectAllDeploymentRuleByPackageGroupId($pg->id) as $dr) {
							if(isset($rules[$dr->id])) continue;
							$rules[$dr->id] = ['rule'=>$dr, 'installed_only'=>true];
						}
					}
				}
			}
		}
		foreach($rules as $entry) {
			$computers = [];
			foreach($this->db->selectAllComputerByComputerGroupId($entry['rule']->computer_group_id) as $c) {
				if($entry['installed_only'] && !isset($installedOnComputerIds[$c->id])) continue;
				$computers[] = $c;
			}
			if($entry['installed_only'] && empty($computers)) continue;
			$this->assertDeploymentRuleDeployable($entry['rule']->name, $computers, [$package]);
		}
	}
	public function removeDeploymentRule($id) {
		$dr = $this->db->selectDeploymentRule($id);
		if(empty($dr)) throw new NotFoundException();
		$this->checkPermission($dr, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteDeploymentRule($dr->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $dr->id, 'oco.deployment_rule.delete', json_encode($dr));
		return $result;
	}
	public function getJobContainers($selfService) {
		$jobContainersFiltered = [];
		foreach($this->db->selectAllJobContainer($selfService) as $jobContainer) {
			if($this->checkPermission($jobContainer, PermissionManager::METHOD_READ, false))
				$jobContainersFiltered[] = $jobContainer;
		}
		return $jobContainersFiltered;
	}
	public function getJobContainer($id) {
		$jobContainer = $this->db->selectJobContainer($id);
		if(empty($jobContainer)) throw new NotFoundException();
		$this->checkPermission($jobContainer, PermissionManager::METHOD_READ);
		return $jobContainer;
	}
	public function deploy($name, $description, $computerIds, $computerGroupIds, $computerReportIds, $packageIds, $packageGroupIds, $packageReportIds, $dateStart, $dateEnd, $useWol, $shutdownWakedAfterCompletion, $restartTimeout, $forceInstallSameVersion, $sequenceMode, $priority, $constraintIpRanges=[], $constraintTimeFrames=[], $selfService=0) {
		$this->checkPermission(new Models\JobContainer(), PermissionManager::METHOD_CREATE);

		// check user input
		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(empty($restartTimeout) || empty($dateStart) || strtotime($dateStart) === false) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}
		if(!empty($dateEnd) // check end date if not empty
		&& (strtotime($dateEnd) === false || strtotime($dateStart) >= strtotime($dateEnd))
		) {
			throw new InvalidRequestException(LANG('end_time_before_start_time'));
		}
		if($sequenceMode != Models\JobContainer::SEQUENCE_MODE_IGNORE_FAILED
		&& $sequenceMode != Models\JobContainer::SEQUENCE_MODE_ABORT_AFTER_FAILED) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if($priority < -100 || $priority > 100) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}

		// check if given IDs exists and add them to a consolidated array
		$computer_ids = [];
		$packages = [];
		$computer_group_ids = [];
		$package_group_ids = [];
		$computer_report_ids = [];
		$package_report_ids = [];
		if(!empty($computerIds)) foreach($computerIds as $computer_id) {
			$tmpComputer = $this->db->selectComputer($computer_id);
			if($tmpComputer == null) continue;
			if(!$this->checkPermission($tmpComputer, PermissionManager::METHOD_DEPLOY, false)) continue;
			$computer_ids[$computer_id] = $computer_id;
		}
		if(!empty($computerGroupIds)) foreach($computerGroupIds as $computer_group_id) {
			$tmpComputerGroup = $this->db->selectComputerGroup($computer_group_id);
			if($tmpComputerGroup == null) continue;
			$computer_group_ids[] = $computer_group_id;
		}
		if(!empty($computerReportIds)) foreach($computerReportIds as $computer_report_id) {
			$tmpComputerReport = $this->db->selectReport($computer_report_id);
			if($tmpComputerReport == null) continue;
			$computer_report_ids[] = $computer_report_id;
		}

		if(!empty($packageIds)) foreach($packageIds as $package_id) {
			$packages = $packages + $this->compileDeployPackageArray($package_id);
		}
		if(!empty($packageGroupIds)) foreach($packageGroupIds as $package_group_id) {
			$tmpPackageGroup = $this->db->selectPackageGroup($package_group_id);
			if($tmpPackageGroup == null) continue;
			$package_group_ids[] = $package_group_id;
		}
		if(!empty($packageReportIds)) foreach($packageReportIds as $package_report_id) {
			$tmpPackageReport = $this->db->selectReport($package_report_id);
			if($tmpPackageReport == null) continue;
			$package_report_ids[] = $package_report_id;
		}

		// add all group members
		foreach($computer_group_ids as $computer_group_id) {
			foreach($this->db->selectAllComputerByComputerGroupId($computer_group_id) as $c) {
				if(!$this->checkPermission($c, PermissionManager::METHOD_DEPLOY, false)) continue;
				$computer_ids[$c->id] = $c->id;
			}
		}
		foreach($package_group_ids as $package_group_id) {
			foreach($this->db->selectAllPackageByPackageGroupId($package_group_id) as $p) {
				$packages = $packages + $this->compileDeployPackageArray($p->id);
			}
		}

		// add all report results
		foreach($computer_report_ids as $computer_report_id) {
			//try { // ignore report with syntax errors
				foreach($this->executeReport($computer_report_id) as $row) {
					$c = $this->db->selectComputer($row['computer_id']);
					if(empty($c) || !$this->checkPermission($c, PermissionManager::METHOD_DEPLOY, false)) continue;
					$computer_ids[$c->id] = $c->id;
				}
			//} catch(Exception $ignored) {
			//	// in case of execption we have a pending transaction
			//	$this->db->getDbHandle()->rollBack();
			//}
		}
		foreach($package_report_ids as $package_report_id) {
			//try { // ignore report with syntax errors
				foreach($this->executeReport($package_report_id) as $row) {
					$p = $this->db->selectPackage($row['package_id']);
					if(empty($p)) continue;
					$packages = $packages + $this->compileDeployPackageArray($p->id);
				}
			//} catch(Exception $ignored) {
			//	// in case of execption we have a pending transaction
			//	$this->db->getDbHandle()->rollBack();
			//}
		}

		// check if there are any computer & packages
		if(count($computer_ids) == 0 || count($packages) == 0) {
			throw new InvalidRequestException(LANG('no_jobs_created'));
		}

		// wol handling
		$wolSent = -1;
		if($useWol) {
			if(strtotime($dateStart) <= time()) {
				// instant WOL if start time is already in the past
				$wolSent = 1;
				$wolMacAdresses = [];
				foreach($computer_ids as $cid) {
					foreach($this->db->selectAllComputerNetworkByComputerId($cid) as $cn) {
						$wolMacAdresses[] = $cn->mac;
					}
				}
				$wolController = new WakeOnLan($this->db);
				$wolController->wol($wolMacAdresses, false);
			} else {
				$wolSent = 0;
			}
		}

		// create jobs
		if($jcid = $this->db->insertJobContainer(
			$name, $this->su->id??null, $this->du->id??null,
			empty($dateStart) ? date('Y-m-d H:i:s') : $dateStart,
			empty($dateEnd) ? null : $dateEnd,
			$description,
			$wolSent, $shutdownWakedAfterCompletion,
			$sequenceMode, $priority,
			$this->compileIpRanges($constraintIpRanges), $this->compileTimeFrames($constraintTimeFrames),
			$selfService
		)) {
			foreach($computer_ids as $computer_id) {

				$tmpComputer = $this->db->selectComputer($computer_id);
				$createdUninstallJobs = [];
				$sequence = 1;

				foreach($packages as $pid => $package) {

					$targetJobState = Models\Job::STATE_WAITING_FOR_AGENT;

					// check compatibility
					if(!self::isAttributeCompatible($tmpComputer, 'os', $package['compatible_os'])
					|| !self::isAttributeCompatible($tmpComputer, 'os_version', $package['compatible_os_version'])
					|| !self::isAttributeCompatible($tmpComputer, 'architecture', $package['compatible_architecture'])) {
						// create failed job
						if($this->db->insertStaticJob($jcid, $computer_id,
							$pid, $package['procedure'], $package['success_return_codes'],
							0/*upgrade_behavior*/, 0/*is_uninstall*/, $package['download'] ? 1 : 0/*download*/,
							$package['install_procedure_post_action'], $restartTimeout,
							$sequence, Models\Job::STATE_OS_INCOMPATIBLE
						)) {
							$sequence ++;
						}
						continue;
					}

					foreach($this->db->selectAllComputerPackageByComputerId($computer_id) as $cp) {
						// ignore if it is an automatically added dependency package and version is the same as already installed
						if($package['is_dependency'] && intval($pid) === intval($cp->package_id)) continue 2;

						// if the same version is already installed, add a informative job with status STATE_ALREADY_INSTALLED
						if(intval($cp->package_id) === intval($pid) && empty($forceInstallSameVersion)) {
							$targetJobState = Models\Job::STATE_ALREADY_INSTALLED;
							break;
						}

						// uninstall it, if it is from the same package family ...
						if($cp->package_family_id === $package['package_family_id']) {
							$cpp = $this->db->selectPackage($cp->package_id, null);
							if($cpp == null) continue;
							// ... but not, if this uninstall job was already created
							if(in_array($cp->id, $createdUninstallJobs)) continue;
							// ... and not, if installation implicitly removes previous versions
							if($package['upgrade_behavior'] != Models\Package::UPGRADE_BEHAVIOR_EXPLICIT_UNINSTALL_JOBS) continue;
							$createdUninstallJobs[] = $cp->id;
							$this->db->insertStaticJob($jcid, $computer_id,
								$cpp->id, $cpp->compileUninstallProcedure(), $cpp->uninstall_procedure_success_return_codes,
								0/*upgrade_behavior*/, 1/*is_uninstall*/, ($cpp->download_for_uninstall&&$cpp->getFilePath()) ? 1 : 0,
								$cpp->uninstall_procedure_post_action, $restartTimeout,
								$sequence, Models\Job::STATE_WAITING_FOR_AGENT
							);
							$sequence ++;
						}
					}

					// create installation job
					if($this->db->insertStaticJob($jcid, $computer_id,
						$pid, $package['procedure'], $package['success_return_codes'],
						$package['upgrade_behavior'], 0/*is_uninstall*/, $package['download'] ? 1 : 0/*download*/,
						$package['install_procedure_post_action'], $restartTimeout,
						$sequence, $targetJobState
					)) {
						$sequence ++;
					}

				}

			}

			// if instant WOL: check if computers are currently online (to know if we should shut them down after all jobs are done)
			if(strtotime($dateStart) <= time() && $useWol && $shutdownWakedAfterCompletion) {
				$this->db->setComputerOnlineStateForWolShutdown($jcid);
			}

		}

		$jobs = $this->db->selectAllStaticJobByJobContainer($jcid);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username??'SYSTEM', $jcid, 'oco.job_container.create', ['name'=>$name, 'jobs'=>$jobs]);
		return $jcid;
	}
	static function isAttributeCompatible(Models\Computer $computer, string $attribute, string|null $compatible) {
		if(empty($compatible) || empty($computer->$attribute)) {
			return true;
		} else {
			foreach(explode("\n", $compatible) as $c) {
				if(trim($c) === trim($computer->$attribute)) {
					return true;
				}
			}
			return false;
		}
	}
	private function compileIpRanges(Array $constraintIpRanges) {
		$validatedIpRanges = [];
		if(!empty($constraintIpRanges) && is_array($constraintIpRanges)) {
			foreach($constraintIpRanges as $range) {
				if(!is_string($range)) continue;
				$trimmedRange = trim($range);
				if(empty($trimmedRange)) continue;
				// for IP syntax check only (throws error if invalid)
				if(startsWith($trimmedRange, '!')) {
					isIpInRange('0.0.0.0', ltrim($trimmedRange, '!'));
				} else {
					isIpInRange('0.0.0.0', $trimmedRange);
				}
				// add to IP range constraint array
				$validatedIpRanges[] = trim($range);
			}
		}
		return empty($validatedIpRanges) ? null : implode(', ', $validatedIpRanges);
	}
	private function compileTimeFrames(Array $constraintTimeFrames) {
		$validatedTimeFrames = [];
		if(!empty($constraintTimeFrames) && is_array($constraintTimeFrames)) {
			foreach($constraintTimeFrames as $range) {
				if(!is_string($range)) continue;
				$trimmedRange = trim($range);
				if(empty($trimmedRange)) continue;
				// for IP syntax check only (throws error if invalid)
				if(startsWith($trimmedRange, '!')) {
					isTimeInRange(ltrim($trimmedRange, '!'));
				} else {
					isTimeInRange($trimmedRange);
				}
				// add to IP range constraint array
				$validatedTimeFrames[] = trim($range);
			}
		}
		return empty($validatedTimeFrames) ? null : implode(', ', $validatedTimeFrames);
	}
	private function compileDeployPackageArray($packageId, $isDependency=false, $existingPackages=[]) {
		$packages = [];

		// check if id exists
		$p = $this->db->selectPackage($packageId, null);
		if($p == null) return [];

		// check permission
		if(!$this->checkPermission($p, PermissionManager::METHOD_DEPLOY, false)) return [];

		// recursive dependency resolver
		foreach($this->db->selectAllPackageDependencyByPackageId($p->id) as $p2) {
			if(array_key_exists($p2->id, $existingPackages)) continue;
			$packages = $packages + $this->compileDeployPackageArray($p2->id, true, array_merge([$p2->id=>$p2], $existingPackages));
		}

		// add requested package after dependencies
		// note: PHP automatically treats string value $p->id as integer when using numeric strings as array key
		$packages[$p->id] = [
			'package_family_id' => $p->package_family_id,
			'procedure' => $p->compileInstallProcedure(),
			'success_return_codes' => $p->install_procedure_success_return_codes,
			'install_procedure_post_action' => $p->install_procedure_post_action,
			'upgrade_behavior' => $p->upgrade_behavior,
			'compatible_os' => $p->compatible_os,
			'compatible_os_version' => $p->compatible_os_version,
			'compatible_architecture' => $p->compatible_architecture,
			'download' => $p->getFilePath() ? true : false,
			'is_dependency' => $isDependency,
		];

		return $packages;
	}
	public function uninstall($name, $description, $installationIds, $dateStart, $dateEnd, $useWol, $shutdownWakedAfterCompletion, $restartTimeout, $sequenceMode=0, $priority=0, $constraintIpRanges=[], $selfService=0) {
		$this->checkPermission(new Models\JobContainer(), PermissionManager::METHOD_CREATE);

		// check user input
		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(empty($restartTimeout) || empty($dateStart) || strtotime($dateStart) === false) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}
		if(!empty($dateEnd) // check end date if not empty
		&& (strtotime($dateEnd) === false || strtotime($dateStart) >= strtotime($dateEnd))
		) {
			throw new InvalidRequestException(LANG('end_time_before_start_time'));
		}
		if($sequenceMode != Models\JobContainer::SEQUENCE_MODE_IGNORE_FAILED
		&& $sequenceMode != Models\JobContainer::SEQUENCE_MODE_ABORT_AFTER_FAILED) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if($priority < -100 || $priority > 100) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}

		// wol handling
		$computer_ids = [];
		foreach($installationIds as $id) {
			$ap = $this->db->selectComputerPackage($id);
			if(empty($ap)) continue;
			$tmpComputer = $this->db->selectComputer($ap->computer_id);
			if(empty($tmpComputer)) continue;
			if(!$this->checkPermission($tmpComputer, PermissionManager::METHOD_DEPLOY, false)) continue;

			$computer_ids[] = $ap->computer_id;
		}
		$wolSent = -1;
		if($useWol) {
			if(strtotime($dateStart) <= time()) {
				// instant WOL if start time is already in the past
				$wolSent = 1;
				$wolMacAdresses = [];
				foreach($computer_ids as $cid) {
					foreach($this->db->selectAllComputerNetworkByComputerId($cid) as $cn) {
						$wolMacAdresses[] = $cn->mac;
					}
				}
				$wolController = new WakeOnLan($this->db);
				$wolController->wol($wolMacAdresses, false);
			} else {
				$wolSent = 0;
			}
		}

		// check if there are any computer & packages
		if(count($computer_ids) == 0) {
			throw new InvalidRequestException(LANG('no_jobs_created'));
		}

		// create jobs
		$jobs = [];
		$jcid = $this->db->insertJobContainer(
			$name, $this->su->id??null, $this->du->id??null,
			empty($dateStart) ? date('Y-m-d H:i:s') : $dateStart,
			empty($dateEnd) ? null : $dateEnd,
			$description, $wolSent, $shutdownWakedAfterCompletion,
			$sequenceMode, $priority,
			$this->compileIpRanges($constraintIpRanges), '',
			$selfService
		);
		foreach($installationIds as $id) {
			$ap = $this->db->selectComputerPackage($id); if(empty($ap)) continue;
			$p = $this->db->selectPackage($ap->package_id); if(empty($p)) continue;
			$c = $this->db->selectComputer($ap->computer_id); if(empty($c)) continue;

			if(!$this->checkPermission($c, PermissionManager::METHOD_DEPLOY, false)) continue;
			if(!$this->checkPermission($p, PermissionManager::METHOD_DEPLOY, false)) continue;

			$jid = $this->db->insertStaticJob($jcid, $ap->computer_id,
				$ap->package_id, $p->compileUninstallProcedure(), $p->uninstall_procedure_success_return_codes,
				0/*upgrade_behavior*/, 1/*is_uninstall*/, ($p->download_for_uninstall&&$p->getFilePath()) ? 1 : 0,
				$p->uninstall_procedure_post_action, $restartTimeout,
				0/*sequence*/
			);
			$jobs[] = $this->db->selectStaticJob($jid);
		}
		// if instant WOL: check if computers are currently online (to know if we should shut them down after all jobs are done)
		if(strtotime($dateStart) <= time() && $useWol && $shutdownWakedAfterCompletion) {
			$this->db->setComputerOnlineStateForWolShutdown($jcid);
		}

		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username??'SYSTEM', $jcid, 'oco.job_container.create', ['name'=>$name, 'jobs'=>$jobs]);
	}
	public function removeComputerAssignedPackage($id) {
		$computerPackageAssignment = $this->db->selectComputerPackage($id);
		if(!$computerPackageAssignment) throw new NotFoundException();
		$computer = $this->db->selectComputer($computerPackageAssignment->computer_id);
		if(!$computer) throw new NotFoundException();
		$package = $this->db->selectPackage($computerPackageAssignment->package_id);
		if(!$package) throw new NotFoundException();

		$this->checkPermission($computer, PermissionManager::METHOD_WRITE);
		$this->checkPermission($package, PermissionManager::METHOD_WRITE);

		$result = $this->db->deleteComputerPackage($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $package->id, 'oco.package.remove_assignment', ['computer_id'=>$computer->id]);
		return $result;
	}
	public function renewFailedStaticJobsInJobContainer($renewJobContainerId, $renewJobIds, $createNewJobContainer, $name, $description, $dateStart, $dateEnd, $useWol, $shutdownWakedAfterCompletion, $sequenceMode=0, $priority=0) {
		$container = $this->db->selectJobContainer($renewJobContainerId);
		if(!$container) throw new NotFoundException();
		$this->checkPermission($container, PermissionManager::METHOD_WRITE);

		$affectedJobs = 0;
		$this->db->getDbHandle()->beginTransaction();
		if(empty($createNewJobContainer)) {

			foreach($this->db->selectAllStaticJobByJobContainer($container->id) as $job) {
				if(!empty($renewJobIds) && !in_array($job->id, $renewJobIds)) continue;
				if(!$job->isFailed()) continue;
				// use the current (updated) package procedure, return codes, post action, os/version/architecture
				$package = $this->db->selectPackage($job->package_id);
				$computer = $this->db->selectComputer($job->computer_id);
				$state = Models\Job::STATE_WAITING_FOR_AGENT;
				if(!self::isAttributeCompatible($computer, 'os', $package->compatible_os)
				|| !self::isAttributeCompatible($computer, 'os_version', $package->compatible_os_version)
				|| !self::isAttributeCompatible($computer, 'architecture', $package->compatible_architecture)) {
					$state = Models\Job::STATE_OS_INCOMPATIBLE;
				}
				if($this->db->renewStaticJob($job->id,
					empty($job->is_uninstall) ? $package->install_procedure : $package->uninstall_procedure,
					empty($job->is_uninstall) ? $package->install_procedure_success_return_codes : $package->uninstall_procedure_success_return_codes,
					$package->upgrade_behavior,
					$package->getFilePath() ? 1 : 0,
					empty($job->is_uninstall) ? $package->install_procedure_post_action : $package->uninstall_procedure_post_action,
					$state
				))
					$affectedJobs ++;
			}

		} else {

			$this->checkPermission(new Models\JobContainer(), PermissionManager::METHOD_CREATE);

			// check user input
			if(empty(trim($name))) {
				throw new InvalidRequestException(LANG('name_cannot_be_empty'));
			}
			if(empty($dateStart) || strtotime($dateStart) === false) {
				throw new InvalidRequestException(LANG('please_fill_required_fields'));
			}
			if(!empty($dateEnd) // check end date if not empty
			&& (strtotime($dateEnd) === false || strtotime($dateStart) >= strtotime($dateEnd))
			) {
				throw new InvalidRequestException(LANG('end_time_before_start_time'));
			}
			if($sequenceMode != Models\JobContainer::SEQUENCE_MODE_IGNORE_FAILED
			&& $sequenceMode != Models\JobContainer::SEQUENCE_MODE_ABORT_AFTER_FAILED) {
				throw new InvalidRequestException(LANG('invalid_input'));
			}
			if($priority < -100 || $priority > 100) {
				throw new InvalidRequestException(LANG('invalid_input'));
			}

			// wol handling
			$computer_ids = [];
			foreach($this->db->selectAllStaticJobByJobContainer($container->id) as $job) {
				if(!empty($renewJobIds) && !in_array($job->id, $renewJobIds)) continue;
				if($job->isFailed()) {
					$computer_ids[] = $job->computer_id;
				}
			}
			$wolSent = -1;
			if($useWol) {
				if(strtotime($dateStart) <= time()) {
					// instant WOL if start time is already in the past
					$wolSent = 1;
					$wolMacAdresses = [];
					foreach($computer_ids as $cid) {
						foreach($this->db->selectAllComputerNetworkByComputerId($cid) as $cn) {
							$wolMacAdresses[] = $cn->mac;
						}
					}
					$wolController = new WakeOnLan($this->db);
					$wolController->wol($wolMacAdresses, false);
				} else {
					$wolSent = 0;
				}
			}

			// create new jobs
			$jobs = [];
			if($jcid = $this->db->insertJobContainer(
				$name, $this->su->id??null, $this->du->id??null,
				$dateStart, empty($dateEnd) ? null : $dateEnd,
				$description, $wolSent, $shutdownWakedAfterCompletion,
				$sequenceMode, $priority,
				$container->agent_ip_ranges, $container->time_frames,
				0/*self-service*/
			)) {
				foreach($this->db->selectAllStaticJobByJobContainer($container->id) as $job) {
					if(!empty($renewJobIds) && !in_array($job->id, $renewJobIds)) continue;
					if(!$job->isFailed()) continue;

					// use the current (updated) package procedure, return codes, post action
					$package = $this->db->selectPackage($job->package_id);
					$computer = $this->db->selectComputer($job->computer_id);
					$state = Models\Job::STATE_WAITING_FOR_AGENT;
					if(!self::isAttributeCompatible($computer, 'os', $package->compatible_os)
					|| !self::isAttributeCompatible($computer, 'os_version', $package->compatible_os_version)
					|| !self::isAttributeCompatible($computer, 'architecture', $package->compatible_architecture)) {
						continue;
					}

					$newJob = new Models\StaticJob();
					$newJob->job_container_id = $jcid;
					$newJob->computer_id = $job->computer_id;
					$newJob->package_id = $job->package_id;
					$newJob->procedure = empty($job->is_uninstall) ? $package->compileInstallProcedure() : $package->compileUninstallProcedure();
					$newJob->success_return_codes = empty($job->is_uninstall) ? $package->install_procedure_success_return_codes : $package->uninstall_procedure_success_return_codes;
					$newJob->upgrade_behavior = $package->upgrade_behavior;
					$newJob->is_uninstall = $job->is_uninstall;
					$newJob->download = $package->getFilePath() ? 1 : 0;
					$newJob->post_action = empty($job->is_uninstall) ? $package->install_procedure_post_action : $package->uninstall_procedure_post_action;
					$newJob->post_action_timeout = $job->post_action_timeout;
					$newJob->sequence = $job->sequence;
					$newJob->state = $state;

					if($this->db->insertStaticJob($newJob->job_container_id,
						$newJob->computer_id, $newJob->package_id,
						$newJob->procedure, $newJob->success_return_codes,
						$newJob->upgrade_behavior, $newJob->is_uninstall, $newJob->download,
						$newJob->post_action, $newJob->post_action_timeout,
						$newJob->sequence,
						$newJob->state
					)) {
						$jobs[] = $newJob;
						$this->db->deleteStaticJob($job->id);
					}
					$affectedJobs ++;
				}

				// check if there are any computer & packages
				if(count($jobs) == 0) {
					$this->db->deleteJobContainer($jcid);
					throw new InvalidRequestException(LANG('no_jobs_created'));
				}

				// if instant WOL: check if computers are currently online (to know if we should shut them down after all jobs are done)
				if(strtotime($dateStart) <= time() && $useWol && $shutdownWakedAfterCompletion) {
					$this->db->setComputerOnlineStateForWolShutdown($jcid);
				}

				$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username??'SYSTEM', $jcid, 'oco.job_container.create', ['name'>=$name, 'jobs'=>$jobs]);
			}

		}

		if(!$affectedJobs) {
			throw new InvalidRequestException(LANG('no_failed_jobs'));
		}
		$this->db->getDbHandle()->commit();

	}
	public function editJobContainer($id, $name, $enabled, $start_time, $end_time, $notes, $sequence_mode, $priority, $agent_ip_ranges, $time_frames) {
		$jc = $this->db->selectJobContainer($id);
		if(empty($jc)) throw new NotFoundException();
		$this->checkPermission($jc, PermissionManager::METHOD_WRITE);

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!in_array($enabled, ['0', '1'])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(DateTime::createFromFormat('Y-m-d H:i:s', $start_time) === false) {
			throw new InvalidRequestException(LANG('date_parse_error'));
		}
		if(!empty($end_time) && DateTime::createFromFormat('Y-m-d H:i:s', $end_time) === false) {
			throw new InvalidRequestException(LANG('date_parse_error'));
		}
		if(empty($end_time)) {
			$end_time = null;
		} else {
			if(strtotime($jc->start_time) > strtotime($end_time)) {
				throw new InvalidRequestException(LANG('end_time_before_start_time'));
			}
		}
		if(!is_numeric($sequence_mode)
		|| !in_array($sequence_mode, [Models\JobContainer::SEQUENCE_MODE_IGNORE_FAILED, Models\JobContainer::SEQUENCE_MODE_ABORT_AFTER_FAILED])) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}
		if(!is_numeric($priority) || intval($priority) < -100 || intval($priority) > 100) {
			throw new InvalidRequestException(LANG('invalid_input'));
		}

		$this->db->updateJobContainer($jc->id,
			$name,
			$enabled,
			$start_time,
			$end_time,
			$notes,
			$jc->wol_sent,
			$jc->shutdown_waked_after_completion,
			$sequence_mode,
			$priority,
			$this->compileIpRanges($agent_ip_ranges),
			$this->compileTimeFrames($time_frames)
		);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $jc->id, 'oco.job_container.update', [
			'name'=>$name,
			'enabled'=>$enabled,
			'start_time'=>$start_time,
			'end_time'=>$end_time,
			'notes'=>$notes,
			'sequence_mode'=>$sequence_mode,
			'priority'=>$priority,
			'agent_ip_ranges'=>$this->compileIpRanges($agent_ip_ranges),
			'time_frames'=>$this->compileTimeFrames($time_frames),
		]);
	}
	public function moveStaticJobToJobContainer($jobId, $containerId) {
		$job = $this->db->selectStaticJob($jobId);
		if(empty($job) || !$job instanceof Models\StaticJob) throw new NotFoundException();
		$oldContainer = $this->db->selectJobContainer($job->job_container_id);
		if(empty($oldContainer)) throw new NotFoundException();
		$newContainer = $this->db->selectJobContainer($containerId);
		if(empty($newContainer)) throw new NotFoundException();
		$this->checkPermission($oldContainer, PermissionManager::METHOD_DELETE);
		$this->checkPermission($oldContainer, PermissionManager::METHOD_WRITE);
		$this->checkPermission($newContainer, PermissionManager::METHOD_WRITE);

		$this->db->moveStaticJobToJobContainer($job->id, $newContainer->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $newContainer->id, 'oco.job_container.move_jobs', [
			'old_container_id'=>$oldContainer->id,
			'new_container_id'=>$newContainer->id,
			'job_id'=>$job->id,
		]);
	}
	public function removeJobContainer($id) {
		$jc = $this->db->selectJobContainer($id);
		if(empty($jc)) throw new NotFoundException();
		$this->checkPermission($jc, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteJobContainer($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $jc->id, 'oco.job_container.delete', json_encode($jc));
		return $result;
	}
	public function removeStaticJob($id) {
		$job = $this->db->selectStaticJob($id);
		if(empty($job) || !$job instanceof Models\StaticJob) throw new NotFoundException();
		$jc = $this->db->selectJobContainer($job->job_container_id);
		if(empty($jc)) throw new NotFoundException();
		$this->checkPermission($jc, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteStaticJob($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $job->id, 'oco.job_container.job.delete', ['job_container_id'=>$jc->id]);
		return $result;
	}

	/*** Report Operations ***/
	public function getReports(Object $filterRessource=null) {
		if($filterRessource === null) {
			$reportsFiltered = [];
			foreach($this->db->selectAllReport() as $report) {
				if($this->checkPermission($report, PermissionManager::METHOD_READ, false))
					$reportsFiltered[] = $report;
			}
			return $reportsFiltered;
		} elseif($filterRessource instanceof Models\ReportGroup) {
			$group = $this->db->selectReportGroup($filterRessource->id);
			if(empty($group)) throw new NotFoundException();
			$this->checkPermission($group, PermissionManager::METHOD_READ);
			return $this->db->selectAllReportByReportGroupId($group->id);
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getReportGroups($parentId=null) {
		$reportGroupsFiltered = [];
		foreach($this->db->selectAllReportGroupByParentReportGroupId($parentId) as $reportGroup) {
			if($this->checkPermission($reportGroup, PermissionManager::METHOD_READ, false))
				$reportGroupsFiltered[] = $reportGroup;
		}
		return $reportGroupsFiltered;
	}
	public function getReport($id) {
		$report = $this->db->selectReport($id);
		if(empty($report)) throw new NotFoundException();
		$this->checkPermission($report, PermissionManager::METHOD_READ);
		return $report;
	}
	public function executeReport($id) {
		$report = $this->db->selectReport($id);
		if(empty($report)) throw new NotFoundException();
		$this->checkPermission($report, PermissionManager::METHOD_READ);
		return $this->db->executeReport($report->id);
	}
	public function getReportGroup($id) {
		$reportGroup = $this->db->selectReportGroup($id);
		if(empty($reportGroup)) throw new NotFoundException();
		$this->checkPermission($reportGroup, PermissionManager::METHOD_READ);
		return $reportGroup;
	}
	public function createReport($name, $notes, $query, $groupId=0) {
		$this->checkPermission(new Models\Report(), PermissionManager::METHOD_CREATE);
		if(!empty($groupId)) {
			$reportGroup = $this->db->selectReportGroup($groupId);
			if(empty($reportGroup)) throw new NotFoundException();
			$this->checkPermission($reportGroup, PermissionManager::METHOD_WRITE);
		}

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(empty(trim($query))) {
			throw new InvalidRequestException(LANG('please_fill_required_fields'));
		}
		$insertId = $this->db->insertReport($groupId, $name, $notes, $query);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.report.create', ['name'=>$name, 'notes'=>$notes, 'query'=>$query, 'report_group_id'=>$groupId]);
		return $insertId;
	}
	public function editReport($id, $name, $notes, $query, $groupId) {
		$report = $this->db->selectReport($id);
		if(empty($report)) throw new NotFoundException();
		$this->checkPermission($report, PermissionManager::METHOD_WRITE);

		if(empty(trim($name)) || empty(trim($query))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if($report->report_group_id != $groupId) {
			$reportGroup = $this->db->selectReportGroup($groupId);
			if(empty($reportGroup)) throw new NotFoundException();
			$this->checkPermission($reportGroup, PermissionManager::METHOD_WRITE);
		}
		$this->db->updateReport($report->id, $groupId, $name, $notes, $query);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $report->id, 'oco.report.update', ['name'=>$name, 'notes'=>$notes, 'query'=>$query]);
	}
	public function removeReport($id) {
		$report = $this->db->selectReport($id);
		if(empty($report)) throw new NotFoundException();
		$this->checkPermission($report, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteReport($report->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $report->id, 'oco.report.delete', json_encode($report));
		return $result;
	}
	public function createReportGroup($name, $parentGroupId=null) {
		if($parentGroupId == null) {
			$this->checkPermission(new Models\ReportGroup(), PermissionManager::METHOD_CREATE);
		} else {
			$reportGroup = $this->db->selectReportGroup($parentGroupId);
			if(empty($reportGroup)) throw new NotFoundException();
			$this->checkPermission($reportGroup, PermissionManager::METHOD_CREATE);
		}

		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$insertId = $this->db->insertReportGroup($name, $parentGroupId);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.report_group.create', ['name'=>$name, 'parent_report_group_id'=>$parentGroupId]);
		return $insertId;
	}
	public function renameReportGroup($id, $newName) {
		$reportGroup = $this->db->selectReportGroup($id);
		if(empty($reportGroup)) throw new NotFoundException();
		$this->checkPermission($reportGroup, PermissionManager::METHOD_WRITE);

		if(empty(trim($newName))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$this->db->updateReportGroup($reportGroup->id, $newName);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $reportGroup->id, 'oco.report_group.update', ['name'=>$newName]);
	}
	public function removeReportGroup($id, $force=false) {
		$reportGroup = $this->db->selectReportGroup($id);
		if(empty($reportGroup)) throw new NotFoundException();
		$this->checkPermission($reportGroup, PermissionManager::METHOD_DELETE);

		if(!$force) {
			$subgroups = $this->db->selectAllReportGroupByParentReportGroupId($id);
			if(count($subgroups) > 0) throw new InvalidRequestException(LANG('delete_failed_subgroups'));
		}
		$result = $this->db->deleteReportGroup($reportGroup->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $reportGroup->id, 'oco.report_group.delete', json_encode($reportGroup));
		return $result;
	}

	/*** Domain User Operations ***/
	public function getDomainUserGroups($parentId=null) {
		$domainUserGroupsFiltered = [];
		foreach($this->db->selectAllDomainUserGroupByParentDomainUserGroupId($parentId) as $domainUserGroup) {
			if($this->checkPermission($domainUserGroup, PermissionManager::METHOD_READ, false))
				$domainUserGroupsFiltered[] = $domainUserGroup;
		}
		return $domainUserGroupsFiltered;
	}
	public function getDomainUserGroup($id) {
		$group = $this->db->selectDomainUserGroup($id);
		if(empty($group)) throw new NotFoundException();
		$this->checkPermission($group, PermissionManager::METHOD_READ);
		return $group;
	}
	public function createDomainUserGroup($name, $parentId=null) {
		$this->checkPermission(new Models\DomainUserGroup(), PermissionManager::METHOD_CREATE);
		if(empty(trim($name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}

		$insertId = $this->db->insertDomainUserGroup($name, $parentId);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.domain_user_group.create', [
			'name'=>$name,
			'parent_domain_user_group_id'=>$parentId,
		]);
		return $insertId;
	}
	public function renameDomainUserGroup($id, $newName) {
		$group = $this->db->selectDomainUserGroup($id);
		if(empty($group)) throw new NotFoundException();
		$this->checkPermission($group, PermissionManager::METHOD_WRITE);

		if(empty(trim($newName))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		$this->db->updateDomainUserGroup($group->id, $newName);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $group->id, 'oco.domain_user_group.update', ['name'=>$newName]);
	}
	public function removeDomainUserGroup($id) {
		$group = $this->db->selectDomainUserGroup($id);
		if(empty($group)) throw new NotFoundException();
		$this->checkPermission($group, PermissionManager::METHOD_DELETE);

		$result = $this->db->deleteDomainUserGroup($group->id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $group->id, 'oco.domain_user_group.delete', json_encode($group));
		return $result;
	}
	public function addDomainUserToGroup($id, $groupId) {
		$domainUser = $this->db->selectDomainUser($id);
		if(empty($domainUser)) throw new NotFoundException();
		$group = $this->db->selectDomainUserGroup($groupId);
		if(empty($group)) throw new NotFoundException();
		//$this->checkPermission($domainUser, PermissionManager::METHOD_WRITE);
		$this->checkPermission($group, PermissionManager::METHOD_WRITE);

		if(count($this->db->selectAllDomainUserByIdAndDomainUserGroupId($domainUser->id, $group->id)) == 0) {
			$this->db->insertDomainUserGroupMember($domainUser->id, $group->id);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $group->id, 'oco.domain_user_group.add_member', ['domain_user_id'=>$domainUser->id]);
			$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $domainUser->id, 'oco.domain_user.add_to_group', ['domain_user_group_id'=>$group->id]);
		}
	}
	public function removeDomainUserFromGroup($id, $groupId) {
		$domainUser = $this->db->selectDomainUser($id);
		if(empty($domainUser)) throw new NotFoundException();
		$group = $this->db->selectDomainUserGroup($groupId);
		if(empty($group)) throw new NotFoundException();
		$this->checkPermission($group, PermissionManager::METHOD_WRITE);

		$this->db->deleteDomainUserGroupMember($domainUser->id, $group->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $group->id, 'oco.domain_user_group.remove_member', ['domain_user_id'=>$domainUser->id]);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $domainUser->id, 'oco.domain_user.remove_from_group', ['domain_user_group_id'=>$group->id]);
	}
	public function getDomainUserRoles() {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);
		return $this->db->selectAllDomainUserRole();
	}
	public function getDomainUserRole($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);
		$domainUserRole = $this->db->selectDomainUserRole($id);
		if(empty($domainUserRole)) throw new NotFoundException();
		return $domainUserRole;
	}
	public function createDomainUserRole($name, $permissions) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		if(empty(trim($name))
		|| empty(trim($permissions))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!json_decode($permissions)) {
			throw new InvalidRequestException(LANG('json_syntax_error'));
		}

		$insertId = $this->db->insertDomainUserRole($name, $permissions);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.domain_user_role.create', [
			'name'=>$name,
			'permissions'=>$permissions,
		]);
		return $insertId;
	}
	public function editDomainUserRole($id, $name, $permissions) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$r = $this->db->selectDomainUserRole($id);
		if($r === null) throw new NotFoundException();

		if(empty(trim($name))
		|| empty(trim($permissions))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!json_decode($permissions)) {
			throw new InvalidRequestException(LANG('json_syntax_error'));
		}

		$this->db->updateDomainUserRole($r->id, $name, $permissions);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $r->id, 'oco.domain_user_role.update', [
			'name'=>$name,
			'permissions'=>$permissions,
		]);
	}
	public function removeDomainUserRole($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$r = $this->db->selectDomainUserRole($id);
		if($r === null) throw new NotFoundException();
		if($r->domain_user_count > 0) {
			throw new InvalidRequestException(LANG('role_cannot_be_deleted_still_assigned'));
		}

		$result = $this->db->deleteDomainUserRole($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $r->id, 'oco.domain_user_role.delete', json_encode($r));
		return $result;
	}
	public function getDomainUsers(Object $filterRessource=null) {
		if($filterRessource === null) {
			$this->checkPermission(new Models\DomainUser(), PermissionManager::METHOD_READ);
			return $this->db->selectAllDomainUser();
		} elseif($filterRessource instanceof Models\DomainUserGroup) {
			$group = $this->db->selectDomainUserGroup($filterRessource->id);
			if(empty($group)) throw new NotFoundException();
			$this->checkPermission($group, PermissionManager::METHOD_READ);
			return $this->db->selectAllDomainUserByDomainUserGroup($group->id);
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getDomainUser($id) {
		$this->checkPermission(new Models\DomainUser(), PermissionManager::METHOD_READ);

		$domainUser = $this->db->selectDomainUser($id);
		if(empty($domainUser)) throw new NotFoundException();
		return $domainUser;
	}
	public function editDomainUser($id, $password, $domainUserRoleId) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$u = $this->db->selectDomainUser($id);
		if($u === null) throw new NotFoundException();
		if(!empty($u->ldap)) {
			if($u->domain_user_role_id !== $domainUserRoleId
			|| !empty($password)) {
				throw new InvalidRequestException(LANG('ldap_accounts_cannot_be_modified'));
			}
		}

		$newPassword = $u->password;
		if(!empty($password)) {
			if(empty(trim($password))) {
				throw new InvalidRequestException(LANG('password_cannot_be_empty'));
			}
			$newPassword = password_hash($password, PASSWORD_DEFAULT);
		}

		$this->db->updateDomainUser($u->id, empty($domainUserRoleId)?null:$domainUserRoleId, $newPassword, $u->ldap);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $u->id, 'oco.domain_user.update', [
			'domain_user_role_id'=>$domainUserRoleId
		]);
	}
	public function removeDomainUser($id) {
		$du = $this->db->selectDomainUser($id);
		$this->checkPermission(new Models\DomainUser(), PermissionManager::METHOD_DELETE);

		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.domain_user.delete', json_encode($du));
		return $this->db->deleteDomainUser($id);
	}

	/*** System User Operations ***/
	public function getSystemUserRoles() {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);
		return $this->db->selectAllSystemUserRole();
	}
	public function getSystemUserRole($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);
		$systemUserRole = $this->db->selectSystemUserRole($id);
		if(empty($systemUserRole)) throw new NotFoundException();
		return $systemUserRole;
	}
	public function createSystemUserRole($name, $permissions) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		if(empty(trim($name))
		|| empty(trim($permissions))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!json_decode($permissions)) {
			throw new InvalidRequestException(LANG('json_syntax_error'));
		}

		$insertId = $this->db->insertSystemUserRole($name, $permissions);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.system_user_role.create', [
			'name'=>$name,
			'permissions'=>$permissions,
		]);
		return $insertId;
	}
	public function editSystemUserRole($id, $name, $permissions) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$r = $this->db->selectSystemUserRole($id);
		if($r === null) throw new NotFoundException();

		if(empty(trim($name))
		|| empty(trim($permissions))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(!json_decode($permissions)) {
			throw new InvalidRequestException(LANG('json_syntax_error'));
		}

		$this->db->updateSystemUserRole($r->id, $name, $permissions);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $r->id, 'oco.system_user_role.update', [
			'name'=>$name,
			'permissions'=>$permissions,
		]);
	}
	public function removeSystemUserRole($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$r = $this->db->selectSystemUserRole($id);
		if($r === null) throw new NotFoundException();
		if($r->system_user_count > 0) {
			throw new InvalidRequestException(LANG('role_cannot_be_deleted_still_assigned'));
		}

		$result = $this->db->deleteSystemUserRole($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $r->id, 'oco.system_user_role.delete', json_encode($r));
		return $result;
	}

	public function getSystemUsers(Object $filterRessource=null) {
		if($filterRessource === null) {
			$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);
			return $this->db->selectAllSystemUser();
		} else {
			throw new InvalidArgumentException('Filter for this ressource type is not implemented');
		}
	}
	public function getSystemUser($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);
		$systemUser = $this->db->selectSystemUser($id);
		if(empty($systemUser)) throw new NotFoundException();
		return $systemUser;
	}
	public function createSystemUser($username, $display_name, $description, $password, $systemUserRoleId) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		if(empty(trim($username))
		|| empty(trim($display_name))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}
		if(empty(trim($password))) {
			throw new InvalidRequestException(LANG('password_cannot_be_empty'));
		}
		if($this->db->selectSystemUserByUsername($username) !== null) {
			throw new InvalidRequestException(LANG('username_already_exists'));
		}

		$insertId = $this->db->insertSystemUser(
			md5(rand()), $username, $display_name,
			password_hash($password, PASSWORD_DEFAULT),
			0/*ldap*/, ''/*email*/, ''/*mobile*/, ''/*phone*/, $description, 0/*locked*/, $systemUserRoleId
		);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.system_user.create', [
			'username'=>$username,
			'display_name'=>$display_name,
			'description'=>$description,
			'system_user_role_id'=>$systemUserRoleId
		]);
		return $insertId;
	}
	public function editOwnSystemUserPassword($oldPassword, $newPassword) {
		if($this->su->ldap) throw new Exception('Password of LDAP account cannot be modified');

		if(empty(trim($newPassword))) {
			throw new InvalidRequestException(LANG('password_cannot_be_empty'));
		}

		try {
			$authControl = new AuthenticationController($this->db);
			if(!$authControl->login($this->su->username, $oldPassword)) {
				throw new AuthenticationException();
			}
		} catch(AuthenticationException $e) {
			throw new InvalidRequestException(LANG('old_password_is_not_correct'));
		}

		$newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
		$this->db->updateSystemUser(
			$this->su->id, $this->su->uid, $this->su->username, $this->su->display_name, $newPasswordHash,
			$this->su->ldap, $this->su->email, $this->su->phone, $this->su->mobile, $this->su->description, $this->su->locked, $this->su->system_user_role_id
		);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $this->su->id, 'oco.system_user.update_password', []);
	}
	public function editSystemUser($id, $username, $display_name, $description, $password, $systemUserRoleId) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$u = $this->db->selectSystemUser($id);
		if($u === null) throw new NotFoundException();
		if(!empty($u->ldap)) {
			$checkDescription = $u->description;
			if($checkDescription === null) $checkDescription = '';
			if($u->username !== $username
			|| $u->display_name !== $display_name
			|| $checkDescription !== $description
			|| $u->system_user_role_id !== $systemUserRoleId
			|| !empty($password)) {
				throw new InvalidRequestException(LANG('ldap_accounts_cannot_be_modified'));
			}
		}

		if(empty(trim($username))) {
			throw new InvalidRequestException(LANG('username_cannot_be_empty'));
		}
		$checkUser = $this->db->selectSystemUserByUsername($username);
		if($checkUser !== null && $checkUser->id !== $u->id) {
			throw new InvalidRequestException(LANG('username_already_exists'));
		}
		if(empty(trim($display_name))) {
			throw new InvalidRequestException(LANG('username_cannot_be_empty'));
		}
		$newPassword = $u->password;
		if(!empty($password)) {
			if(empty(trim($password))) {
				throw new InvalidRequestException(LANG('password_cannot_be_empty'));
			}
			$newPassword = password_hash($password, PASSWORD_DEFAULT);
		}

		$this->db->updateSystemUser(
			$u->id, $u->uid, trim($username), $display_name, $newPassword,
			$u->ldap, $u->email, $u->phone, $u->mobile, $description, $u->locked, $systemUserRoleId
		);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $u->id, 'oco.system_user.update', [
			'username'=>$username,
			'display_name'=>$display_name,
			'description'=>$description,
			'system_user_role_id'=>$systemUserRoleId
		]);
	}
	public function editSystemUserLocked($id, $locked) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$u = $this->db->selectSystemUser($id);
		if($u === null) throw new NotFoundException();

		$this->db->updateSystemUser(
			$u->id, $u->uid, $u->username, $u->display_name, $u->password,
			$u->ldap, $u->email, $u->phone, $u->mobile, $u->description, $locked, $u->system_user_role_id
		);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $u->id, 'oco.system_user.lock', ['locked'=>$locked]);
	}
	public function removeSystemUser($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_SYSTEM_USER_MANAGEMENT);

		$u = $this->db->selectSystemUser($id);
		if($u === null) throw new NotFoundException();

		$result = $this->db->deleteSystemUser($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $u->id, 'oco.system_user.delete', json_encode($u));
		return $result;
	}

	public function createEventQueryRule($log, $query) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_EVENT_QUERY_RULES);

		if(empty(trim($log)) || empty(trim($query))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}

		$insertId = $this->db->insertEventQueryRule($log, $query);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.event_query_rule.create', [
			'log'=>$log,
			'query'=>$query,
		]);
		return $insertId;
	}
	public function editEventQueryRule($id, $log, $query) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_EVENT_QUERY_RULES);

		if(empty(trim($log)) || empty(trim($query))) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}

		$this->db->updateEventQueryRule($id, $log, $query);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.event_query_rule.update', [
			'log'=>$log,
			'query'=>$query,
		]);
	}
	public function removeEventQueryRule($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_EVENT_QUERY_RULES);

		$eqr = $this->db->selectEventQueryRule($id);
		if($eqr === null) throw new NotFoundException();

		$result = $this->db->deleteEventQueryRule($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $eqr->id, 'oco.event_query_rule.delete', json_encode($eqr));
		return $result;
	}

	public function createEditPasswordRotationRule($id, $computer_group_id, $username, $alphabet, $length, $valid_seconds, $history, $default_password) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_PASSWORD_ROTATION_RULES);

		if(empty(trim($username)) || empty(trim($alphabet)) || $length<=0 || $valid_seconds<=0 || $history<0) {
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));
		}

		$this->db->insertUpdatePasswordRotationRule($id, $computer_group_id, $username, $alphabet, $length, $valid_seconds, $history, $default_password);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.password_rotation_rule.update', [
			'id'=>$id,
			'computer_group_id'=>$computer_group_id,
			'username'=>$username,
			'alphabet'=>$alphabet,
			'length'=>$length,
			'valid_seconds'=>$valid_seconds,
			'history'=>$history,
			'default_password'=>$default_password,
		]);
	}
	public function removePasswordRotationRule($id) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_PASSWORD_ROTATION_RULES);

		$result = $this->db->deletePasswordRotationRule($id);
		if(!$result) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.password_rotation_rule.delete', ['id'=>$id]);
		return $result;
	}

	public function editSetting($key, $value) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_GENERAL_CONFIGURATION);

		$insertId = $this->db->insertOrUpdateSettingByKey($key, $value);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.setting.update', [
			$key=>$value,
		]);
		return $insertId;
	}
	public function removeSetting($key) {
		$this->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_GENERAL_CONFIGURATION);

		$insertId = $this->db->deleteSettingByKey($key);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.setting.delete', [
			$key,
		]);
		return $insertId;
	}

	/*** Policy Operations ***/
	public function getPolicyObjects() {
		$policyObjects = [];
		foreach($this->db->selectAllPolicyObject() as $po) {
			if($this->checkPermission($po, PermissionManager::METHOD_READ, false))
				$policyObjects[] = $po;
		}
		return $policyObjects;
	}
	public function getPolicyObject($id) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_READ);
		return $policyObject;
	}
	public function createPolicyObject($name) {
		$this->checkPermission(new Models\PolicyObject(), PermissionManager::METHOD_CREATE);

		if(empty(trim($name)))
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));

		$insertId = $this->db->insertPolicyObject($name, $this->su->id);
		if(!$insertId) throw new Exception(LANG('unknown_error'));
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $insertId, 'oco.policy_object.create', [
			'name'=>$name,
		]);
		return $insertId;
	}
	public function editPolicyObject($id, $name) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_WRITE);

		if(empty(trim($name)))
			throw new InvalidRequestException(LANG('name_cannot_be_empty'));

		$this->db->updatePolicyObject($id, $name, $this->su->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object.update', [
			'name'=>$name,
		]);
	}
	public function editPolicyObjectItems($id, $items) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_WRITE);

		// validate custom items (settings without template) before changing anything
		$customItems = [];
		foreach([
			'machine:custom' => Models\PolicyDefinition::CLASS_MACHINE,
			'user:custom' => Models\PolicyDefinition::CLASS_USER,
		] as $param => $class) {
			if(empty($items[$param])) continue;
			$decoded = json_decode($items[$param], true);
			if(!is_array($decoded))
				throw new InvalidRequestException(LANG('invalid_input'));
			foreach($decoded as $ci) {
				if(!is_array($ci)) throw new InvalidRequestException(LANG('invalid_input'));
				$type = strval($ci['type'] ?? '');
				$path = trim(strval($ci['path'] ?? ''));
				$key = trim(strval($ci['key'] ?? ''));
				$value = strval($ci['value'] ?? '');
				if(!array_key_exists($type, Models\PolicyObjectCustomItem::TYPE_MANIFESTATIONS))
					throw new InvalidRequestException(LANG('invalid_input').': '.$type);
				if($path === '' || ($key === '' && $type !== Models\PolicyObjectCustomItem::TYPE_REGISTRY))
					throw new InvalidRequestException(LANG('custom_policy_path_key_required'));
				if(strpos($path, ':') !== false || strpos($key, ':') !== false)
					throw new InvalidRequestException(LANG('custom_policy_no_colon'));
				$customItems[] = ['class'=>$class, 'type'=>$type, 'path'=>$path, 'key'=>$key, 'value'=>$value];
			}
		}

		$this->db->getDbHandle()->beginTransaction();
		$this->db->deletePolicyObjectItemByPolicyObject($policyObject->id);
		$this->db->deletePolicyObjectCustomItemByPolicyObject($policyObject->id);
		foreach($customItems as $ci) {
			$this->db->insertPolicyObjectCustomItem($policyObject->id, $ci['class'], $ci['type'], $ci['path'], $ci['key'], $ci['value']);
		}
		$logItems = [];
		foreach($items as $key => $value) {
			$splitter = explode(':', $key);
			if(count($splitter) != 2 || !is_numeric($splitter[1])
			|| !in_array($splitter[0], ['machine', 'user'])) continue;
			$class = $splitter[0]=='machine' ? Models\PolicyDefinition::CLASS_MACHINE : Models\PolicyDefinition::CLASS_USER;
			$this->db->insertPolicyObjectItem($policyObject->id, $splitter[1], $class, $value, '');
			$logItems[] = [
				'policy_definition_id' => $splitter[1],
				'class' => $class,
				'value' => $value,
			];
		}
		$this->db->updatePolicyObject($policyObject->id, $policyObject->name, $this->su->id);
		$this->db->getDbHandle()->commit();

		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object_item.update', [
			'items' => $logItems,
			'custom_items' => $customItems,
		]);
	}
	public function assignPolicyObjectToComputerGroup($id, $computerGroupId) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_WRITE);

		if(!empty($computerGroupId)) {
			$computerGroup = $this->db->selectComputerGroup($computerGroupId);
			if(empty($computerGroup)) throw new NotFoundException();
			$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);
		}

		$this->db->insertComputerGroupPolicyObject(empty($computerGroupId) ? null : $computerGroupId, $policyObject->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object_computer_group.create', [
			'policy_object_id' => $policyObject->id,
			'computer_group_id' => $computerGroupId,
		]);
	}
	public function assignPolicyObjectToDomainUserGroup($id, $domainUserGroupId) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_WRITE);

		if(!empty($domainUserGroupId)) {
			$domainUserGroup = $this->db->selectDomainUserGroup($domainUserGroupId);
			if(empty($domainUserGroup)) throw new NotFoundException();
			$this->checkPermission($domainUserGroup, PermissionManager::METHOD_WRITE);
		}

		$this->db->insertDomainUserGroupPolicyObject(empty($domainUserGroupId) ? null : $domainUserGroupId, $policyObject->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object_domain_user_group.create', [
			'policy_object_id' => $policyObject->id,
			'domain_user_group_id' => $domainUserGroupId,
		]);
	}
	public function removePolicyObjectFromComputerGroup($id, $computerGroupId) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_WRITE);

		if(!empty($computerGroupId)) {
			$computerGroup = $this->db->selectComputerGroup($computerGroupId);
			if(empty($computerGroup)) throw new NotFoundException();
			$this->checkPermission($computerGroup, PermissionManager::METHOD_WRITE);
		}

		$this->db->deleteComputerGroupPolicyObject(empty($computerGroupId) ? null : $computerGroupId, $policyObject->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object_computer_group.remove', [
			'policy_object_id' => $policyObject->id,
			'computer_group_id' => $computerGroupId,
		]);
	}
	public function removePolicyObjectFromDomainUserGroup($id, $domainUserGroupId) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_WRITE);

		if(!empty($domainUserGroupId)) {
			$domainUserGroup = $this->db->selectDomainUserGroup($domainUserGroupId);
			if(empty($domainUserGroup)) throw new NotFoundException();
			$this->checkPermission($domainUserGroup, PermissionManager::METHOD_WRITE);
		}

		$this->db->deleteDomainUserGroupPolicyObject(empty($domainUserGroupId) ? null : $domainUserGroupId, $policyObject->id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object_domain_user_group.delete', [
			'policy_object_id' => $policyObject->id,
			'domain_user_group_id' => $domainUserGroupId,
		]);
	}
	public function removePolicyObject($id) {
		$policyObject = $this->db->selectPolicyObject($id);
		if(empty($policyObject)) throw new NotFoundException();
		$this->checkPermission($policyObject, PermissionManager::METHOD_DELETE);

		$this->db->deletePolicyObject($id);
		$this->db->insertLogEntry(Models\Log::LEVEL_INFO, $this->su->username, $id, 'oco.policy_object.delete', json_encode($policyObject));
	}

}
