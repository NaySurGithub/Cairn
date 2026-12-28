<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\AimAssistCheck;
use cairn\core\state\Actor;
use cairn\core\state\Input;
use cairn\core\state\Size;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use function deg2rad;
use function tan;

final class AimCenteringTest extends TestCase{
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
