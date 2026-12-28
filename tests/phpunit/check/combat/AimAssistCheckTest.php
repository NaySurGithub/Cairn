<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\AimAssistCheck;
use cairn\core\combat\RotationGcd;
use cairn\platform\altay\AltayPlayer;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\InputMode;
use function atan2;
use function cos;
use function fmod;
use function pack;
use function rad2deg;
use function sin;
use function unpack;

final class AimAssistCheckTest extends TestCase{
	/** @return iterable<string, array{int}> */
	public static function modes() : iterable{
		yield "mouse" => [InputMode::MOUSE_KEYBOARD];
		yield "gamepad" => [InputMode::GAME_PAD];
		yield "touch" => [InputMode::TOUCHSCREEN];
	}

	public function testCalibrationNeedsFourDistinctCountsEvenWithRoundingNoise() : void{
		$gcd = new RotationGcd();
		foreach([1, 3, 4] as $distinct){
			for($i = 0; $i < 24; ++$i){
				$gcd->record(0.15 * (13 + $i % $distinct) + ($i % 5) * 0.00001, 0.0);
			}
			$step = $gcd->getStep();
			if($distinct < 4){
				self::assertNull($step);
			}else{
				self::assertEqualsWithDelta(0.15, $step ?? 0.0, 0.00001);
			}
		}
	}

	public function testHalfDegreeAndHalfStepAreDifferent() : void{
		$gcd = new RotationGcd();
		for($i = 0; $i < 24; ++$i){
			self::assertFalse($gcd->record(0.1 * (2 + $i % 5), 0.0));
		}
		self::assertEqualsWithDelta(0.1, $gcd->getStep() ?? 0.0, 0.00001);
		self::assertFalse($gcd->record(0.5, 0.0));
		self::assertTrue($gcd->record(0.55, 0.0));
	}

	public function testRegularSingleAxisTurnsUseTheCurrentStepAfterReset() : void{
		$gcd = new RotationGcd();
		foreach([0.2, 0.05] as $step){
			$gcd->reset();
			for($i = 0; $i < 48; ++$i){
				self::assertFalse($gcd->record($step * (1 + $i % 5), 0.0));
			}
			self::assertEqualsWithDelta($step, $gcd->getStep() ?? 0.0, 0.00001);
			self::assertSame($step === 0.05, $gcd->record(0.0, 0.205));
		}
	}

	public function testTrialDistinguishesSparseCountsFromContinuousTurns() : void{
		$gcd = new RotationGcd();
		for($i = 0; $i < 24; ++$i){
			$gcd->record(0.15 * (1 + $i % 5), 0.0);
		}
		$step = $gcd->getStep();
		self::assertNotNull($step);
		for($i = 0; $i < 24; ++$i){
			$gcd->record(0.225, 0.0);
			self::assertTrue($gcd->isRecalibrating());
		}
		for($i = 1; $i <= 12; ++$i){
			$gcd->record(0.007, 0.019);
			self::assertSame($i < 4, $gcd->isRecalibrating());
		}
		self::assertSame($step, $gcd->getStep());
	}

	public function testContinuousOffGridTurnsDuringCombat() : void{
		$target = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.62, 0);
		foreach([false, true] as $assisted){
			$check = new AimAssistCheck();
			$yaw = 0.0;
			$reports = 0;
			for($tick = 0; $tick <= 150; ++$tick){
				$time = $tick * 50_000_000;
				$counts = 1 + $tick % 7;
				$yaw += $tick < 40 ? 0.15 * $counts : ($assisted ? 0.37 + sin($tick * 0.51) * 0.19 : 0.093 * $counts);
				$check->recordInput($tick, InputMode::MOUSE_KEYBOARD, $yaw, 0, $eye, $time);
				if($tick >= 40 && $tick % 8 === 0 && $check->recordAttack(AltayPlayer::actor($target), null, $time + 1)){
					++$reports;
				}
			}
			self::assertSame($assisted, $reports > 0);
		}
	}

	public function testSmallCorrectionsBetweenIdleAttacks() : void{
		$target = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.62, 0);
		foreach([false, true] as $assisted){
			$check = new AimAssistCheck();
			$yaw = 0.0;
			$reports = 0;
			for($tick = 0; $tick <= 110; ++$tick){
				$time = $tick * 50_000_000;
				if($tick < 30){
					$yaw += 0.15 * (1 + $tick % 5);
				}elseif($tick % 10 <= 1){
					$yaw += $assisted ? 0.019 + 0.01 * sin($tick) : 0.093;
				}
				$check->recordInput($tick, InputMode::MOUSE_KEYBOARD, $yaw, 0, $eye, $time);
				if($tick >= 30 && $tick % 5 === 0 && $check->recordAttack(AltayPlayer::actor($target), null, $time)){
					++$reports;
				}
			}
			self::assertSame($assisted, $reports > 0);
		}
	}

	public function testCorrectionsSeparatedByNormalTurns() : void{
		$target = new SimulatedPlayer("Target");
		$check = new AimAssistCheck();
		$eye = new Vector3(0, 65.62, 0);
		$yaw = 0.0;
		for($tick = 0; $tick <= 70; ++$tick){
			$time = $tick * 50_000_000;
			$yaw += $tick >= 39 && ($tick % 10 === 9 || $tick % 10 === 0) ? 0.019 : 0.15 * (1 + $tick % 5);
			$check->recordInput($tick, InputMode::MOUSE_KEYBOARD, $yaw, 0, $eye, $time);
			if($tick >= 40 && $tick % 10 === 0){
				self::assertSame($tick === 70, $check->recordAttack(AltayPlayer::actor($target), null, $time));
			}
		}
	}

	public function testRapidAttacksDuringSensitivityChange() : void{
		$check = new AimAssistCheck();
		$player = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.62, 0);
		$yaw = 0.0;
		for($tick = 0; $tick < 100; ++$tick){
			$time = $tick * 50_000_000;
			$yaw += ($tick < 40 ? 0.15 : 0.093) * (1 + $tick % 7);
			$check->recordInput($tick, InputMode::MOUSE_KEYBOARD, $yaw, 0, $eye, $time);
			self::assertFalse($check->recordAttack(AltayPlayer::actor($player), null, $time));
		}
	}

	public function testKnockbackCanChangeOnlyThePitch() : void{
		$player = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.621, 0);
		foreach([false, true] as $tracking){
			$check = new AimAssistCheck();
			for($tick = 0; $tick <= 5; ++$tick){
				$time = $tick * 50_000_000;
				$pos = new Vector3(0, 65.621, 2.5 + 0.12 * $tick);
				$pitch = rad2deg(atan2(0.4, $tracking ? $pos->z : 2.5));
				$check->recordInput($tick, InputMode::MOUSE_KEYBOARD, 0.0, $pitch, $eye, $time);
				self::assertSame($tracking && $tick === 5, $check->recordAttack(AltayPlayer::actor($player), $pos, $time));
			}
		}
	}

	public function testSensitivityChangeRelearnsStep() : void{
		$gcd = new RotationGcd();
		foreach([0.15, 0.083, 0.247] as $step){
			for($i = 0; $i < 36; ++$i){
				$gcd->record($step * (1 + $i % 7), $step * (2 + $i % 5));
			}
			self::assertEqualsWithDelta($step, $gcd->getStep() ?? 0.0, 0.00001);
		}
	}

	#[DataProvider("modes")]
	public function testIsolatedOffGridHitsAndDuplicateAttacks(int $mode) : void{
		$check = new AimAssistCheck();
		$player = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.62, 0);
		$yaw = 359.5;
		$pitch = 10.0;
		$scale = $mode === InputMode::GAME_PAD ? 0.7 : 1.0;
		for($tick = 0; $tick <= 50; ++$tick){
			$time = $tick * 50_000_000;
			$attack = $tick >= 20 && $tick % 10 === 0;
			$yaw = fmod($yaw + 0.15 * (1 + $tick % 5), 360.0);
			$pitch += $scale * ($attack ? 0.225 : 0.15 * (1 + $tick % 4));
			$check->recordInput($tick, $mode, $yaw, $pitch, $eye, $time);
			if($attack){
				self::assertSame($tick === 50, $check->recordAttack(AltayPlayer::actor($player), null, $time + 1));
				self::assertFalse($check->recordAttack(AltayPlayer::actor($player), null, $time + 2));
			}
		}
	}

	#[DataProvider("modes")]
	public function testNormalTurnsAndFloatRounding(int $mode) : void{
		$check = new AimAssistCheck();
		$target = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.62, 0);
		$yaw = 359.5;
		for($i = 0; $i < 1500; ++$i){
			$time = $i * 50_000_000;
			$turn = match($mode){
				InputMode::MOUSE_KEYBOARD => (1 + $i % 11) * (0.6 * ($i < 750 ? 0.5 : 0.7) + 0.15) ** 3 * 9600 * 0.3 / 1920,
				InputMode::GAME_PAD => sin($i / 9) * 8.3,
				default => cos($i / 11) * (1 + $i % 7)
			};
			$raw = unpack("gvalue", pack("g", fmod($yaw + $turn, 360)));
			if($raw === false || !is_float($raw["value"])){
				self::fail("Failed to encode rotation");
			}
			$yaw = $raw["value"];
			$check->recordInput($i, $mode, $yaw, 0.0, $eye, $time);
			if($i % 7 === 0){
				self::assertFalse($check->recordAttack(AltayPlayer::actor($target), null, $time + 1));
			}
		}
	}

	#[DataProvider("modes")]
	public function testMovingTargetNeedsRepeatedCentredHits(int $mode) : void{
		$check = new AimAssistCheck();
		$player = new SimulatedPlayer("Target");
		$eye = new Vector3(0, 65.621, 0);
		for($i = 0; $i <= 5; ++$i){
			$pos = new Vector3($i * 0.3, 65.621, 3);
			$yaw = rad2deg(atan2(-$pos->x, $pos->z));
			$time = $i * 50_000_000;
			$check->recordInput($i, $mode, $yaw, 0, $eye, $time);
			self::assertSame($i === 5, $check->recordAttack(AltayPlayer::actor($player), $pos, $time + 1));
		}
	}

	public function testTrackingWhileStrafingAroundStationaryTarget() : void{
		$target = new SimulatedPlayer("Target");
		$position = new Vector3(0, 65.621, 3);
		$check = new AimAssistCheck();
		for($tick = 0; $tick <= 5; ++$tick){
			$time = $tick * 50_000_000;
			$eye = new Vector3($tick * 0.3, 65.621, 0);
			$check->recordInput($tick, InputMode::MOUSE_KEYBOARD, rad2deg(atan2($eye->x, 3)), 0, $eye, $time);
			self::assertSame($tick === 5, $check->recordAttack(AltayPlayer::actor($target), $position, $time + 1));
		}
	}

	public function testGamepadStopsRequireConsistentHeightAndMovingTarget() : void{
		foreach([0.0, 0.3] as $movement){
			foreach([false, true] as $steady){
				$check = new AimAssistCheck();
				$player = new SimulatedPlayer("Target");
				$eye = new Vector3(0, 65.621, 0);
				for($i = 0; $i <= 4; ++$i){
					$pos = new Vector3($i * $movement, 65.621, 3);
					$yaw = rad2deg(atan2(-$pos->x, $pos->z)) + 0.12;
					$pitch = $steady ? 0.0 : ($i % 2) * 4.0;
					$time = $i * 150_000_000;
					$check->recordInput(3 * $i, InputMode::GAME_PAD, $yaw + 5.0, $pitch, $eye, $time);
					$check->recordInput(3 * $i + 1, InputMode::GAME_PAD, $yaw, $pitch, $eye, $time + 50_000_000);
					$check->recordInput(3 * $i + 2, InputMode::GAME_PAD, $yaw, $pitch, $eye, $time + 100_000_000);
					self::assertSame($i === 4 && $steady && $movement > 0, $check->recordAttack(AltayPlayer::actor($player), $pos, $time + 100_000_001));
				}
			}
		}
	}

	public function testStaleInputAndTargetChangesBreakEvidence() : void{
		$check = new AimAssistCheck();
		$players = [new SimulatedPlayer("First"), new SimulatedPlayer("Second")];
		$eye = new Vector3(0, 65.621, 0);
		for($i = 0; $i < 20; ++$i){
			$pos = new Vector3(($i % 6) * 0.3, 65.621, 3);
			$time = $i * 250_000_000;
			$check->recordInput($i, InputMode::GAME_PAD, rad2deg(atan2(-$pos->x, $pos->z)), 0, $eye, $time);
			self::assertFalse($check->recordAttack(AltayPlayer::actor($players[$i % 2]), $pos, $time + 1));
		}
		$check->recordInput(20, InputMode::TOUCHSCREEN, 10.0, 0.0, $eye, 5_000_000_000);
		self::assertFalse($check->recordAttack(AltayPlayer::actor($players[0]), null, 5_200_000_000));
	}
}
