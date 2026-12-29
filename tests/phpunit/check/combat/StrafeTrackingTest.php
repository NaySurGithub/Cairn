<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\AimAssistCheck;
use cairn\core\combat\StrafeTracking;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Actor;
use cairn\core\state\Input;
use cairn\core\state\Size;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use function atan2;
use function rad2deg;
use function round;
use function sin;

final class StrafeTrackingTest extends TestCase{
	public function testRepeatedWindowsAndUnstableCorrections() : void{
		$tracking = new StrafeTracking();
		$indices = range(3, 22);
		$strafe = $turns = $errors = [];
		for($i = 0; $i < 23; ++$i){
			$strafe[] = $i < 12 ? 2.0 : -2.0;
			$v = $i < 10 ? 2.0 : ($i > 16 ? -2.0 : (13 - $i) * 0.6);
			$turns[] = $v;
			$errors[] = $v * 4;
		}
		$check = static function(int $tick, bool $crossings = false, bool $jerky = false) use ($tracking, $indices, $strafe, $errors, $turns) : ?string{
			if($crossings){
				$errors[4] = $errors[5] = 0.5;
			}
			if($jerky){
				$turns[7] = 6.0;
			}
			return $tracking->evaluate($indices, range($tick, $tick + 22), $strafe, array_values($errors), array_values($turns), $tick * 50_000_000, 0.25, 0, 0.97, 0.28);
		};
		self::assertNull($check(0));
		self::assertStringContainsString("1/3", $tracking->getReport());
		self::assertNull($check(12));
		self::assertStringContainsString("1/3", $tracking->getReport());
		self::assertNull($check(24, true));
		self::assertStringContainsString("overshoots 2", $tracking->getReport());
		self::assertNull($check(48, false, true));
		self::assertStringNotContainsString("/3", $tracking->getReport());
		self::assertNull($check(72));
		self::assertStringContainsString("2/3", $tracking->getReport());
		self::assertNotNull($check(96));
	}

	/** @return iterable<string, array{string}> */
	public static function cases() : iterable{
		foreach(["consistent", "late", "variable", "jerky", "no strafe", "expired", "missing ACK", "grouped"] as $case){
			yield $case => [$case];
		}
	}

	#[DataProvider("cases")]
	public function testEngagements(string $case) : void{
		$latency = new LatencyTracker();
		$aim = new AimAssistCheck();
		$point = new Vector3(0, 64, 3);
		$reports = [];
		$alerts = [];
		for($fight = 0; $fight < 3; ++$fight){
			$target = new Actor(7 + $fight, new Size(1.9, 0.6), 0);
			$latency->getTransactions()->recordActor($target->id, $point);
			$yaw = 2.0;
			$errors = [];
			$gap = $case === "expired" ? 220 : 30;
			for($i = 0; $i < $gap; ++$i){
				$tick = $fight * $gap + $i;
				$ns = 4_000_000_000 + $tick * 50_000_000;
				if($case === "grouped"){
					$ns -= $tick % 2 * 50_000_000;
				}
				if($tick % 10 === 0 && !($case === "missing ACK" && $fight === 1)){
					$id = $latency->beginProbe($ns - 50_000_000);
					self::assertNotNull($id);
					self::assertTrue($latency->acknowledge($id, $ns));
				}
				$x = (0.62 + $fight * 0.04) * sin($i * 0.30);
				$eye = new Vector3($case === "no strafe" ? 0 : $x, 65.62, 0);
				$errors[] = rad2deg(atan2($x, 3.0)) - $yaw + 2.0;
				$gain = $case === "variable" && $fight === 1 ? 0.55 : 0.32;
				$noise = $case === "jerky" ? ($i % 2 === 0 ? 0.6 : -0.6) : 0.32 * sin($i * 1.15);
				$turn = ($errors[$i - ($case === "late" ? 2 : 0)] ?? 0.0) * $gain + $noise;
				$yaw += round($turn / 0.15) * 0.15;
				$aim->recordInput($tick, Input::MODE_MOUSE_KEYBOARD, $yaw, 12.0, $eye, $ns, $latency, $tick);
				if($i <= 25 && $i % 5 === 0){
					if($aim->recordAttack($target, $point, $ns)){
						$alerts[] = [$fight, $aim->getMeasurement()];
					}
					if($i === 25){
						$reports[] = $aim->getResponseReport();
					}
				}
			}
		}
		$detail = implode("\n", $reports);
		if($case === "consistent" || $case === "grouped"){
			self::assertCount(1, $alerts, $detail);
			self::assertSame(2, $alerts[0][0]);
			self::assertStringContainsString("repeated strafe tracking", $alerts[0][1]);
		}else{
			self::assertSame([], $alerts, $detail);
		}
	}
}
