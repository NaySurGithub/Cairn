<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\MovementChecks;
use cairn\check\movement\NoSlowCheck;
use cairn\core\movement\MovementTerrain;
use cairn\core\network\LatencyTracker;
use cairn\core\state\BlockState;
use cairn\core\state\PlayerView;
use cairn\core\state\Position;
use cairn\core\state\Size;
use cairn\core\state\WorldView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoSlowCheckTest extends TestCase{
	/** @return iterable<string, array{string, bool}> */
	public static function uses() : iterable{
		yield "batched at two seconds RTT" => ["confirmed", true];
		foreach(["airborne", "unknown item", "no reply", "impulse", "ice", "pending block", "released", "disabled"] as $case){
			yield $case => [$case, false];
		}
	}

	#[DataProvider("uses")]
	public function testGroundedItemUse(string $case, bool $expected) : void{
		$world = $this->createStub(WorldView::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$ground = new BlockState($case === "ice" ? MovementTerrain::SLIPPERY : MovementTerrain::NORMAL, true);
		$air = new BlockState(MovementTerrain::NORMAL, air: true);
		$world->method("getBlockAt")->willReturnCallback(static fn(int $x, int $y) => $y === 63 ? $ground : $air);
		$player = $this->createStub(PlayerView::class);
		$player->method("allowsMovementChecks")->willReturn(true);
		$player->method("isOnGround")->willReturn($case !== "airborne");
		$player->method("isUsingItem")->willReturn(true);
		$player->method("getSlowingItemId")->willReturn($case === "unknown item" ? null : 7);
		$player->method("getSize")->willReturn(new Size(1.8, 0.6));
		$player->method("getMovementSpeed")->willReturn(0.1);
		$x = 0.0;
		$player->method("getPosition")->willReturnCallback(static function() use (&$x, $world) : Position{
			return new Position($x, 64.0, 0.5, $world);
		});
		$latency = new LatencyTracker();
		$id = $latency->beginProbe(0);
		self::assertNotNull($id);
		if($case !== "no reply"){
			self::assertTrue($latency->acknowledge($id, 2_000_000_000));
		}
		$checks = new MovementChecks(false, false, false, noSlow: $case !== "disabled");
		$flags = [];
		for($tick = 1; $tick <= 19; ++$tick){
			$x += 0.24;
			$now = 2_000_000_000 + $tick * 1000;
			if($tick === 10 && $case === "impulse"){
				$checks->recordMotion(new \pocketmine\math\Vector3(0.4, 0.2, 0), $now);
			}
			if($tick === 10 && $case === "pending block"){
				$latency->getTransactions()->terrainChanges()->setBlock(2, 63, 0, 0, 1);
			}
			$result = $checks->recordInput($player, $latency, $tick, $now, $case !== "released" || $tick !== 10);
			if($result !== null){
				$flags[$tick] = $result;
			}
		}
		self::assertSame($expected ? [13 => NoSlowCheck::NAME, 19 => NoSlowCheck::NAME] : [], $flags);
	}

	public function testSustainedWalkingSpeedAfterMomentum() : void{
		$check = new NoSlowCheck();
		for($tick = 0; $tick < 6; ++$tick){
			self::assertFalse($check->record(0.28 ** 2, 0.13, 0.0, 7));
		}
		for($tick = 0; $tick < 5; ++$tick){
			self::assertFalse($check->record(0.21 ** 2, 0.13, 0.0, 7));
		}
		self::assertTrue($check->record(0.24 ** 2, 0.13, 0.0, 7));
		self::assertStringContainsString("0.2150 / ", $check->getMeasurement());
		self::assertStringContainsString("6 ticks, item 7", $check->getMeasurement());
		self::assertFalse($check->record(0.24 ** 2, 0.13, 0.0, 7));
	}

	public function testSlowingDownAndIsolatedBursts() : void{
		$check = new NoSlowCheck();
		foreach([0.30, 0.26, 0.21, 0.17, 0.14, 0.12] as $speed){
			self::assertFalse($check->record($speed ** 2, 0.13, 0.0, 1));
		}
		for($tick = 0; $tick < 48; ++$tick){
			$speed = $tick % 6 === 5 ? 0.10 : 0.23;
			self::assertFalse($check->record($speed ** 2, 0.13, 0.0, 1));
		}
	}

	public function testSpeedAttributeAndCoordinatePrecision() : void{
		foreach([[0.20, 0.0], [0.13, 0.05]] as [$attribute, $precision]){
			$check = new NoSlowCheck();
			for($tick = 0; $tick < 32; ++$tick){
				self::assertFalse($check->record(0.22 ** 2, $attribute, $precision, 2));
			}
			for($tick = 0; $tick < 6; ++$tick){
				self::assertSame($tick === 5, $check->record(0.34 ** 2, $attribute, $precision, 2));
			}
		}
	}

	public function testItemChangeAndInterruptedUseRestartGrace() : void{
		$check = new NoSlowCheck();
		foreach([1, 2, 2] as $itemId){
			for($tick = 0; $tick < 11; ++$tick){
				self::assertFalse($check->record(0.24 ** 2, 0.13, 0.0, $itemId));
			}
			if($itemId === 2){
				$check->reset();
			}
		}
	}
}
