<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\AimAssistCheck;
use cairn\core\state\Actor;
use cairn\core\state\Input;
use cairn\core\state\Size;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use function atan2;
use function deg2rad;
use function rad2deg;
use function round;
use function tan;

final class AimCenteringTest extends TestCase{
	public function testGridAlignedHorizontalCorrectionsWithIndependentPitch() : void{
		foreach([Input::MODE_MOUSE_KEYBOARD, Input::MODE_GAME_PAD, Input::MODE_TOUCHSCREEN] as $mode){
			foreach(["tracking", "missing", "switch", "outside", "offset"] as $case){
				$check = new AimAssistCheck();
				$target = new Actor(1, new Size(1.8, 0.6), 0);
				$other = new Actor(2, $target->size, 0);
				$eye = new Vector3(0, 65.62, 0);
				foreach([0.0, 0.2, 0.32, 0.18, -0.07, -0.19, 0.02, 0.12] as $tick => $x){
					$time = $tick * 50_000_000;
					$yaw = round(rad2deg(atan2(-$x, 3.0)) / 0.15) * 0.15;
					$pitch = $case === "outside" ? -30.0 : 3.0 + ($tick % 3) * 1.5;
					$check->recordInput($tick, $mode, $yaw + ($case === "offset" ? 0.45 : 0.0), $pitch, $eye, $time);
					$pos = $case === "missing" && $tick === 3 ? null : new Vector3($x, 64, 3);
					$actor = $case === "switch" && $tick === 3 ? $other : $target;
					self::assertSame($tick === 7 && $case === "tracking", $check->recordAttack($actor, $pos, $time), $case);
					self::assertFalse($check->recordAttack($actor, $pos, $time + 1));
				}
			}
		}
	}

	public function testConstantTurnPastMovingTarget() : void{
		$check = new AimAssistCheck();
		$target = new Actor(1, new Size(1.8, 0.6), 1.62);
		$eye = new Vector3(0, 65.62, 0);
		for($tick = 0; $tick <= 60; ++$tick){
			$time = $tick * 50_000_000;
			$check->recordInput($tick, Input::MODE_MOUSE_KEYBOARD, -6 * 0.13668753 * $tick, 0, $eye, $time);
			if($tick % 3 === 0){
				self::assertFalse($check->recordAttack($target, new Vector3(0.18 + 0.02 * $tick, 65.62, 3), $time));
			}
		}
	}

	public function testConstantTurnStaysCentredWithoutCorrections() : void{
		$check = new AimAssistCheck();
		$target = new Actor(1, new Size(1.8, 0.6), 1.62);
		$eye = new Vector3(0, 65.62, 0);
		for($tick = 0; $tick <= 30; ++$tick){
			$time = $tick * 50_000_000;
			$yaw = -6 * 0.13668753 * $tick;
			$check->recordInput($tick, Input::MODE_MOUSE_KEYBOARD, $yaw, 0, $eye, $time);
			if($tick % 3 === 0){
				$position = new Vector3(-3 * tan(deg2rad($yaw)), 65.62, 3);
				self::assertFalse($check->recordAttack($target, $position, $time));
			}
		}
	}

	public function testConstantPitchDuringKnockback() : void{
		$check = new AimAssistCheck();
		$target = new Actor(1, new Size(1.8, 0.6), 1.62);
		$eye = new Vector3(0, 65.62, 0);
		for($tick = 0; $tick <= 8; ++$tick){
			$time = $tick * 50_000_000;
			$pitch = 9.0 - 0.4 * $tick;
			$check->recordInput($tick, Input::MODE_MOUSE_KEYBOARD, 0, $pitch, $eye, $time);
			$position = new Vector3(0, 65.62, 0.4 / tan(deg2rad($pitch)));
			self::assertFalse($check->recordAttack($target, $position, $time));
		}
	}
}
