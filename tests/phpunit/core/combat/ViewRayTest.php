<?php

declare(strict_types=1);

namespace cairn\tests\core\combat;

use cairn\core\combat\ViewRay;
use PHPUnit\Framework\TestCase;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class ViewRayTest extends TestCase{
	public function testParallelGrazingAndBehind() : void{
		$box = new AxisAlignedBB(0.0, -0.5, 2.0, 0.6, 1.0, 2.6);
		self::assertEqualsWithDelta(0.0, ViewRay::expansion($box, 0, 0), 1.0e-12);
		self::assertEqualsWithDelta(2.0, ViewRay::expansion($box, 180, 0), 1.0e-12);
		self::assertFalse(ViewRay::isForward($box, 180, 0));
		self::assertEqualsWithDelta(0.7, ViewRay::expansion($box, -45, 0), 1.0e-12);
		self::assertEqualsWithDelta(2.0, ViewRay::expansion($box, 0, 90), 1.0e-12);
		self::assertSame(0.0, ViewRay::expansion(new AxisAlignedBB(-1, -1, -1, 1, 1, 1), 135, 80));
	}

	public function testExpansionBracketsFaceIntersections() : void{
		$random = new Randomizer(new Mt19937(391));
		$origin = new Vector3(0, 0, 0);
		for($i = 0; $i < 3000; ++$i){
			$x = $random->getInt(-500, 500) / 100;
			$y = $random->getInt(-500, 500) / 100;
			$z = $random->getInt(-500, 500) / 100;
			$box = new AxisAlignedBB($x, $y, $z, $x + 0.6, $y + 1.8, $z + 0.6);
			$yaw = $random->getInt(-3600, 3600) / 10;
			$pitch = $random->getInt(-900, 900) / 10;
			$end = new Vector3(-50 * sin(deg2rad($yaw)) * cos(deg2rad($pitch)), -50 * sin(deg2rad($pitch)), 50 * cos(deg2rad($yaw)) * cos(deg2rad($pitch)));
			$r = ViewRay::expansion($box, $yaw, $pitch);
			$larger = $r + 0.00001;
			self::assertNotNull($box->expandedCopy($larger, $larger, $larger)->calculateIntercept($origin, $end));
			if($r > 0.00001){
				$smaller = $r - 0.00001;
				self::assertNull($box->expandedCopy($smaller, $smaller, $smaller)->calculateIntercept($origin, $end));
			}
		}
	}
}
