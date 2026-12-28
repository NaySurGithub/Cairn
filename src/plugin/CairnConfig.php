<?php

declare(strict_types=1);

namespace cairn\plugin;

use function array_diff_key;
use function array_key_exists;
use function array_key_first;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function trim;

final readonly class CairnConfig{
	private function __construct(
		public bool $profiling,
		public bool $restoreFallDamage,
		public int $alertCooldownNs,
		public string $kickMessage,
		public bool $inputRateEnabled,
		public int $maxInputsPerSecond,
		public CheckConfig $inputRate,
		public bool $aimAssistEnabled,
		public CheckConfig $aimAssist,
		public bool $killAuraEnabled,
		public bool $hitboxEnabled,
		public CheckConfig $killAura,
		public CheckConfig $hitbox,
		public bool $autoClickerEnabled,
		public CheckConfig $autoClicker,
		public bool $reachEnabled,
		public CheckConfig $reach,
		public bool $nukerEnabled,
		public CheckConfig $nuker,
		public bool $speedEnabled,
		public CheckConfig $speed,
		public bool $flyEnabled,
		public CheckConfig $fly,
		public bool $airJumpEnabled,
		public CheckConfig $airJump,
		public bool $jesusEnabled,
		public CheckConfig $jesus,
		public bool $phaseEnabled,
		public CheckConfig $phase,
		public bool $noSlowEnabled,
		public CheckConfig $noSlow,
		public bool $noFallAEnabled,
		public CheckConfig $noFallA,
		public bool $noFallBEnabled,
		public CheckConfig $noFallB,
		public bool $velocityAEnabled,
		public CheckConfig $velocityA,
		public bool $velocityBEnabled,
		public CheckConfig $velocityB
	){}

	/** @param mixed[] $data */
	public static function fromArray(array $data) : self{
		$unknown = array_diff_key($data, ["profiling" => true, "restore-fall-damage" => true, "alert-cooldown" => true, "kick-message" => true, "checks" => true]);
		if($unknown !== []){
			throw new \InvalidArgumentException("Unknown option " . array_key_first($unknown));
		}
		if(!is_bool($data["profiling"] ?? null)){
			throw new \InvalidArgumentException("profiling must be a boolean");
		}
		$restoreFallDamage = array_key_exists("restore-fall-damage", $data) ? $data["restore-fall-damage"] : false;
		if(!is_bool($restoreFallDamage)){
			throw new \InvalidArgumentException("restore-fall-damage must be a boolean");
		}
		$message = $data["kick-message"] ?? null;
		if(!is_string($message) || trim($message) === ""){
			throw new \InvalidArgumentException("kick-message must be a non-empty string");
		}
		$checks = $data["checks"] ?? null;
		if(!is_array($checks) || array_diff_key($checks, [
			"input-rate" => true, "aim-assist" => true, "kill-aura-a" => true, "hitbox-a" => true, "auto-clicker-a" => true, "reach-a" => true, "nuker-a" => true,
			"speed-a" => true, "fly-a" => true, "air-jump-a" => true, "jesus-a" => true,
			"phase-a" => true, "no-slow-a" => true,
			"no-fall-a" => true, "no-fall-b" => true,
			"velocity-a" => true, "velocity-b" => true
		]) !== []){
			throw new \InvalidArgumentException("Invalid checks section");
		}
		//older configs default to observation unless the check explicitly opts into cancellation
		$defaults = [
			"enabled" => true, "decay-interval" => 60, "alert" => 1, "cancel" => 0, "setback" => 0, "kick" => 0
		];
		$input = self::section($checks, "input-rate", []);
		$aim = self::section($checks, "aim-assist", $defaults);
		$killAura = self::section($checks, "kill-aura-a", $defaults);
		$hitbox = self::section($checks, "hitbox-a", $defaults);
		$autoClicker = self::section($checks, "auto-clicker-a", $defaults);
		$reach = self::section($checks, "reach-a", $defaults);
		$nuker = self::section($checks, "nuker-a", ["cancel" => 1] + $defaults);
		$speed = self::section($checks, "speed-a", $defaults);
		$fly = self::section($checks, "fly-a", $defaults);
		$airJump = self::section($checks, "air-jump-a", $defaults);
		$jesus = self::section($checks, "jesus-a", $defaults);
		$phase = self::section($checks, "phase-a", $defaults);
		$noSlow = self::section($checks, "no-slow-a", $defaults);
		$noFallA = self::section($checks, "no-fall-a", $defaults);
		$noFallB = self::section($checks, "no-fall-b", $defaults);
		$velocityA = self::section($checks, "velocity-a", $defaults);
		$velocityB = self::section($checks, "velocity-b", $defaults);

		return new self(
			$data["profiling"],
			$restoreFallDamage,
			self::integer($data, "alert-cooldown", 0) * 1_000_000_000,
			$message,
			$input["enabled"],
			self::integer($input, "max-inputs-per-second", 1),
			self::check($input, "input-rate", ["max-inputs-per-second" => true]),
			$aim["enabled"],
			self::check($aim, "aim-assist"),
			$killAura["enabled"],
			$hitbox["enabled"],
			self::check($killAura, "kill-aura-a"),
			self::check($hitbox, "hitbox-a"),
			$autoClicker["enabled"],
			self::check($autoClicker, "auto-clicker-a"),
			$reach["enabled"],
			self::check($reach, "reach-a"),
			$nuker["enabled"],
			self::check($nuker, "nuker-a"),
			$speed["enabled"],
			self::check($speed, "speed-a"),
			$fly["enabled"],
			self::check($fly, "fly-a"),
			$airJump["enabled"],
			self::check($airJump, "air-jump-a"),
			$jesus["enabled"],
			self::check($jesus, "jesus-a"),
			$phase["enabled"],
			self::check($phase, "phase-a"),
			$noSlow["enabled"],
			self::check($noSlow, "no-slow-a"),
			$noFallA["enabled"],
			self::check($noFallA, "no-fall-a"),
			$noFallB["enabled"],
			self::check($noFallB, "no-fall-b"),
			$velocityA["enabled"],
			self::check($velocityA, "velocity-a"),
			$velocityB["enabled"],
			self::check($velocityB, "velocity-b")
		);
	}

	/**
	 * @param mixed[] $checks
	 * @param mixed[] $defaults
	 * @return array{enabled: bool, ...}
	 */
	private static function section(array $checks, string $name, array $defaults) : array{
		$section = array_key_exists($name, $checks) ? $checks[$name] : $defaults;
		if(!is_array($section) || !is_bool($section["enabled"] ?? null)){
			throw new \InvalidArgumentException("$name requires a boolean enabled option");
		}
		return $section;
	}

	/**
	 * @param mixed[] $data
	 * @param array<string, true> $extra
	 */
	private static function check(array $data, string $name, array $extra = []) : CheckConfig{
		$unknown = array_diff_key($data, $extra + [
			"enabled" => true, "decay-interval" => true, "alert" => true,
			"cancel" => true, "setback" => true, "kick" => true
		]);
		if($unknown !== []){
			throw new \InvalidArgumentException("Unknown $name option " . array_key_first($unknown));
		}
		return new CheckConfig(
			self::integer($data, "decay-interval", 1) * 1_000_000_000,
			self::integer($data, "alert", 0),
			self::integer($data, "cancel", 0),
			self::integer($data, "setback", 0),
			self::integer($data, "kick", 0)
		);
	}

	/** @param mixed[] $data */
	private static function integer(array $data, string $key, int $min) : int{
		$value = $data[$key] ?? null;
		if(!is_int($value) || $value < $min || $value > 86400){
			throw new \InvalidArgumentException("$key must be an integer between $min and 86400");
		}
		return $value;
	}
}
