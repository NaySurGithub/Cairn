<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\NoFallMotionCheck;
use cairn\movement\fall\FallDamage;
use cairn\movement\fall\FallMovement;
use cairn\movement\fall\FallTerrain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function array_fill;
use function array_sum;
use function count;
use function pack;
use function unpack;
use const NAN;

final class NoFallMotionCheckTest extends TestCase{
	private const FALL = [0.0784, 0.1552, 0.2305, 0.3043, 0.3766, 0.4475, 0.5169, 0.5850, 0.6517, 0.7171];
	private const RESTART = [0.0, 0.0784, 0.1552, 0.2305, 0.3043];

	/** @return iterable<string, array{list<float>, ?string}> */
	public static function traces() : iterable{
		yield "stationary reset" => [self::RESTART, "descent reset"];
		yield "partial reset" => [[0.15, 0.2254, 0.2993], "descent reset"];
		yield "constant speed" => [array_fill(0, 5, 0.7171), "descent capped"];
		yield "cap between gravity steps" => [array_fill(0, 6, 0.75), "descent capped"];
		yield "rapid braking into cap" => [array_fill(0, 6, 0.30), "descent capped"];
		yield "short plateau" => [array_fill(0, 4, 0.7171), null];
		yield "one stalled position then catch up" => [[0.0, 1.75, 0.90], null];
		yield "one recovery tick" => [[0.0, 0.0784], null];
		yield "braking right into floor" => [[0.08], null];
		yield "vertical impulse" => [[-0.42, -0.33, -0.25], null];
		yield "no free fall after pause" => [[0.0, 0.0, 0.0], null];
		yield "hover after descent" => [array_fill(0, 10, 0.0), null];
		yield "ordinary descent" => [[0.7812, 0.8440, 0.9055, 0.9658, 1.0249], null];
		yield "repeated evidence only alerts once" => [[...self::RESTART, ...self::FALL, ...self::RESTART], "descent reset"];
	}

	/** @param list<float> $tail */
	#[DataProvider("traces")]
	public function testClearAirMotion(array $tail, ?string $expected) : void{
		$check = new NoFallMotionCheck();
		$steps = [...self::FALL, ...$tail];
		$y = 64.81 + array_sum($steps);
		foreach([0.0, ...$steps] as $tick => $drop){
			$y -= $drop;
			self::assertFalse($check->recordMovement(new FallMovement($tick, $y, 2_000_000_000, FallTerrain::CLEAR)));
		}
		$tick = count($steps) + 1;
		self::assertFalse($check->recordMovement(new FallMovement($tick, 64.11, 2_000_000_000, FallTerrain::NEAR_CONTACT)));
		self::assertFalse($check->recordMovement(new FallMovement($tick + 1, 64.0, 2_000_000_000, FallTerrain::SUPPORTED)));
		$reported = $check->recordMovement(new FallMovement($tick + 2, 64.0, 2_000_000_000, FallTerrain::SUPPORTED));
		if($expected !== null){
			self::assertTrue($reported);
			self::assertStringContainsString($expected, $check->getMeasurement());
		}else{
			self::assertFalse($reported);
		}
		self::assertFalse($check->recordMovement(new FallMovement($tick + 3, 64.0, 2_000_000_000, FallTerrain::SUPPORTED)));
	}

	/** @return iterable<string, array{string}> */
	public static function interruptions() : iterable{
		foreach(["terrain", "impulse", "ledge", "gap", "replay", "invalid", "correction", "cancelled", "zero", "bounce"] as $case){
			yield $case => [$case];
		}
	}

	#[DataProvider("interruptions")]
	public function testInterruptedFall(string $case) : void{
		$check = new NoFallMotionCheck();
		$y = 70.0;
		foreach([0.0, ...self::FALL, ...self::RESTART] as $tick => $drop){
			$y -= $drop;
			$event = $tick === 14 ? $case : "";
			if($event === "correction"){
				$check->reset();
			}
			$terrain = match($event){
				"terrain" => FallTerrain::UNKNOWN,
				"ledge" => FallTerrain::NEAR_CONTACT,
				default => FallTerrain::CLEAR
			};
			$frame = match($event){
				"gap" => $tick + 1,
				"replay" => $tick - 1,
				default => $tick
			};
			self::assertFalse($check->recordMovement(new FallMovement($frame, $event === "invalid" ? NAN : $y, $tick, $terrain, false, $event !== "impulse")));
		}
		if($case === "cancelled" || $case === "zero"){
			$check->recordDamage(new FallDamage(16, $case === "zero" ? 0.0 : 3.0, $case === "cancelled"));
		}
		self::assertFalse($check->recordMovement(new FallMovement(16, 64.0, 16, FallTerrain::SUPPORTED)));
		self::assertFalse($check->recordMovement(new FallMovement(17, $case === "bounce" ? 64.4 : 64.0, 17, FallTerrain::SUPPORTED)));
		self::assertSame("", $check->getMeasurement());
	}

	public function testTerminalSpeedAndFloatPrecision() : void{
		$check = new NoFallMotionCheck();
		$y = 320.0;
		$drop = 0.0;
		for($tick = 0; $tick < 300; ++$tick){
			$y -= $drop;
			$position = unpack("fy", pack("f", $y));
			self::assertIsArray($position);
			self::assertIsFloat($position["y"]);
			self::assertFalse($check->recordMovement(new FallMovement($tick, $position["y"], $tick, FallTerrain::CLEAR)));
			$drop = ($drop + 0.08) * 0.98;
		}
		self::assertFalse($check->recordMovement(new FallMovement(300, $y - 0.05, 300, FallTerrain::SUPPORTED)));
		self::assertFalse($check->recordMovement(new FallMovement(301, $y - 0.05, 301, FallTerrain::SUPPORTED)));
	}
}
