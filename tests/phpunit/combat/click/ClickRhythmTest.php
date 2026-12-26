<?php

declare(strict_types=1);

namespace cairn\tests\combat\click;

use cairn\combat\click\ClickRhythm;
use PHPUnit\Framework\TestCase;

final class ClickRhythmTest extends TestCase{
	public function testFitRemovesGradualDriftWithoutInventingNegativeFatigue() : void{
		foreach([0.6, -0.6] as $slope){
			$work = [0.0];
			$times = [0];
			for($i = 1; $i <= 40; ++$i){
				$work[] = $work[$i - 1] + $i / 40;
				$times[] = (int) round(2 * $i + $slope * $work[$i]);
			}
			$fit = ClickRhythm::measure($times, $work);
			self::assertEqualsWithDelta(max(0.0, $slope), $fit->slowdown, 0.04);
			self::assertSame($slope > 0.0, $fit->spread < 1.2);
		}
	}
}
