<?php

namespace Models;

/**
 * A policy setting which is deployed without policy definition (template).
 */
class PolicyObjectCustomItem {

	const TYPE_JSON     = 'JSON';
	const TYPE_DEFAULTS = 'DEFAULTS';
	const TYPE_REGISTRY = 'REGISTRY';

	// which manifestation (= target OS) supports which type
	const TYPE_MANIFESTATIONS = [
		self::TYPE_JSON     => ['manifestation_linux', 'manifestation_macos'],
		self::TYPE_DEFAULTS => ['manifestation_macos'],
		self::TYPE_REGISTRY => ['manifestation_windows'],
	];

	public $id;
	public $policy_object_id;
	public $class;
	public $type;
	public $path;
	public $key;
	public $value;

	// joined from policy_object when queried by group
	public $name;

	// set by RecursivePolicyCompiler
	public $incompatible = false;

	function isCompatibleWith(string $manifestationType) {
		return in_array($manifestationType, self::TYPE_MANIFESTATIONS[$this->type] ?? []);
	}

	function getManifestation() {
		return $this->type.':'.$this->path.(strlen($this->key) ? ':'.$this->key : '');
	}

	/**
	 * Values are interpreted as JSON if possible (e.g. 1, true, ["a","b"], {"a":"b"}),
	 * so that the agent writes the correct data type. A quoted value (e.g. "1") forces a string.
	 * Everything else (not valid JSON) is used as string as entered.
	 */
	function getTypedValue() {
		$decoded = json_decode($this->value, true);
		if($decoded === null)
			return strval($this->value);
		return $decoded;
	}

}
