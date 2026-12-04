<?php
require_once(__DIR__.'/../loader.inc.php');

$ade = new Apple\AutomatedDeviceEnrollment($db);

$db->insertLogEntry(Models\Log::LEVEL_DEBUG, null, null, Models\Log::ACTION_AGENT_API_RAW, file_get_contents('php://input'));

$path = $_SERVER['PATH_INFO'] ?? '';
if($path === '/profile') {

	if(empty($_SERVER['CONTENT_TYPE']) || $_SERVER['CONTENT_TYPE'] !== 'application/pkcs7-signature') {
		throw new RuntimeException('Invalid content-type');
	}

	// iPhone sends a request in form of a pkcs7 signed plist file
	/*<?xml version="1.0" encoding="UTF-8"?>
	<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
	<plist version="1.0">
	<dict>
		<key>LANGUAGE</key>
		<string>de-DE</string>
		<key>PRODUCT</key>
		<string>iPhone10,1</string>
		<key>SERIAL</key>
		<string>000000000000</string>
		<key>UDID</key>
		<string>0000000000000000000000000000000000000000</string>
		<key>VERSION</key>
		<string>20H343</string>
	</dict>
	</plist>*/
	$body = file_get_contents('php://input');
	$verifiedBody = checkiPhoneCaSignature($body);
	$requestPlist = new CFPropertyList\CFPropertyList();
	$requestPlist->parse($verifiedBody);
	$request = $requestPlist->toArray();

	// store the UDID
	if(empty($request['UDID']) || empty($request['SERIAL'])) {
		throw new InvalidRequestException('At least one required parameter is missing');
	}
	$md = $db->selectMobileDeviceBySerialNumber($request['SERIAL']);
	if(!$md) throw new NotFoundException();
	$db->updateMobileDevice(
		$md->id, $request['UDID'], $md->state, $md->device_name, $md->serial, $md->vendor_description,
		$md->model, $md->os, $md->device_family, $md->color,
		$md->profile_uuid, $md->push_token, $md->push_magic, $md->push_sent,
		$md->unlock_token, $md->info, $md->policy, $md->parameters, $md->notes, $md->force_update, true/*last_update*/
	);

	// deliver the enrollment profile to the device
	echo $ade->generateEnrollmentProfile($request['SERIAL']);


} elseif($path === '/checkin') {

	if(empty($_SERVER['CONTENT_TYPE']) || !startsWith($_SERVER['CONTENT_TYPE'], 'application/x-apple-aspen-mdm-checkin')) {
		throw new RuntimeException('Invalid content-type '.($_SERVER['CONTENT_TYPE']??''));
	}

	$body = file_get_contents('php://input');
	$certInfo = checkSignature($body, $_SERVER['HTTP_MDM_SIGNATURE']??null);
	$requestPlist = new CFPropertyList\CFPropertyList();
	$requestPlist->parse($body);
	$request = $requestPlist->toArray();

	switch($request['MessageType'] ?? null) {
		case 'Authenticate':
			/*<?xml version="1.0" encoding="UTF-8"?>
			<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
			<plist version="1.0">
			<dict>
				<key>BuildVersion</key>
				<string>20H343</string>
				<key>MessageType</key>
				<string>Authenticate</string>
				<key>OSVersion</key>
				<string>16.7.8</string>
				<key>ProductName</key>
				<string>iPhone10,1</string>
				<key>SerialNumber</key>
				<string>000000000000</string>
				<key>Topic</key>
				<string>com.apple.mgmt.External.00000000-0000-0000-0000-000000000000</string>
				<key>UDID</key>
				<string>0000000000000000000000000000000000000000</string>
			</dict>
			</plist>*/
			if(empty($request['UDID']) || empty($request['SerialNumber'])) {
				throw new InvalidRequestException('At least one required parameter is missing');
			}
			$prefix = 'iOS';
			if(strpos($request['ProductName']??'', 'MacBook') !== false)
				$prefix = 'macOS';
			$os = $request['OSVersion'] ? $prefix.' '.$request['OSVersion'] : null;
			$md = $db->selectMobileDeviceBySerialNumber($request['SerialNumber']);
			assertMatchesDevice($certInfo, $md);
			// device already registered - store the UDID
			$db->updateMobileDevice(
				$md->id, $request['UDID'], $md->state, $md->device_name, $md->serial, $md->vendor_description,
				$md->model, $os??$md->os, $md->device_family, $md->color,
				$md->profile_uuid, $md->push_token, $md->push_magic, $md->push_sent,
				$md->unlock_token, $md->info, $md->policy, $md->parameters, $md->notes, $md->force_update, true/*last_update*/
			);
			break;

		case 'TokenUpdate':
			/*<?xml version="1.0" encoding="UTF-8"?>
			<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
			<plist version="1.0">
			<dict>
				<key>AwaitingConfiguration</key>
				<false/>
				<key>MessageType</key>
				<string>TokenUpdate</string>
				<key>PushMagic</key>
				<string>00000000-0000-0000-0000-000000000000</string>
				<key>Token</key>
				<data>
				00000000000000000000000000000000000000000000
				</data>
				<key>Topic</key>
				<string>com.apple.mgmt.External.00000000-0000-0000-0000-000000000000</string>
				<key>UDID</key>
				<string>0000000000000000000000000000000000000000</string>
				<key>UnlockToken</key>
				<data>
				0000000000000000000000000000000000...
				</data>
			</dict>
			</plist>*/
			if(empty($request['UDID']) || empty($request['Token'] || empty($request['PushMagic']))) {
				throw new InvalidRequestException('At least one required parameter is missing');
			}
			$md = $db->selectMobileDeviceByUdid($request['UDID']);
			assertMatchesDevice($certInfo, $md);
			if(isset($request['UserID'])) { // user token update
				$db->insertMobileDeviceUser($md->id, $request['UserShortName'], $request['UserLongName'], $request['UserID'], $request['Token'], $request['PushMagic']);
			} else { // device token update
				$db->updateMobileDevice(
					$md->id, $md->udid, $md->state, $md->device_name, $md->serial, $md->vendor_description,
					$md->model, $md->os, $md->device_family, $md->color,
					$md->profile_uuid, $request['Token'], $request['PushMagic'], $md->push_sent,
					$request['UnlockToken']??null, $md->info, $md->policy, $md->parameters, $md->notes, $md->force_update, true/*last_update*/
				);
			}
			break;

		case 'CheckOut':
			/*<?xml version="1.0" encoding="UTF-8"?>
			<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
			<plist version="1.0">
			<dict>
				<key>MessageType</key>
				<string>CheckOut</string>
				<key>Topic</key>
				<string>com.apple.mgmt.External.00000000-0000-0000-0000-000000000000</string>
				<key>UDID</key>
				<string>0000000000000000000000000000000000000000</string>
				</dict>
			</plist>*/
			if(empty($request['UDID'])) {
				throw new InvalidRequestException('At least one required parameter is missing');
			}
			$md = $db->selectMobileDeviceByUdid($request['UDID']);
			assertMatchesDevice($certInfo, $md);
			$db->updateMobileDevice(
				$md->id, null/*udid*/, $md->state, $md->device_name, $md->serial, $md->vendor_description,
				$md->model, $md->os, $md->device_family, $md->color,
				$md->profile_uuid, null/*push_token*/, null/*push_magic*/, null/*push_sent*/,
				null/*unlock_token*/, $md->info, $md->policy, $md->parameters, $md->notes, $md->force_update, true/*last_update*/
			);
			break;

		case 'DeclarativeManagement':
			$md = $db->selectMobileDeviceByUdid($request['UDID']);
			assertMatchesDevice($certInfo, $md);

			$apple = new Apple\AppleCommandController($db);
			$endpoint = $request['Endpoint'] ?? null;
			if($endpoint === 'tokens') {
				header('Content-Type: application/json');
				echo json_encode([
					'SyncTokens' => $apple->iosSyncTokens($md)
				]);

			} elseif($endpoint === 'status') {
				// TODO do something with status report
				//error_log(json_encode(json_decode($request['Data'])));
				http_response_code(204);

			} elseif($endpoint === 'declaration-items') {
				$syncTokens = $apple->iosSyncTokens($md);
				$assets = []; $configurations = []; $management = []; $overallHash = '';
				foreach($apple->iosDeclarations($md) as $p) {
					$overallHash .= $p->getToken();
					$declarationItem = [
						'Identifier' => strval($p->id),
						'ServerToken' => $p->getToken(),
					];
					if(startsWith($p->declaration_type, 'com.apple.asset.'))
						$assets[] = $declarationItem;
					if(startsWith($p->declaration_type, 'com.apple.configuration.'))
						$configurations[] = $declarationItem;
					if(startsWith($p->declaration_type, 'com.apple.management.'))
						$management[] = $declarationItem;
				}
				header('Content-Type: application/json');
				echo json_encode([
					'DeclarationsToken' => $syncTokens['DeclarationsToken'],
					'Declarations' => [
						'Activations' => [
							[
								'Identifier' => 'com.oco.activation',
								'ServerToken' => md5($overallHash),
							]
						],
						'Assets' => $assets,
						'Configurations' => $configurations,
						'Management' => $management,
					]
				]);

			} elseif(startsWith($endpoint, 'declaration/activation')) {
				$identifiers = []; $overallHash = '';
				foreach($apple->iosDeclarations($md) as $p) {
					if(startsWith($p->declaration_type, 'com.apple.asset.'))
						continue;
					$overallHash .= $p->getToken();
					$identifiers[] = strval($p->id);
				}
				header('Content-Type: application/json');
				echo json_encode([
					'Type' => 'com.apple.activation.simple',
					'Identifier' => 'com.oco.activation',
					'ServerToken' => md5($overallHash),
					'Payload' => [
						'StandardConfigurations' => $identifiers
					]
				]);

			} elseif(startsWith($endpoint, 'declaration/configuration/')
			|| startsWith($endpoint, 'declaration/management/')
			|| startsWith($endpoint, 'declaration/asset/')) {
				$requestedDeclaration = explode('/', $endpoint)[2];
				$p = null;
				// check if requested declaration is actually assigned to the device
				foreach($apple->iosDeclarations($md) as $d) {
					if($requestedDeclaration === strval($d->id))
						$p = $d;
				}
				if(!$p) throw new NotFoundException();
				header('Content-Type: application/json');
				echo json_encode([
					'Type' => $p->declaration_type,
					'Identifier' => strval($p->id),
					'ServerToken' => $p->getToken(),
					'Payload' => json_decode($p->payload)
				]);

			} else {
				throw new RuntimeException('Unknown declarative management endpoint');
			}
			break;

		default:
			throw new RuntimeException('Unknown /checkin message type');
	}


} elseif($path === '/parameters') {

	$body = file_get_contents('php://input');
	$certInfo = checkSignature($body, $_SERVER['HTTP_MDM_SIGNATURE']??null);
	$deviceCertCn = subjectCn($certInfo);

	// identities enrolled via ADE sync use the device serial number as CN
	$md = $db->selectMobileDeviceBySerialNumber($deviceCertCn);
	// manual (.mobileconfig) enrolled identities get the OCO mobile-device ID as CN
	if(!$md && is_numeric($deviceCertCn)) {
		$md = $db->selectMobileDevice((int)$deviceCertCn);
	}
	assertMatchesDevice($certInfo, $md);

	$format = json_decode($_GET['format']??'', true);
	if(!$format) throw new RuntimeException('GET format missing or corrupt');

	if(!MobileDeviceCommandControllerBase::replacePlaceholders($format, json_decode($md->parameters, true)??[])) {
		throw new RuntimeException('A required parameter is missing');
	}

	header('Content-Type: application/json');
	echo json_encode($format);


} elseif($path === '/mdm') {

	if(empty($_SERVER['CONTENT_TYPE']) || !startsWith($_SERVER['CONTENT_TYPE'], 'application/x-apple-aspen-mdm')) {
		throw new RuntimeException('Invalid content-type '.($_SERVER['CONTENT_TYPE']??''));
	}

	/*<?xml version="1.0" encoding="UTF-8"?>
	<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
	<plist version="1.0">
		<dict>
			<key>Status</key>
			<string>Idle</string>
			<key>UDID</key>
			<string>0000000000000000000000000000000000000000</string>
		</dict>
	</plist>*/
	$body = file_get_contents('php://input');
	$certInfo = checkSignature($body, $_SERVER['HTTP_MDM_SIGNATURE']??null);
	$td = new \CFPropertyList\CFTypeDetector();
	$requestPlist = new CFPropertyList\CFPropertyList();
	$requestPlist->parse($body);
	$request = $requestPlist->toArray();
	if(empty($request['UDID'])) {
		throw new InvalidRequestException('UDID is missing');
	}
	$md = $db->selectMobileDeviceByUdid($request['UDID']);
	assertMatchesDevice($certInfo, $md);

	// store info about previous command result
	if(isset($request['Status']) && isset($request['CommandUUID'])) {
		$state = null;
		if($request['Status'] == 'Acknowledged')
			$state = Models\MobileDeviceCommand::STATE_SUCCESS;
		else
			$state = Models\MobileDeviceCommand::STATE_FAILED;

		$mdc = $db->selectMobileDeviceCommand($request['CommandUUID']);
		if($mdc) {
			if($mdc->mobile_device_id !== $md->id) {
				throw new AuthenticationException('Command does not belong to the authenticated device');
			}
			// do not throw an exception in case the command UUID cannot be found (e.g. deleted from database)
			// iOS will retry it infinitely, and so we are unable to manage the device in this case
			$db->updateMobileDeviceCommand($request['CommandUUID'], $mdc->mobile_device_id, $mdc->name, $mdc->parameter, $state, $body, date('Y-m-d H:i:s'));
			$rt = json_decode($mdc->parameter, true)['RequestType'] ?? '';

			// reset push_sent timestamp
			$db->updateMobileDevice(
				$md->id, $md->udid, $md->state, $md->device_name, $md->serial,
				$md->vendor_description, $md->model, $md->os, $md->device_family, $md->color,
				$md->profile_uuid, $md->push_token, $md->push_magic, null/*push_sent*/,
				$md->unlock_token, $md->info, $md->policy, $md->parameters, $md->notes, $md->force_update
			);

			// store device info
			if($state === Models\MobileDeviceCommand::STATE_SUCCESS) {
				if($rt === 'InstallApplication' || $rt === 'Settings') {
					$apple = new Apple\AppleCommandController($db);
					$apple->storeDeliveredAppConfig($md, json_decode($mdc->parameter, true), $request);
				}
				if($rt === 'DeviceInformation') {
					$prefix = 'iOS';
					if(strpos($request['QueryResponses']['ProductName']??'', 'MacBook') !== false)
						$prefix = 'macOS';
					$os = $request['QueryResponses']['OSVersion'] ? $prefix.' '.$request['QueryResponses']['OSVersion'] : null;
					$product = $request['QueryResponses']['ProductName'] ? $request['QueryResponses']['ProductName'] : null;
					$db->updateMobileDevice(
						$md->id, $md->udid, $md->state,
						$request['QueryResponses']['DeviceName']??$md->device_name??'?',
						$request['QueryResponses']['SerialNumber']??$md->serial,
						$md->vendor_description, $product??$md->model, $os??$md->os, $md->device_family, $md->color,
						$md->profile_uuid, $md->push_token, $md->push_magic, null/*push_sent*/,
						$md->unlock_token, json_encode($request['QueryResponses'],JSON_PARTIAL_OUTPUT_ON_ERROR), $md->policy, $md->parameters, $md->notes, $md->force_update, true/*last_update*/
					);
				} elseif($rt === 'InstalledApplicationList') {
					$apps = [];
					foreach($request['InstalledApplicationList']??[] as $app) {
						if(empty($app['Identifier']) || empty($app['Name']) || empty($app['Version']) || empty($app['ShortVersion'])) continue;
						$apps[] = [
							'identifier' => $app['Identifier'],
							'name' => $app['Name'],
							'display_version' => $app['ShortVersion'],
							'version' => $app['Version'],
						];
					}
					$db->updateMobileDeviceApps($md->id, $apps);
				} elseif($rt === 'ProfileList') {
					$profiles = [];
					foreach($request['ProfileList']??[] as $profile) {
						if(empty($profile['PayloadUUID']) || empty($profile['PayloadIdentifier'])) continue;
						$plist = new \CFPropertyList\CFPropertyList();
						$plist->add( $td->toCFType( $profile ) );
						$profiles[] = [
							'uuid' => $profile['PayloadUUID'],
							'identifier' => $profile['PayloadIdentifier'],
							'display_name' => $profile['PayloadDisplayName'] ?? '',
							'version' => $profile['PayloadVersion'] ?? '0',
							'content' => $plist->toXML(true),
						];
					}
					$db->updateMobileDeviceProfiles($md->id, $profiles);
				}
			}
		}
	}

	// send next queued command
	// https://developer.apple.com/documentation/devicemanagement/commands_and_queries
	foreach($db->selectAllMobileDeviceCommandByMobileDevice($md->id) as $mdc) {
		if($mdc->state == Models\MobileDeviceCommand::STATE_QUEUED
		|| $mdc->state == Models\MobileDeviceCommand::STATE_SENT) {
			// encode data parameter
			$parameter = json_decode($mdc->parameter, true);
			if(isset($parameter['_data']) && is_array($parameter['_data'])) {
				foreach($parameter['_data'] as $datap) {
					if(isset($parameter[$datap])) {
						$parameter[$datap] = new \CFPropertyList\CFData(base64_decode($parameter[$datap]));
					}
				}
				unset($parameter['_data']);
			}

			// compile command plist
			$plist = new \CFPropertyList\CFPropertyList();
			$plist->add( $td->toCFType( [
				'Command' => $parameter,
				'CommandUUID' => new \CFPropertyList\CFString($mdc->id),
			] ) );
			echo $plist->toXML(true);
			$db->updateMobileDeviceCommand(
				$mdc->id, $mdc->mobile_device_id, $mdc->name, $mdc->parameter,
				Models\MobileDeviceCommand::STATE_SENT, '', date('Y-m-d H:i:s')
			);

			break; // only 1 command per request!
		}
	}


} elseif(!empty($_GET['enterpriseToken'])) {

	// Google redirects the admin's browser here after Android Enterprise signup.
	// This endpoint is unauthenticated and the SameSite=Strict session cookie is
	// not sent on this cross-site redirect chain: never act on the token here.
	// Instead, start a new same-site navigation (not an HTTP redirect, which would
	// still belong to the cross-site chain) to the authenticated settings view,
	// which verifies session, permission and signup state before binding.
	$target = 'index.php?'.http_build_query([
		'view' => 'settings-mdm',
		'enterpriseToken' => (string)$_GET['enterpriseToken'],
		'state' => (string)($_GET['state'] ?? ''),
	]);
	header('Content-Type: text/html; charset=utf-8');
	header('Referrer-Policy: no-referrer');
	header('Cache-Control: no-store');
	echo "<!DOCTYPE html><html><head><meta charset='utf-8'></head><body>"
		."<script>location.replace(".json_encode($target).");</script>"
		."<a href='".htmlspecialchars($target, ENT_QUOTES)."'>Continue</a>"
		."</body></html>";
	die();


} else {

	header('HTTP/1.1 400 INVALID REQUEST');
	die();

}


function subjectCn(array $certInfo): string {
	$cn = $certInfo['subject']['CN'] ?? null;
	if(!is_string($cn) || $cn === '') {
		throw new AuthenticationException('Signing certificate has no subject CN (device serial number or ID)');
	}
	return $cn;
}
function assertMatchesDevice(array $certInfo, $md): void {
	if(!$md) throw new NotFoundException();
	$cn = subjectCn($certInfo);
	if($cn !== $md->serial && $cn !== (string)$md->id) {
		throw new AuthenticationException('Signing certificate does not match the requested device');
	}
}
function checkSignature(string $body, ?string $signature) {
	global $ade;
	if(empty($signature)) throw new Exception('Signature missing');

	$processId   = uniqid();
	$tmpFileBody = '/tmp/mdm-payload-'.$processId;
	$tmpFileCa   = '/tmp/mdm-ca-'.$processId;
	file_put_contents($tmpFileBody, $body);
	file_put_contents($tmpFileCa, $ade->getMdmDeviceCaCert());

	// it seems not possible to verify detached signatures using PHP's openssl_cms_verify(),
	// that's why we use the command line utility
	$process = proc_open(
		'/usr/bin/openssl cms -verify -binary -inform DER -in -'
		.' -out /dev/null'
		.' -signer /dev/stdout'
		.' -content '.escapeshellarg($tmpFileBody)
		.' -CAfile '.escapeshellarg($tmpFileCa),
		array(
			0 => array('pipe', 'r'), // STDIN
			1 => array('pipe', 'w'), // STDOUT
			2 => array('pipe', 'w'), // STDERR
		),
		$pipes, null, [/*env*/]
	);
	if(!is_resource($process)) throw new Exception('Unable to start openssl verification process');

	$signatureDecoded = base64_decode($signature);
	fwrite($pipes[0], $signatureDecoded); fclose($pipes[0]);
	$stdOut = stream_get_contents($pipes[1]); fclose($pipes[1]);
	$stdErr = stream_get_contents($pipes[2]); fclose($pipes[2]);

	$returnCode = proc_close($process);
	if($returnCode != 0) throw new Exception('Signature verification failed: '.$returnCode."\n".$stdErr);

	unlink($tmpFileBody);
	unlink($tmpFileCa);

	// important: "cms -verify" with "-signer" parameter outputs the verified signers, not arbitrary embedded certificates
	if(substr_count($stdOut, '-----BEGIN CERTIFICATE-----') !== 1) {
		throw new AuthenticationException('Exactly one signing certificate is required');
	}

	$certInfo = openssl_x509_parse($stdOut);
	if(!$certInfo) throw new Exception('Cert parsing failed.');

	return $certInfo;
}

function checkiPhoneCaSignature(string $body) {
	if(empty($body)) throw new Exception('Body missing');

	// iPhone CA cert is expired, so we need no use the command line option "-no_check_time" to ignore the cert date
	$process = proc_open(
		'/usr/bin/openssl cms -verify -inform DER -in - -no_check_time -purpose sslclient -partial_chain -CAfile '.escapeshellarg(Apple\AutomatedDeviceEnrollment::APPLE_ROOT_CA_FILE),
		array(
			0 => array('pipe', 'r'), // STDIN
			1 => array('pipe', 'w'), // STDOUT
			2 => array('pipe', 'w'), // STDERR
		),
		$pipes, null, [/*env*/]
	);
	if(!is_resource($process)) throw new Exception('Unable to start openssl verification process');

	fwrite($pipes[0], $body); fclose($pipes[0]);
	$stdOut = stream_get_contents($pipes[1]); fclose($pipes[1]);
	$stdErr = stream_get_contents($pipes[2]); fclose($pipes[2]);

	$returnCode = proc_close($process);
	if($returnCode != 0) throw new Exception('Signature verification failed: '.$returnCode."\n".$stdErr);

	if(empty($stdOut)) throw new Exception('Verified body is empty');
	return $stdOut;
}
