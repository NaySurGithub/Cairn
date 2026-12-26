<?php

declare(strict_types=1);

namespace cairn\tests\platform\aquarelay;

use cairn\network\TransactionQueue;
use cairn\platform\aquarelay\BlockPalette;
use cairn\platform\aquarelay\ClientWorld;
use cairn\state\BlockSection;
use cairn\state\Position;
use PHPUnit\Framework\TestCase;

final class ClientWorldTest extends TestCase{
	public function testOnlySettledTerrainSurvivesInputBoundaries() : void{
		$queue = new TransactionQueue();
		$world = new ClientWorld($queue, BlockPalette::fromArray([
			"protocol" => 1, "hashed" => false, "blocks" => ["air", "solid", "liquid"]
		]));
		$feet = new Position(2.5, 64.0, 3.5, $world);
		$queue->terrainChanges()->setSection(0, 3, 0, new BlockSection([[0, "", [2]]]));
		$queue->terrainChanges()->setSection(0, 4, 0, new BlockSection([]));
		$queue->seal(1);
		$queue->acknowledge(1, 2_000_000_001);
		$world->beginInput(2_200_000_001);
		self::assertNull($world->standingSupport($feet, 0.6));
		foreach([2_200_000_002, 2_250_000_002] as $now){
			$world->beginInput($now);
			self::assertFalse($world->standingSupport($feet, 0.6));
			self::assertTrue($world->getBlockAt(2, 63, 3)?->liquid);
		}
		$queue->terrainChanges()->setBlock(2, 63, 3, 0, 1);
		$world->beginInput(2_300_000_000);
		self::assertNull($world->standingSupport($feet, 0.6));
		self::assertNull($world->getBlockAt(2, 63, 3));
		$queue->seal(2_300_000_001);
		$queue->acknowledge(2_300_000_001, 4_300_000_001);
		$world->beginInput(4_500_000_002);
		self::assertTrue($world->standingSupport($feet, 0.6));
		self::assertNull($world->standingSupport($feet, 1.2));
		$queue->reset(false);
		$world->beginInput(4_600_000_002);
		self::assertNull($world->standingSupport($feet, 0.6));
		self::assertNull($world->getBlockAt(2, 63, 3));
	}

	public function testWaterloggedBlockCannotBecomeOpenLiquid() : void{
		$queue = new TransactionQueue();
		$world = new ClientWorld($queue, BlockPalette::fromArray([
			"protocol" => 1, "hashed" => false, "blocks" => ["air", "solid", "liquid"]
		]));
		$queue->terrainChanges()->setSection(0, 3, 0, new BlockSection([[0, "", [1]], [0, "", [2]]]));
		$queue->seal(1);
		$queue->acknowledge(1, 2_000_000_001);
		$world->beginInput(2_300_000_000);
		self::assertNull($world->getBlockAt(2, 63, 3));
	}
}
