<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\AimAssistCheck;
use cairn\core\combat\AimResponse;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Actor;
use cairn\core\state\Input;
use cairn\core\state\Size;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use function atan2;
use function cos;
use function deg2rad;
use function rad2deg;
use function round;
use function sin;

final class AimResponseTest extends TestCase{
	public function testHorizontalApproachesNeedOppositeIndependentMatches() : void{
		foreach(["opposite", "same side", "different gain", "linear", "pending", "high ping", "new target", "tick gap"] as $case){
			$response = new AimResponse();
			$latency = new LatencyTracker();
			$eye = new Vector3(0, 65.62, 0);
			$point = new Vector3(0, 64, 3);
			$alerts = [];
			$previews = 0;
			for($tick = 0; $tick <= 32; ++$tick){
				$ns = 4_000_000_000 + $tick * 50_000_000;
				$target = $case === "new target" && $tick >= 16 ? 8 : 7;
				if($tick % 10 === 0){
					$latency->getTransactions()->recordActor(7, $point);
					$latency->getTransactions()->recordActor(8, $point);
					$id = $latency->beginProbe($ns - ($case === "high ping" ? 2_000_000_000 : 50_000_000));
					self::assertNotNull($id);
					self::assertTrue($latency->acknowledge($id, $ns));
					if($case === "pending"){
						$latency->getTransactions()->recordActor(7, new Vector3(0.5, 64, 3));
					}
				}
				$i = $tick % 16;
				$rate = $case === "different gain" && $tick >= 16 ? 0.84 : 0.925;
				$angle = $case === "linear" ? 5.25 - 0.3 * $i : round(35 * $rate ** $i) * 0.15;
				$yaw = $tick < 16 || $case === "same side" ? $angle : -$angle;
				if($tick === 16 && $case === "tick gap"){
					$response->reset("client tick gap");
				}
				$response->input($tick, $yaw, 0.0, $eye, $ns, $latency);
				if($tick % 4 === 0){
					$result = $response->attack($target, $tick, $yaw, $ns);
					if($result !== null){
						$alerts[] = $result;
					}
					$notice = $response->takePreview();
					if($notice !== null && str_contains($notice, "horizontal convergence")){
						++$previews;
					}
				}
			}
			if($case === "opposite"){
				self::assertSame(1, $previews);
				self::assertCount(1, $alerts);
				self::assertStringContainsString("horizontal convergence", $alerts[0]);
			}else{
				self::assertSame([], $alerts, $case);
			}
		}
	}

	/** @return iterable<string, array{string, bool}> */
	public static function traces() : iterable{
		yield "consecutive inputs delivered together" => ["grouped", true];
		yield "pending movement in a batch" => ["pending", false];
		yield "three inputs per batch" => ["triples", true];
		yield "irregular aim in batches" => ["noisy triples", false];
		yield "compressed clock" => ["compressed", false];
		yield "missing client tick" => ["client gap", false];
		yield "short bursts retain valid segments" => ["bursts", true];
		yield "short bursts with inconsistent turns" => ["noisy bursts", false];
		yield "sliding past a stationary interval" => ["slow start", true];
		yield "smoothed pursuit" => ["momentum", true];
		yield "change after calibration" => ["unstable", false];
		yield "quiet second window" => ["quiet", true];
		yield "spaced hits" => ["spaced", true];
		yield "disconnected bursts" => ["separate", false];
		yield "one way" => ["one way", true];
		foreach(["immediate", "one tick", "delayed", "variable", "steady", "missing", "high ping", "switch", "gap", "one window"] as $case){
			yield $case => [$case, $case === "immediate" || $case === "one tick"];
		}
	}

	#[DataProvider("traces")]
	public function testResponseToRelativeMotion(string $case, bool $expected) : void{
		$target = new Actor(7, new Size(1.9, 0.6), 0);
		$point = new Vector3(0, 64, 3);
		$latency = new LatencyTracker();
		$latency->getTransactions()->recordActor(7, $point);
		$check = new AimAssistCheck();
		$yaw = 2.4;
		$turn = 0.0;
		$interval = match($case){
			"spaced" => 12,
			"separate" => 17,
			default => 5
		};
		$errors = [];
		$reports = 0;
		$lastProbe = 0;
		$bursts = $case === "bursts" || $case === "noisy bursts";
		$duration = $case === "quiet" ? 75 : ($interval > 5 ? 72 : ($bursts || $case === "slow start" ? 75 : 50));
		for($tick = 0; $tick <= $duration; ++$tick){
			$time = 4_000_000_000 + $tick * ($case === "compressed" ? 20_000_000 : 50_000_000);
			if($case === "triples" || $case === "noisy triples"){
				$time -= ($tick % 3) * 50_000_000;
			}
			if($time - $lastProbe >= 500_000_000 && $case !== "missing"){
				$lastProbe = $time;
				$id = $latency->beginProbe($time - ($case === "high ping" ? 2_000_000_000 : 50_000_000));
				self::assertNotNull($id);
				self::assertTrue($latency->acknowledge($id, $time));
			}
			$eye = new Vector3(0.55 * sin($tick * 0.26) + 0.09 * sin($tick * 0.63), 65.62, 0);
			if($case === "slow start" && $tick < 18){
				$eye->x = 0.0;
			}elseif($case === "one way"){
				$angle = -70.0 + $tick * 2.8 + 5.8 * sin($tick * 0.45);
				$eye->x = 2.4 * sin(deg2rad($angle));
				$eye->z = 3.0 - 2.4 * cos(deg2rad($angle));
				if($tick === 0){
					$yaw += $angle;
				}
			}
			$errors[] = rad2deg(atan2($eye->x, 3.0 - $eye->z)) - $yaw + 2.4;
			$delay = match($case){
				"delayed" => 3,
				"one tick" => 1,
				default => 0
			};
			$gain = $case === "noisy triples" || $case === "variable" || $case === "noisy bursts" ? 0.42 + 0.19 * sin($tick * 1.8) : 0.42;
			if($case === "one window" && $tick > 25){
				$gain = 0.8;
			}
			$desired = ($errors[$tick - $delay] ?? 0.0) * $gain;
			if($case === "momentum" || $case === "unstable"){
				$desired += ($case === "unstable" && $tick % 20 >= 10 ? 0.15 : 0.56) * $turn;
			}
			$turn = $case === "steady" ? 0.15 : round($desired / 0.15) * 0.15;
			if($case === "quiet" && $tick > 25 && $tick <= 50){
				$turn = 0.0;
			}
			$yaw += $turn;
			if($case === "pending"){
				$latency->getTransactions()->recordActor(7, new Vector3(0, 64, 3 + $tick * 0.02));
			}
			if((($case === "grouped" || $case === "pending") && $tick % 5 === 2) || ($bursts && $tick % 13 === 7)){
				$time -= 49_000_000;
			}
			$sequence = $case === "gap" && $tick >= 26 ? $tick + 1 : $tick;
			$clientTick = $case === "client gap" && $tick >= 26 ? $tick + 1 : $tick;
			$check->recordInput($sequence, Input::MODE_MOUSE_KEYBOARD, $yaw < 0 ? $yaw + 360 : $yaw, 6, $eye, $time, $latency, $clientTick);
			if($tick % $interval === 0){
				if($case === "momentum" && $tick === 5){
					self::assertSame("", $check->takeResponseTrace());
				}elseif($case === "momentum" && $tick === 10){
					self::assertStringContainsString(" 6/", $check->takeResponseTrace());
					self::assertSame("", $check->takeResponseTrace());
				}
				$actor = $case === "switch" && $tick === 25 ? new Actor(8, $target->size, 0) : $target;
				if($check->recordAttack($actor, $case === "missing" ? null : $point, $time)){
					self::assertStringContainsString("repeated aim response", $check->getMeasurement());
					if($case === "momentum"){
						self::assertStringContainsString("momentum", $check->getMeasurement());
					}
					if($case === "quiet"){
						self::assertGreaterThan(50, $tick);
					}
					++$reports;
				}
				$preview = $check->takePreview();
				if($case === "quiet" && $tick === 25){
					self::assertStringContainsString("first match", $preview ?? "");
				}
				if($case === "high ping" || $case === "missing" || $case === "steady"){
					self::assertNull($preview);
				}
			}
		}
		if($bursts){
			self::assertStringContainsString("0 skipped", $check->getResponseReport());
		}
		self::assertSame((int) $expected, $reports, $check->getResponseReport());
	}
}
