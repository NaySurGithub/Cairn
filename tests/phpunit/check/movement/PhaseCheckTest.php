<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\PhaseCheck;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Position;
use cairn\core\state\Size;
use cairn\core\state\WorldView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\AxisAlignedBB;

final class PhaseCheckTest extends TestCase{
	/** @return iterable<string, array{string, int, bool}> */
	public static function traces() : iterable{
		yield "through a wall" => ["wall", 50_000_000, true];
		yield "through a wall at two seconds RTT" => ["wall", 2_000_000_000, true];
		foreach(["escape", "step", "alongside", "unknown", "changed", "no reply", "stale", "corner", "unloaded"] as $case){
			yield $case => [$case, 50_000_000, false];
		}
	}

	#[DataProvider("traces")]
	public function testMovementThroughBlocks(string $case, int $rttNs, bool $expected) : void{
		$world = $this->createStub(WorldView::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn($case !== "unloaded");
		$boxes = [new AxisAlignedBB(0, 63, 0, 4, 64, 2)];
		if($case === "step"){
			$boxes[] = new AxisAlignedBB(1, 64, 0, 2, 64.5, 1);
		}else{
			$boxes[] = new AxisAlignedBB(1, 64, 0, 2, 65, 1);
			$boxes[] = new AxisAlignedBB(1, 65, 0, 2, 66, 1);
		}
		$world->method("getBlockCollisionBoxes")->willReturnCallback(static function(AxisAlignedBB $query) use ($boxes, $case) : ?array{
			if($case === "unknown"){
				return null;
			}
			$hits = [];
			foreach($boxes as $box){
				if($query->intersectsWith($box)){
					$hits[] = $box;
				}
			}
			return $hits;
		});

		$latency = new LatencyTracker();
		$id = $latency->beginProbe(0);
		self::assertNotNull($id);
		if($case !== "no reply"){
			self::assertTrue($latency->acknowledge($id, $rttNs));
		}

		if($case === "changed"){
			$latency->getTransactions()->terrainChanges()->setBlock(1, 64, 0, 0, 1);
		}

		$check = new PhaseCheck();
		$size = new Size(1.8, 0.6);
		$from = new Position($case === "escape" ? 1.5 : 0.5, 64, $case === "alongside" ? 1.3 : 0.5, $world);
		$to = match($case){
			"step" => new Position(1.3, 64.5, 0.5, $world),
			"corner" => new Position(1.5, 64, 1.5, $world),
			default => new Position(2.5, 64, $from->z, $world)
		};
		$nowNs = $rttNs + ($case === "stale" ? 1_500_000_000 : 50_000_000);
		self::assertSame($expected, $check->record($from, $to, $size, $latency, $nowNs));
		if($expected){
			self::assertNotSame("", $check->getMeasurement());
			$check->reset();
			self::assertSame("", $check->getMeasurement());
		}
	}
}
