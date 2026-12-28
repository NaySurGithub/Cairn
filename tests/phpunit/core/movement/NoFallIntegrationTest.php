<?php

declare(strict_types=1);

namespace cairn\tests\core\movement;

use cairn\check\movement\NoFallCheck;
use cairn\core\movement\FallDamage;
use cairn\core\movement\FallMovement;
use cairn\core\movement\FallTerrain;
use cairn\core\network\TransactionQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoFallIntegrationTest extends TestCase{
	/** @return iterable<string, array{bool}> */
	public static function arrivals() : iterable{
		yield "steady arrival" => [false];
		yield "buffered arrival" => [true];
	}

	#[DataProvider("arrivals")]
	public function testOnlySettledTerrainIsUsedAtTwoSecondRtt(bool $burst) : void{
		$check = new NoFallCheck();
		$queue = new TransactionQueue();
		$queue->changes()->setBlock(0, 63, 0, 0, 1);
		$queue->seal(0);
		for($tick = 0; $tick < 40; ++$tick){
			$nowNs = $tick * 50_000_000;
			self::assertTrue($queue->hasUnsettledBlock(0, 63, 0, $nowNs));
			self::assertFalse($check->recordMovement(new FallMovement($tick, 92.0 - $tick, $nowNs, FallTerrain::UNKNOWN, true)));
		}
		$queue->acknowledge(0, 2_000_000_000);
		for($tick = 40; $tick <= 44; ++$tick){
			$nowNs = $tick * 50_000_000;
			self::assertTrue($queue->hasUnsettledBlock(0, 63, 0, $nowNs));
			self::assertFalse($check->recordMovement(new FallMovement($tick, 52.0 - ($tick - 40), $nowNs, FallTerrain::UNKNOWN, true)));
		}
		for($tick = 45; $tick <= 60; ++$tick){
			$nowNs = $burst ? 3_000_000_000 : $tick * 50_000_000;
			self::assertFalse($queue->hasUnsettledBlock(0, 63, 0, $nowNs));
			$terrain = match(true){
				$tick >= 58 => FallTerrain::SUPPORTED,
				$tick === 57 => FallTerrain::NEAR_CONTACT,
				default => FallTerrain::CLEAR
			};
			$feetY = $tick < 58 ? 76.0 - ($tick - 45) : 64.0;
			self::assertSame($tick === 59, $check->recordMovement(new FallMovement($tick, $feetY, $nowNs, $terrain, $tick < 55)));
		}
	}

	public function testDirectAndDeferredAdaptersAgreeOnTheImpactTick() : void{
		$direct = new NoFallCheck();
		$deferred = new NoFallCheck();
		$pending = null;
		for($tick = 100; $tick <= 109; ++$tick){
			$feetY = $tick < 107 ? 70.0 - ($tick - 100) : 64.0;
			$terrain = $tick < 107 ? FallTerrain::CLEAR : FallTerrain::SUPPORTED;
			$frame = new FallMovement($tick, $feetY, 8_050_000_000, $terrain, $tick >= 102 && $tick < 106);
			self::assertSame($tick === 108, $direct->recordMovement($frame));
			if($pending !== null){
				self::assertSame($tick === 109, $deferred->recordMovement($pending));
			}
			if($tick === 107){
				$deferred->recordDamage(new FallDamage($tick, 3.0));
			}
			$pending = $frame;
		}
		self::assertStringStartsWith("6.000 blocks descended, 4 unsupported vertical collisions", $direct->getMeasurement());
		self::assertStringStartsWith("6.000 blocks descended, 4 unsupported vertical collisions", $deferred->getMeasurement());
		self::assertStringEndsWith("fall damage unobserved", $direct->getMeasurement());
		self::assertStringEndsWith("3.00 reported fall damage", $deferred->getMeasurement());
	}
}
