<?php

declare(strict_types=1);

namespace cairn\tests\core\movement;

use cairn\core\movement\MovementTerrain;
use cairn\core\state\BlockState;
use cairn\core\state\Position;
use cairn\core\state\Size;
use cairn\core\state\WorldView;
use PHPUnit\Framework\TestCase;

final class MovementTerrainTest extends TestCase{
	public function testInspectionCrossesFourChunksAndChecksEveryColumn() : void{
		$world = $this->createStub(WorldView::class);
		$chunks = [];
		$world->method("isChunkLoaded")->willReturnCallback(static function(int $x, int $z) use (&$chunks) : bool{
			$chunks[] = [$x, $z];
			return true;
		});
		$blocks = [];
		$world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use (&$blocks) : BlockState{
			$blocks["$x:$y:$z"] = true;
			return new BlockState(MovementTerrain::NORMAL, solid: $x === -15 && $z === 1 && $y === 66);
		});
		$feet = new Position(-16, 64, 0, $world);
		self::assertSame(MovementTerrain::SLIPPERY, MovementTerrain::inspect($feet, new Size(1.8, 2.0), true));
		self::assertSame([[-2, -1], [-2, 0], [-1, -1], [-1, 0]], $chunks);
		self::assertCount(3 * 3 * 4, $blocks);
	}

	public function testUnloadedChunkAtTheFarCornerStopsInspection() : void{
		$world = $this->createStub(WorldView::class);
		$world->method("isChunkLoaded")->willReturnCallback(static fn(int $x, int $z) : bool => $x !== 1 || $z !== -1);
		$world->method("getBlockAt")->willReturn(new BlockState(MovementTerrain::NORMAL));
		self::assertSame(MovementTerrain::UNKNOWN, MovementTerrain::inspect(new Position(16, 64, -16, $world), new Size(1.8, 0.6)));
	}
}
