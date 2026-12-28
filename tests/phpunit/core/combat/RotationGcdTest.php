<?php

declare(strict_types=1);

namespace cairn\tests\core\combat;

use cairn\core\combat\RotationGcd;
use PHPUnit\Framework\TestCase;
use function count;

final class RotationGcdTest extends TestCase{
	private function calibratedMouse() : RotationGcd{
		$gcd = new RotationGcd();
		for($i = 0; $i < 24; ++$i){
			$gcd->record(0.15 * (1 + $i % 5), 0.0);
		}
		self::assertEqualsWithDelta(0.15, $gcd->getStep() ?? 0.0, 0.00001);
		return $gcd;
	}

	public function testRecalibrationWithLargeCountsAndLowSensitivity() : void{
		foreach([[0.4, 1920, 80], [0.0, 3840, 41], [0.0, 1920, 1]] as [$sensitivity, $width, $minimum]){
			$gcd = $this->calibratedMouse();
			$step = 2880 * (0.6 * $sensitivity + 0.15) ** 3 / $width;
			for($i = 0; $i < 24; ++$i){
				$noise = ($i % 3 - 1) * 0.00001;
				$gcd->record($step * ($minimum + 5 - $i % 6) + $noise, 0.0);
				if($i >= 7 && $i < 23){
					self::assertTrue($gcd->isRecalibrating());
				}
			}
			self::assertFalse($gcd->isRecalibrating());
			self::assertEqualsWithDelta($step, $gcd->getStep() ?? 0.0, 0.00001);
			self::assertFalse($gcd->record($step * 57, 0.0));
			self::assertTrue($gcd->record($step * 57.5, 0.0));
		}
	}

	public function testSmallGapAloneDoesNotProveANewSensitivity() : void{
		foreach([[0.100, 0.102, 0.104], [0.100, 0.102, 0.1043, 0.106]] as $angles){
			$gcd = $this->calibratedMouse();
			for($i = 0; $i < 24; ++$i){
				$gcd->record($angles[$i % count($angles)], 0.0);
			}
			self::assertFalse($gcd->isRecalibrating());
			self::assertEqualsWithDelta(0.15, $gcd->getStep() ?? 0.0, 0.00001);
		}
	}
}
