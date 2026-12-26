<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\NoFallCheck;
use cairn\movement\fall\FallDamage;
use cairn\movement\fall\FallMovement;
use cairn\movement\fall\FallTerrain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use const INF;
use const NAN;

final class NoFallCheckTest extends TestCase{
	private const DROP = [12.0, 11.82, 11.56, 11.22, 10.80, 10.30, 9.72, 9.06, 8.32, 7.50, 6.60, 6.0, 6.0, 6.0];
	private const CLAIMS = [3 => true, 4 => true, 5 => true];

	private static function sample(int $tick, ?bool $collision = false) : FallMovement{
		$terrain = match(true){
			$tick >= 11 => FallTerrain::SUPPORTED,
			$tick === 10 => FallTerrain::NEAR_CONTACT,
			default => FallTerrain::CLEAR
		};
		return new FallMovement($tick, self::DROP[$tick], $tick * 50_000_000, $terrain, $collision);
	}

	/** @return iterable<string, array{array<int, ?bool>, bool}> */
	public static function traces() : iterable{
		yield "vanilla landing" => [[11 => true, 12 => true], false];
		yield "unobserved collision and damage" => [array_fill(0, 14, null), false];
		yield "one assertion in open air" => [[8 => true, 11 => true], false];
		yield "two assertions in open air" => [[7 => true, 8 => true, 11 => true], false];
		yield "one near ground is neutral" => [[8 => true, 9 => true, 10 => true], false];
		yield "repeated assertions in open air" => [self::CLAIMS, true];
		yield "intermittent assertions in open air" => [[3 => true, 6 => true, 8 => true], true];
	}

	/** @param array<int, ?bool> $collisions */
	#[DataProvider("traces")]
	public function testOnlyIndependentPositiveEvidenceReports(array $collisions, bool $violation) : void{
		$check = new NoFallCheck();
		foreach(self::DROP as $tick => $_){
			$collision = array_key_exists($tick, $collisions) ? $collisions[$tick] : false;
			self::assertSame($tick === 12 && $violation, $check->recordMovement(self::sample($tick, $collision)), "tick $tick");
		}
		if($collisions === self::CLAIMS){
			self::assertSame("6.000 blocks descended, 3 unsupported vertical collisions across 1.260 blocks, fall damage unobserved", $check->getMeasurement());
		}
	}

	/** @return iterable<string, array{float, float, bool}> */
	public static function limits() : iterable{
		yield "exactly four blocks" => [4.0, 0.25, true];
		yield "under four blocks" => [3.99, 0.25, false];
		yield "claims span too little distance" => [4.0, 0.125, false];
		yield "small velocity jitter" => [4.0, 0.01, false];
	}

	#[DataProvider("limits")]
	public function testEvidenceAndDistanceLimits(float $drop, float $step, bool $violation) : void{
		$check = new NoFallCheck();
		for($tick = 0; $tick <= 3; ++$tick){
			self::assertFalse($check->recordMovement(new FallMovement($tick, 0.0 - $tick * $step, $tick, FallTerrain::CLEAR, true)));
		}
		self::assertFalse($check->recordMovement(new FallMovement(4, -$drop, 4, FallTerrain::SUPPORTED, true)));
		self::assertSame($violation, $check->recordMovement(new FallMovement(5, -$drop, 5, FallTerrain::SUPPORTED, true)));
	}

	/** @return iterable<string, array{FallMovement}> */
	public static function interruptions() : iterable{
		yield "uncertain terrain" => [new FallMovement(7, 9.06, 350_000_000, FallTerrain::UNKNOWN, true)];
		yield "movement exemption" => [new FallMovement(7, 9.06, 350_000_000, FallTerrain::CLEAR, true, false)];
		yield "upward impulse" => [new FallMovement(7, 10.2, 350_000_000, FallTerrain::CLEAR, true)];
		yield "intermediate support" => [new FallMovement(7, 9.06, 350_000_000, FallTerrain::SUPPORTED, true)];
		yield "impossible step" => [new FallMovement(7, 15.0, 350_000_000, FallTerrain::CLEAR, true)];
		yield "duplicate client tick" => [new FallMovement(6, 9.06, 350_000_000, FallTerrain::CLEAR, true)];
		yield "reordered client tick" => [new FallMovement(3, 9.06, 350_000_000, FallTerrain::CLEAR, true)];
		yield "reordered receive time" => [new FallMovement(7, 9.06, 250_000_000, FallTerrain::CLEAR, true)];
		yield "invalid coordinates" => [new FallMovement(7, NAN, 350_000_000, FallTerrain::CLEAR, true)];
		yield "infinite coordinates" => [new FallMovement(7, INF, 350_000_000, FallTerrain::CLEAR, true)];
	}

	#[DataProvider("interruptions")]
	public function testInterruptedDescentDiscardsEvidence(FallMovement $interruption) : void{
		$check = new NoFallCheck();
		for($tick = 0; $tick <= 6; ++$tick){
			self::assertFalse($check->recordMovement(self::sample($tick, self::CLAIMS[$tick] ?? false)));
		}
		self::assertFalse($check->recordMovement($interruption));
		for($tick = 8; $tick <= 12; ++$tick){
			self::assertFalse($check->recordMovement(self::sample($tick, true)));
		}
		self::assertSame("", $check->getMeasurement());
	}

	public function testTickGapDiscardsEvidence() : void{
		$check = new NoFallCheck();
		foreach(self::DROP as $tick => $_){
			if($tick !== 7){
				self::assertFalse($check->recordMovement(self::sample($tick, self::CLAIMS[$tick] ?? false)));
			}
		}
	}

	public function testNearContactIsNeutralAndCannotConfirmLanding() : void{
		$check = new NoFallCheck();
		for($tick = 0; $tick <= 11; ++$tick){
			self::assertFalse($check->recordMovement(self::sample($tick, self::CLAIMS[$tick] ?? false)));
		}
		self::assertFalse($check->recordMovement(new FallMovement(12, 6.0, 600_000_000, FallTerrain::NEAR_CONTACT, true)));
		self::assertFalse($check->recordMovement(self::sample(13, true)));
		self::assertSame("", $check->getMeasurement());
	}

	public function testPassingALedgeDoesNotCarryClaimsIntoTheNextDescent() : void{
		$check = new NoFallCheck();
		foreach(self::DROP as $tick => $feetY){
			$frame = $tick === 6 ? new FallMovement($tick, $feetY, 300_000_000, FallTerrain::NEAR_CONTACT, true) :
				self::sample($tick, self::CLAIMS[$tick] ?? false);
			self::assertFalse($check->recordMovement($frame));
		}
	}

	public function testCeilingClaimsOnAscentDoNotCountAgainstTheSubsequentFall() : void{
		$check = new NoFallCheck();
		$arc = [11.0, 11.4, 11.7, 11.9, 12.0, 11.8, 11.4, 10.8, 10.0, 9.0, 7.8, 6.4, 6.0, 6.0];
		foreach($arc as $tick => $feetY){
			self::assertFalse($check->recordMovement(new FallMovement($tick, $feetY, $tick,
				$tick >= 12 ? FallTerrain::SUPPORTED : FallTerrain::CLEAR, $tick <= 5 || $tick >= 12)));
		}
	}

	/** @return iterable<string, array{FallDamage, bool, string}> */
	public static function damage() : iterable{
		yield "fall damage is observed" => [new FallDamage(11, 3.25), true, "3.25 reported fall damage"];
		yield "cancelled by a plugin" => [new FallDamage(11, 4.0, true), false, ""];
		yield "fully mitigated" => [new FallDamage(11, 0.0), false, ""];
		yield "before the relevant landing" => [new FallDamage(10, 4.0, true), true, "fall damage unobserved"];
		yield "after the relevant landing" => [new FallDamage(12, 4.0, true), true, "fall damage unobserved"];
		yield "invalid damage observation" => [new FallDamage(11, NAN), true, "fall damage unobserved"];
	}

	#[DataProvider("damage")]
	public function testDamageCorrelatesOnlyWithTheImpactTick(FallDamage $damage, bool $violation, string $measurement) : void{
		foreach([true, false] as $beforeMovement){
			$check = new NoFallCheck();
			for($tick = 0; $tick <= 11; ++$tick){
				if($beforeMovement && $tick === 11){
					$check->recordDamage($damage);
				}
				self::assertFalse($check->recordMovement(self::sample($tick, self::CLAIMS[$tick] ?? false)));
			}
			if(!$beforeMovement){
				$check->recordDamage($damage);
			}
			self::assertSame($violation, $check->recordMovement(self::sample(12)));
			if($measurement !== ""){
				self::assertStringEndsWith($measurement, $check->getMeasurement());
			}else{
				self::assertSame($measurement, $check->getMeasurement());
			}
		}
	}

	public function testResetDiscardsPendingLandingAndDamage() : void{
		$check = new NoFallCheck();
		for($tick = 0; $tick <= 11; ++$tick){
			self::assertFalse($check->recordMovement(self::sample($tick, self::CLAIMS[$tick] ?? false)));
		}
		$check->recordDamage(new FallDamage(11, 4.0, true));
		$check->reset();
		self::assertFalse($check->recordMovement(self::sample(12)));
		$check->reset();
		foreach(self::DROP as $tick => $_){
			self::assertSame($tick === 12, $check->recordMovement(self::sample($tick, self::CLAIMS[$tick] ?? false)));
		}
		$check->reset();
		self::assertSame("", $check->getMeasurement());
	}
}
