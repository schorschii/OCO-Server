<?php
$SUBVIEW = 1;
require_once('../../loader.inc.php');
require_once('../session.inc.php');

try {

	if(isset($_POST['create_mobile_device']) && isset($_POST['type'])) {
		$os = '';
		if($_POST['type'] == 'ios') {
			$os = 'iOS';
		} else throw new Exception('Unknown type');
		die(
			$cl->createMobileDevice($_POST['create_mobile_device'], $os, $_POST['serial']??'', $_POST['notes']??'')
		);
	}

	if(!empty($_POST['edit_mobile_device_id'])
	&& isset($_POST['device_name'])
	&& isset($_POST['notes'])) {
		$cl->editMobileDevice($_POST['edit_mobile_device_id'], $_POST['device_name'], $_POST['notes']);
		die();
	}

	if(!empty($_POST['edit_mobile_device_id'])
	&& isset($_POST['force_update'])) {
		$md = $cl->getMobileDevice($_POST['edit_mobile_device_id']);
		// force_update has no effect on Android
		$forceUpdate = intval($_POST['force_update']);
		if($md->getOsType() == Models\MobileDevice::OS_TYPE_ANDROID) $forceUpdate = 0;
		// update record
		$cl->editMobileDevice($md->id, $md->device_name, $md->notes, $forceUpdate);
		// instant apps & policy installation + metadata update jobs for iOS for this device
		try {
			$mdcc = new MobileDeviceCommandController($db, true);
			if(!$mdcc->syncAppsProfiles([$md->id])) {
				header('HTTP/1.1 520 Some Policies Failed');
			}
		} catch(Exception $e) {
			header('HTTP/1.1 500 Internal Server Error');
			die($e->getMessage());
		}
		die();
	}

	if(!empty($_POST['edit_mobile_device_id'])
	&& !empty($_POST['parameter'])) {
		$md = $cl->getMobileDevice($_POST['edit_mobile_device_id']);
		$parameters = json_decode($md->parameters, true) ?? [];
		if(isset($_POST['value']))
			$parameters = array_merge($parameters, [$_POST['parameter'] => $_POST['value']]);
		elseif(array_key_exists($_POST['parameter'], $parameters))
			unset($parameters[$_POST['parameter']]);
		$cl->editMobileDevice($md->id, $md->device_name, $md->notes, $md->force_update, json_encode($parameters));
		die();
	}

	if(!empty($_POST['remove_id']) && is_array($_POST['remove_id'])) {
		foreach($_POST['remove_id'] as $id) {
			$cl->removeMobileDevice($id, !empty($_POST['force']));
		}
		die();
	}

	if(!empty($_POST['remove_group_id']) && is_array($_POST['remove_group_id'])) {
		foreach($_POST['remove_group_id'] as $id) {
			$cl->removeMobileDeviceGroup($id, !empty($_POST['force']));
		}
		die();
	}

	if(!empty($_POST['remove_from_group_id'])
	&& !empty($_POST['remove_from_group_mobile_device_id']) && is_array($_POST['remove_from_group_mobile_device_id'])) {
		foreach($_POST['remove_from_group_mobile_device_id'] as $cid) {
			$cl->removeMobileDeviceFromGroup($cid, $_POST['remove_from_group_id']);
		}
		die();
	}

	if(isset($_POST['create_group'])) {
		die(
			$cl->createMobileDeviceGroup($_POST['create_group'], empty($_POST['parent_id']) ? null : intval($_POST['parent_id']))
		);
	}

	if(!empty($_POST['rename_group_id']) && isset($_POST['new_name'])) {
		$cl->renameMobileDeviceGroup($_POST['rename_group_id'], $_POST['new_name']);
		die();
	}

	if(isset($_POST['add_to_group_id']) && is_array($_POST['add_to_group_id']) && isset($_POST['add_to_group_mobile_device_id']) && is_array($_POST['add_to_group_mobile_device_id'])) {
		foreach($_POST['add_to_group_mobile_device_id'] as $cid) {
			foreach($_POST['add_to_group_id'] as $gid) {
				$cl->addMobileDeviceToGroup($cid, $gid);
			}
		}
		die();
	}

	if(!empty($_POST['send_command_to_mobile_device_id'])
	&& !empty($_POST['command'])) {
		$md = $cl->getMobileDevice($_POST['send_command_to_mobile_device_id']);
		if($md->getOsType() == Models\MobileDevice::OS_TYPE_IOS) {

			if(!in_array($_POST['command'], [
				'ScheduleOSUpdateScan', 'AvailableOSUpdates', 'ScheduleOSUpdate', 'OSUpdateStatus',
				'DeviceLock', 'EraseDevice', 'ClearPasscode',
				'EnableLostMode', 'PlayLostModeSound', 'DeviceLocation', 'DisableLostMode',
				'ShutDownDevice', 'RestartDevice'
			])) throw new InvalidRequestException('Unknown command');
			$parameter = [
				'RequestType' => $_POST['command'],
			];
			if($_POST['command'] == 'ScheduleOSUpdateScan') {
				$parameter['Force'] = true;
			} elseif($_POST['command'] == 'ScheduleOSUpdate') {
				$parameter['Updates'] = [
					[ 'InstallAction' => 'Default' ]
				];
			} elseif($_POST['command'] == 'DeviceLock') {
				#'Message' => '',
				#'PhoneNumber' => '',
				#'PIN' => '', // six-character PIN for Find My
			} elseif($_POST['command'] == 'EraseDevice') {
				#'PIN' => '', // six-character PIN for Find My
			} elseif($_POST['command'] == 'ClearPasscode') {
				$parameter['UnlockToken'] = base64_encode($md->unlock_token);
				$parameter['_data'] = ['UnlockToken'];
			} elseif($_POST['command'] == 'EnableLostMode') {
				if(empty($_POST['message']))
					throw new InvalidRequestException('A message is required for EnableLostMode command');
				$parameter['Message'] = $_POST['message'];
				#'Footnote' => '',
				#'PhoneNumber' => '',
			}
			$cl->createMobileDeviceCommand($md->id, $_POST['command'], json_encode($parameter), null);
			die();

		} elseif($md->getOsType() == Models\MobileDevice::OS_TYPE_ANDROID) {

			// manual permission check because CoreLogic->insertCommand is called after sending it to the Google API
			$cl->checkPermission($md, PermissionManager::METHOD_DEPLOY);

			if(!in_array($_POST['command'], [
				'LOCK', 'RESET_PASSWORD', 'REBOOT', 'RELINQUISH_OWNERSHIP',
				'CLEAR_APP_DATA', 'START_LOST_MODE', 'STOP_LOST_MODE',
				'ADD_ESIM', 'REMOVE_ESIM', 'WIPE'
			])) throw new InvalidRequestException('Unknown command');
			$parameter = [];
			if($_POST['command'] == 'RESET_PASSWORD') {
				if(empty($_POST['password']))
					throw new InvalidRequestException('A password is required for RESET_PASSWORD command');
				if(strlen($_POST['password']) < 6)
					throw new InvalidRequestException('The password must be at least 6 chars long');
				$parameter = [
					'newPassword' => $_POST['password'],
					'resetPasswordFlags' => ['LOCK_NOW']
				];
			} elseif($_POST['command'] == 'START_LOST_MODE') {
				if(empty($_POST['message']))
					throw new InvalidRequestException('A message is required for START_LOST_MODE command');
				$parameter = [
					'startLostModeParams' => [
						'lostMessage' => [ 'defaultMessage' => $_POST['message'] ]
					]
				];
			} elseif($_POST['command'] == 'STOP_LOST_MODE') {
				$parameter = [
					'stopLostModeParams' => new stdClass()
				];
			} elseif($_POST['command'] == 'ADD_ESIM') {
				if(empty($_POST['activation_code']))
					throw new InvalidRequestException('Activation code is required for ADD_ESIM command');
				$parameter = [
					'addEsimParams' => [
						'activationCode' => $_POST['activation_code'],
						'activationState' => 'ACTIVATED'
					]
				];
			} elseif($_POST['command'] == 'REMOVE_ESIM') {
				if(empty($_POST['icc_id']))
					throw new InvalidRequestException('ICC ID is required for REMOVE_ESIM command');
				$parameter = [
					'removeEsimParams' => [
						'iccId' => $_POST['icc_id']
					]
				];
			} elseif($_POST['command'] == 'WIPE') {
				$parameter = [
					'wipeParams' => [
						'wipeDataFlags' => [ 'WIPE_EXTERNAL_STORAGE', 'WIPE_ESIMS' ],
						'wipeReason' => [ 'defaultMessage' => 'MDM' ]
					]
				];
			}
			$ae = new Android\AndroidEnrollment($db);
			$commandId = $ae->issueCommand($md->udid, $_POST['command'], $parameter);
			$cl->createMobileDeviceCommand($md->id, $_POST['command'], json_encode($parameter), $commandId);
			die();

		}

	}

	if(!empty($_POST['remove_mobile_device_command_id']) && is_array($_POST['remove_mobile_device_command_id'])) {
		foreach($_POST['remove_mobile_device_command_id'] as $id) {
			// TODO
			$cl->removeMobileDeviceCommand($id);
		}
		die();
	}

	if(isset($_POST['edit_profile_id'])
	&& isset($_POST['name'])
	&& isset($_POST['type'])) {
		// no payload change by default
		$payload = null;
		if(!empty($_POST['update_payload'])) {
			if(!empty($_POST['payload_text'])) {
				$payload = $_POST['payload_text'];
			} elseif(!empty($_FILES['payload']) && is_array($_FILES['payload']['tmp_name'])) {
				// use files from user upload
				for($i=0; $i < count($_FILES['payload']['tmp_name']); $i++) {
					if(isset($_FILES['payload']['name'][$i]) && file_exists($_FILES['payload']['tmp_name'][$i])) {
						$payload = file_get_contents($_FILES['payload']['tmp_name'][$i]);
					}
				}
			}
		}
		if($_POST['edit_profile_id'] == '-1') {
			die(
				$cl->createProfile($_POST['type'], $_POST['name'], $_POST['declaration_type'], $payload, $_POST['notes']??'')
			);
		} else {
			$cl->editProfile($_POST['edit_profile_id'], $_POST['type'], $_POST['name'], $_POST['declaration_type'], $payload, $_POST['notes']??'');
			die();
		}
	}

	if(isset($_POST['add_to_group_id']) && is_array($_POST['add_to_group_id'])
	&& isset($_POST['add_to_group_profile_id']) && is_array($_POST['add_to_group_profile_id'])) {
		foreach($_POST['add_to_group_profile_id'] as $pid) {
			foreach($_POST['add_to_group_id'] as $gid) {
				$cl->assignProfileToMobileDeviceGroup($pid, $gid);
			}
		}
		die();
	}

	if(isset($_POST['remove_from_group_id']) && is_array($_POST['remove_from_group_id'])
	&& isset($_POST['remove_from_group_profile_id']) && is_array($_POST['remove_from_group_profile_id'])) {
		foreach($_POST['remove_from_group_profile_id'] as $pid) {
			foreach($_POST['remove_from_group_id'] as $gid) {
				$cl->removeProfileFromMobileDeviceGroup($pid, $gid);
			}
		}
		die();
	}

	if(isset($_POST['add_to_group_id']) && is_array($_POST['add_to_group_id'])
	&& isset($_POST['add_to_group_managed_app_id']) && is_array($_POST['add_to_group_managed_app_id'])) {
		foreach($_POST['add_to_group_managed_app_id'] as $pid) {
			foreach($_POST['add_to_group_id'] as $gid) {
				$cl->assignManagedAppToMobileDeviceGroup($pid, $gid,
					($_POST['removable']??1) ? 1 : 0,
					($_POST['disable_cloud_backup']??0) ? 1 : 0,
					($_POST['remove_on_mdm_remove']??1) ? 1 : 0,
					empty($_POST['install_type']) ? null : $_POST['install_type'],
					$_POST['config_id'] ?? null,
					$_POST['config'] ?? null,
					$_POST['delegated_scopes'] ?? [],
				);
			}
		}
		die();
	}

	if(!empty($_POST['edit_group_id']) && !empty($_POST['edit_group_managed_app_id'])) {
		$cl->editManagedAppAssignment($_POST['edit_group_managed_app_id'], $_POST['edit_group_id'],
			($_POST['removable']??1) ? 1 : 0,
			($_POST['disable_cloud_backup']??0) ? 1 : 0,
			($_POST['remove_on_mdm_remove']??1) ? 1 : 0,
			empty($_POST['install_type']) ? null : $_POST['install_type'],
			$_POST['config_id'] ?? null,
			$_POST['config'] ?? null,
			$_POST['delegated_scopes'] ?? [],
		);
		die();
	}

	if(isset($_POST['remove_from_group_id']) && is_array($_POST['remove_from_group_id'])
	&& isset($_POST['remove_from_group_managed_app_id']) && is_array($_POST['remove_from_group_managed_app_id'])) {
		foreach($_POST['remove_from_group_managed_app_id'] as $pid) {
			foreach($_POST['remove_from_group_id'] as $gid) {
				$cl->removeManagedAppFromMobileDeviceGroup($pid, $gid);
			}
		}
		die();
	}

	if(!empty($_POST['remove_profile_id']) && is_array($_POST['remove_profile_id'])) {
		foreach($_POST['remove_profile_id'] as $id) {
			$cl->removeProfile($id, !empty($_POST['force']));
		}
		die();
	}

	if(isset($_POST['playstore_onproductselect'])
	&& !empty($_POST['package_name'])
	&& !empty($_POST['product_id'])) {
		die(
			$cl->createOrEditManagedApp('android', $_POST['package_name'], $_POST['product_id'], $_POST['app_name']??'?', null, null)
		);
	}

	if(!empty($_POST['remove_managed_app_id']) && is_array($_POST['remove_managed_app_id'])) {
		foreach($_POST['remove_managed_app_id'] as $id) {
			$cl->removeManagedApp($id);
		}
		die();
	}

	if(!empty($_POST['playstore_onconfigupdated'])
	&& !empty($_POST['name'])
	&& !empty($_POST['managed_app_id'])) {
		$ma = $db->selectManagedApp($_POST['managed_app_id']);
		if(!$ma) throw new NotFoundException();
		$strippedId = ltrim($_POST['playstore_onconfigupdated'], '0');
		$newConfigurations = $ma->getConfigurations();
		$newConfigurations[$strippedId] = $_POST['name'];
		$cl->createOrEditManagedApp($ma->type, $ma->identifier, $ma->store_id, $ma->name, $ma->vpp_amount, json_encode($newConfigurations,JSON_FORCE_OBJECT));
		die();
	}
	if(!empty($_POST['playstore_onconfigdeleted'])
	&& !empty($_POST['managed_app_id'])) {
		$ma = $db->selectManagedApp($_POST['managed_app_id']);
		if(!$ma) throw new NotFoundException();
		$strippedId = ltrim($_POST['playstore_onconfigdeleted'], '0');
		$newConfigurations = $ma->getConfigurations();
		if(isset($newConfigurations[$strippedId]))
			unset($newConfigurations[$strippedId]);
		$cl->createOrEditManagedApp($ma->type, $ma->identifier, $ma->store_id, $ma->name, $ma->vpp_amount, json_encode($newConfigurations,JSON_FORCE_OBJECT));
		die();
	}

	if(!empty($_POST['sync_apps_profiles'])) {
		$cl->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_MOBILE_DEVICE_SYNC);
		try {
			$mdcc = new MobileDeviceCommandController($db, true);
			if(!$mdcc->syncAppsProfiles()) {
				header('HTTP/1.1 520 Some Policies Failed');
			}
		} catch(Exception $e) {
			header('HTTP/1.1 500 Internal Server Error');
			die($e->getMessage());
		}
		die();
	}

	if(!empty($_POST['sync_apple_devices'])) {
		$cl->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_MOBILE_DEVICE_SYNC);
		try {
			$ade = new Apple\AutomatedDeviceEnrollment($db);
			$ade->syncDevices();
		} catch(Exception $e) {
			header('HTTP/1.1 500 Internal Server Error');
			die($e->getMessage());
		}
		die();
	}
	if(!empty($_POST['sync_apple_assets'])) {
		$cl->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_MOBILE_DEVICE_SYNC);
		try {
			$ade = new Apple\VolumePurchaseProgram($db);
			$ade->syncAssets();
		} catch(Exception $e) {
			header('HTTP/1.1 500 Internal Server Error');
			die($e->getMessage());
		}
		die();
	}

	if(!empty($_POST['sync_android_devices'])) {
		$cl->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_MOBILE_DEVICE_SYNC);
		try {
			$ade = new Android\AndroidEnrollment($db);
			$ade->syncDevices();
			$ade->syncCommands();
		} catch(Exception $e) {
			header('HTTP/1.1 500 Internal Server Error');
			die($e->getMessage());
		}
		die();
	}

	if(!empty($_POST['get_playstore_token'])) {
		$cl->checkPermission(null, PermissionManager::SPECIAL_PERMISSION_MOBILE_DEVICE_SYNC);
		try {
			$ae = new Android\AndroidEnrollment($db);
			die($ae->generateWebToken());
		} catch(Exception $e) {
			header('HTTP/1.1 500 Internal Server Error');
			die($e->getMessage());
		}
		die();
	}

} catch(PermissionException $e) {
	header('HTTP/1.1 403 Forbidden');
	die(LANG('permission_denied'));
} catch(Exception $e) {
	header('HTTP/1.1 400 Invalid Request');
	die(htmlspecialchars($e->getMessage()));
}

header('HTTP/1.1 400 Invalid Request');
die(LANG('unknown_method'));
