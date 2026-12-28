<?php

declare(strict_types=1);

namespace cairn\tests\core\combat;

use cairn\core\combat\HorizontalTracking;
use PHPUnit\Framework\TestCase;

final class HorizontalTrackingTest extends TestCase{
	public function testConstantMouseSpeedAlongMovingTarget() : void{
		$tracking = new HorizontalTracking();
		for($tick = 0; $tick <= 30; $tick += 3){
			$yaw = -3 * 0.13668753 * $tick;
			self::assertFalse($tracking->record(1, 0.6, 0.18 + 0.02 * $tick, 3.0, $yaw, 0.0, $tick), "tick $tick");
		}
	}

	public function testConstantSpeedAcrossYawWrapAndUnevenAttackIntervals() : void{
		$tracking = new HorizontalTracking();
		foreach([0, 3, 8, 11, 16, 19, 24] as $tick){
			$yaw = 2.0 - 0.4 * $tick;
			$x = 2.82 * tan(deg2rad(-$yaw));
			$x += $x < 0.0 ? -0.18 : 0.18;
			self::assertFalse($tracking->record(1, 0.6, $x, 3.0, $yaw < 0.0 ? $yaw + 360.0 : $yaw, 0.0, $tick));
			self::assertLessThanOrEqual(1, $tracking->getHits());
		}
	}
}
