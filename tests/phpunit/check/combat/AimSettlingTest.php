<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\core\combat\AimResponse;
use cairn\core\combat\AimSettling;
use cairn\core\network\LatencyTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;

final class AimSettlingTest extends TestCase{
	//signed input counts from a local combat recording
	private const YAW = [-5, -4, -3, -3, -3, -2, -2, -1, -1, -1, -1, -1, 0, 0, -1, 0];
	private const PITCH = [-4, -4, -4, -3, -4, -3, -4, -3, -2, -3, -2, -2, -2, -2, -1, -2];

	public function testPendingMovementNeedsAgreementAcrossPositions() : void{
		foreach(["agree", "opposite", "high ping", "lost actor"] as $case){
			$response = new AimResponse();
			$latency = new LatencyTracker();
			$point = new Vector3(0, 64, 3);
			$eye = new Vector3(0, 65.62, 0);
			$yaw = 11.0;
			$alerts = [];
			$previews = 0;
			for($tick = 0; $tick <= 32; ++$tick){
				$ns = 5_000_000_000 + ($tick - $tick % 2) * 50_000_000;
				if($tick % 10 === 0){
					$latency->getTransactions()->recordActor(7, $point);
					$id = $latency->beginProbe($ns - ($case === "high ping" ? 2_000_000_000 : 50_000_000));
					self::assertNotNull($id);
					self::assertTrue($latency->acknowledge($id, $ns));
					$latency->getTransactions()->recordActor(7, new Vector3($case === "opposite" ? -1.2 : 0.1, 64, 3));
				}
				if($tick > 0){
					$i = ($tick - 1) % 16;
					$yaw += self::YAW[$i] * 0.15;
					$response->input($tick, $yaw, self::PITCH[$i] * 0.15, $eye, $ns, $latency);
				}
				if($case === "lost actor" && $tick === 18){
					$response->reset("missing actor");
				}
				if($tick % 4 === 0){
					$alert = $response->attack(7, $tick, $yaw, $ns);
					$previews += (int) ($response->takePreview() !== null);
					if($alert !== null){
						$alerts[] = $tick;
					}
				}
			}
			self::assertSame($case === "agree" ? [32] : [], $alerts, $case);
			self::assertSame($case === "agree" || $case === "lost actor" ? 1 : 0, $previews, $case);
		}
	}

	public function testFlickOnlyRetainsAttackContext() : void{
		$check = new AimSettling();
		$start = 4_000_000_000;
		$check->attack($start);
		$check->attack($start + 200_000_000);
		for($i = 0; $i < 8; ++$i){
			$check->record(0.0, 0.0, false, $start + $i * 50_000_000);
		}
		$check->record(18.0, 5.0, false, $start + 400_000_000);
		foreach(self::YAW as $i => $count){
			$ns = $start + 450_000_000 + $i * 50_000_000;
			$check->record($count * 0.15, self::PITCH[$i] * 0.15, $count !== 0, $ns);
			if($i === 8){
				self::assertNull($check->attack($ns));
			}
		}
		$preview = $check->attack($start + 1_200_000_000);
		self::assertNotNull($preview);
		self::assertFalse($preview[0]);
	}

	public function testCorrectionsAtStops() : void{
		foreach(["aligned", "rounded", "horizontal only", "one way", "away", "alternating", "sparse", "no reversal"] as $case){
			$check = new AimSettling();
			$matches = [];
			$tick = 0;
			for($i = 0; $i < 12; ++$i){
				$turn = $case === "one way" || $i % 2 === 0 ? 0.45 : -0.3;
				$p = $case === "alternating" && $i % 2 === 0 ? 0.45 : -0.3;
				if($case === "horizontal only" || ($case === "rounded" && $i % 3 === 1)){
					$p = 0.0;
				}
				$check->record(-$turn, $case === "no reversal" ? -0.2 : 0.6, false, ++$tick * 50_000_000);
				$check->record($turn, $p, $case !== "away", ++$tick * 50_000_000);
				$pause = $case === "sparse" ? 9 : 1;
				for($j = 0; $j < $pause; ++$j){
					$check->record(0.0, 0.0, false, ++$tick * 50_000_000);
				}
				$result = $check->attack($tick * 50_000_000);
				if($result !== null){
					$matches[] = $result[0];
				}
			}
			self::assertSame($case === "aligned" || $case === "rounded" ? [true] : [], $matches, $case);
		}
	}

	/** @return iterable<string, array{string}> */
	public static function cases() : iterable{
		foreach(["held", "batched", "away", "constant", "horizontal", "reversal", "manual", "expired", "sensitivity", "compressed"] as $case){
			yield $case => [$case];
		}
	}

	#[DataProvider("cases")]
	public function testIndependentCorrections(string $case) : void{
		$check = new AimSettling();
		$results = [];
		for($run = 0; $run < 2; ++$run){
			$step = $case === "sensitivity" && $run === 1 ? 0.1 : 0.15;
			foreach(self::YAW as $i => $count){
				$now = 1_000_000_000 + $run * ($case === "expired" ? 6_000_000_000 : 1_000_000_000) +
					($i - ($case === "batched" ? $i % 3 : 0)) * ($case === "compressed" ? 10_000_000 : 50_000_000);
				$p = match($case){
					"constant" => -0.3,
					"horizontal" => 0.0,
					"reversal" => $i === 6 ? 0.3 : self::PITCH[$i] * $step,
					"manual" => self::PITCH[$i] * $step + 0.013 * ($i % 3),
					default => self::PITCH[$i] * $step
				};
				$check->record($count * $step, $p, $count !== 0 && $case !== "away", $now);
				if($i % 3 === 0 && ($result = $check->attack($now)) !== null){
					$results[] = $result[0];
				}
			}
		}
		self::assertSame(match($case){
			"held", "batched" => [false, true],
			"expired", "sensitivity" => [false, false],
			default => []
		}, $results);
	}
}
