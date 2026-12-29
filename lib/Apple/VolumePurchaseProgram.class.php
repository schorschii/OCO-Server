<?php

namespace Apple;

class VolumePurchaseProgram {

	const APPLE_VPP_API = 'https://vpp.itunes.apple.com';

	private $db;
	private $appStore;

	function __construct($db) {
		$this->db = $db;
	}

	function getToken() {
		$token = $this->db->settings->get('apple-vpp-token');
		if(!$token) throw new \RuntimeException('No VPP token found');
		$token = json_decode($token, true);
		if(!$token) throw new \RuntimeException('Unable to parse token JSON');
		return $token;
	}

	function storeToken(string $b64Token) {
		$tokenJson = base64_decode($b64Token);
		$tokenValue = json_decode($tokenJson, true);
		if(!$tokenValue) throw new \RuntimeException('Unable to parse token JSON');
		$this->db->insertOrUpdateSettingByKey('apple-vpp-token', $tokenJson);
	}

	private function getHeader() {
		return [
			'Authorization: Bearer '.base64_encode(json_encode($this->getToken())),
			'Content-Type: application/json',
			'Accept: application/json',
			'User-Agent: Open Computer Orchestration (OCO)',
		];
	}
	private function curlRequest(string $method, string $url, string $payload=null, int $expectedStatusCode=null) {
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $url);
		//curl_setopt($ch, CURLOPT_POST, true);
		//curl_setopt($ch, CURLOPT_VERBOSE, true);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $this->getHeader());
		if($payload) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		$response = curl_exec($ch);
		$statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if($expectedStatusCode && $statusCode !== $expectedStatusCode)
			if($statusCode === 429)
				throw new \TooManyRequestsException('Too many recent requests (VPP API status code '.$statusCode.': '.$response.') - ignoring and trying later');
			else
				throw new \Exception('Unexpected VPP API status code '.$statusCode.': '.$response);
		curl_close($ch);
		return $response;
	}

	// requests all pages and returns the last response with the items of all pages merged into $itemsKey
	private function getAllPages(string $path, string $itemsKey) {
		$items = [];
		$pageIndex = 0;
		while(true) {
			$response = $this->curlRequest('GET', self::APPLE_VPP_API.$path.'?'.http_build_query(['pageIndex' => $pageIndex]), null, 200);
			$values = json_decode($response, true);
			if(!$values) throw new \Exception('Invalid JSON response from server');
			array_push($items, ...($values[$itemsKey] ?? []));

			// nextPageIndex is only set if there is a next page
			if(!isset($values['nextPageIndex']) || $values['nextPageIndex'] <= $pageIndex) break;
			$pageIndex = $values['nextPageIndex'];
		}
		$values[$itemsKey] = $items;
		return $values;
	}

	function syncAssets() {
		// init AppStore on demand if needed - OCO MDM should be useable without
		// VPP token and AppStore keys configured
		$this->appStore = new AppStore($this->db, $this->getToken(), $this->db->settings->get('apple-storefront', AppStore::DEFAULT_STOREFRONT));

		$assets = $this->getAssets()['assets'];
		$syncedCount = 0; $lastError = null;
		foreach($assets as $asset) {
			if(empty($asset['adamId'])
			|| empty($asset['productType']) || $asset['productType'] != 'App') continue;
			if(empty($asset['totalCount'])) {
				error_log('Apple VPP sync: ignoring '.$asset['adamId'].' because its total license count is 0');
				continue;
			}
			try {
				$metadata = $this->appStore->getAppMetadata($asset['adamId']);
				if(empty($metadata) || empty($metadata['data'])) {
					error_log('Apple VPP sync: got no metadata for '.$asset['adamId'].', check if app is available in your configured storefront!');
					continue;
				}
				$app = $metadata['data'][0];
			} catch(\Exception $e) {
				// a single unavailable app must not prevent the remaining apps from being synced
				error_log('Apple VPP sync: unable to get metadata for '.$asset['adamId'].': '.$e->getMessage());
				$lastError = $e;
				continue;
			}
			$this->db->insertOrUpdateManagedApp('ios', $app['attributes']['platformAttributes']['ios']['bundleId'], $asset['adamId'], $app['attributes']['name'], $asset['totalCount']);
			$syncedCount ++;
		}
		// nothing worked at all, probably a general problem (e.g. missing/invalid AppStore key) - show it to the user
		if($lastError && !$syncedCount) throw $lastError;
	}

	// https://developer.apple.com/documentation/devicemanagement/client_config
	function clientConfig(string $mdmId, string $mdmName, string $metadata, string $notifyToken, string $notifyUrl) {
		return $this->curlRequest('POST', self::APPLE_VPP_API.'/mdm/v2/client/config', json_encode([
			'mdmInfo' => [
				'id' => $mdmId,
				'name' => $mdmName,
				'metatdata' => $metadata,
			],
			'notificationAuthToken' => $notifyToken,
			'notificationUrl' => $notifyUrl,
			'notificationTypes' => ['ASSET_COUNT','ASSET_MANAGEMENT','USER_MANAGEMENT','USER_ASSOCIATED']
		]));
	}

	// https://developer.apple.com/documentation/devicemanagement/get_assets-o3g
	function getAssets() {
		return $this->getAllPages('/mdm/v2/assets', 'assets');
	}

	// https://developer.apple.com/documentation/devicemanagement/get_assignments-o3j
	function getAssignments() {
		return $this->getAllPages('/mdm/v2/assignments', 'assignments');
	}

	// https://developer.apple.com/documentation/devicemanagement/associate_assets
	function associateAssets(array $assets, array $clientUserIds, array $serialNumbers) {
		return $this->curlRequest('POST', self::APPLE_VPP_API.'/mdm/v2/assets/associate', json_encode([
			'assets' => $assets,
			'clientUserIds' => $clientUserIds,
			'serialNumbers' => $serialNumbers,
		]), 200);
	}

	// https://developer.apple.com/documentation/devicemanagement/disassociate_assets
	function disassociateAssets(array $assets, array $clientUserIds, array $serialNumbers) {
		return $this->curlRequest('POST', self::APPLE_VPP_API.'/mdm/v2/assets/disassociate', json_encode([
			'assets' => $assets,
			'clientUserIds' => $clientUserIds,
			'serialNumbers' => $serialNumbers,
		]), 200);
	}

	// https://developer.apple.com/documentation/devicemanagement/revoke_assets
	function revokeAssets(array $clientUserIds, array $serialNumbers) {
		return $this->curlRequest('POST', self::APPLE_VPP_API.'/mdm/v2/assets/revoke', json_encode([
			'clientUserIds' => $clientUserIds,
			'serialNumbers' => $serialNumbers,
		]), 200);
	}

	// https://developer.apple.com/documentation/devicemanagement/get_users-o3n
	function getUsers() {
		return $this->curlRequest('GET', self::APPLE_VPP_API.'/mdm/v2/users', null, 200);
	}

	function reassignLicenses() {
		$mds = $this->db->selectAllMobileDevice();

		// revoke all licenses
		$allSerials = [];
		foreach($mds as $md) {
			if(!empty($md)) $allSerials[] = $md->serial;
		}
		if($allSerials) {
			echo 'Revoking licenses from '.count($allSerials).' devices...'."\n";
			$this->revokeAssets([], $allSerials);
		}
		sleep(10);

		// assign new
		$mdcc = new \MobileDeviceCommandController($this->db);
		foreach($mds as $md) {
			foreach($mdcc->getManagedAppsByMobileDeviceId($md->id) as $app) {
				echo 'Assigning license for '.$app->store_id.' to '.$md->serial."\n";
				if($app->vpp_amount) {
					$this->associateAssets(
						[ [ 'adamId' => $app->store_id ] ],
						[], [ $md->serial ]
					);
				}
			}
		}
	}

}
