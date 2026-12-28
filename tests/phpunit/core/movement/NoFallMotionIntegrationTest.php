<?php

declare(strict_types=1);

namespace cairn\tests\core\movement;

use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\core\movement\FallObservation;
use cairn\core\network\LatencyTracker;
use cairn\core\state\BlockState;
use cairn\core\state\EffectIds;
use cairn\core\state\Input;
use cairn\core\state\PlayerView;
use cairn\core\state\Position;
use cairn\core\state\Size;
use cairn\core\state\WorldView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use function intdiv;
use function max;

final class NoFallMotionIntegrationTest extends TestCase{
	/** @return iterable<string, array{string, ?string}> */
	public static function scenarios() : iterable{
		yield "ordinary fall" => ["normal", null];
		yield "reset in clear air" => ["reset", NoFallMotionCheck::NAME];
		yield "B enabled without A" => ["only B", NoFallMotionCheck::NAME];
		yield "A enabled without B" => ["only A", null];
		yield "one violation when both match" => ["both", NoFallCheck::NAME];
		yield "no damage event" => ["unobserved", NoFallMotionCheck::NAME];
		foreach(["cancelled", "slow falling", "impulse", "floor update", "unsupported", "correction"] as $case){
			yield $case => [$case, null];
		}
	}

	#[DataProvider("scenarios")]
	public function testDelayedBurst(string $case, ?string $expected) : void{
		$world = $this->createStub(WorldView::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturn(new BlockState(0));
		$floor = new AxisAlignedBB(0, 63, 0, 1, 64, 1);
		$world->method("getBlockCollisionBoxes")->willReturnCallback(static fn(AxisAlignedBB $box) => $case !== "unsupported" && $box->intersectsWith($floor) ? [$floor] : []);
		$feet = new Position(0.5, 72.0, 0.5, $world);
		$player = $this->createStub(PlayerView::class);
		$player->method("allowsFallObservation")->willReturn(true);
		$player->method("getSize")->willReturn(new Size(1.8, 0.6));
		$player->method("getPosition")->willReturnCallback(static fn() => clone $feet);
		$player->method("getOffsetPosition")->willReturnCallback(static fn(Vector3 $position) => $position->add(0, 1.62, 0));
		$player->method("isOnGround")->willReturnCallback(static fn() => $feet->y === 64.0);

		$latency = new LatencyTracker();
		$queue = $latency->getTransactions();
		$queue->changes()->setBlock(0, 63, 0, 0, 1);
		if($case === "slow falling"){
			$queue->changes()->effects[EffectIds::SLOW_FALLING] = ["amplifier" => 0, "expires" => null];
		}
		$id = 0;
		$latency->probe(static function(int $timestamp) use (&$id) : bool{
			$id = $timestamp;
			return true;
		}, 0);
		self::assertTrue($latency->acknowledge($id, 2_000_000_000));
		self::assertSame(2_000_000_000, $latency->getRttNs(2_250_000_000));
		$fall = new FallObservation($case === "only B" ? null : new NoFallCheck(), $case === "only A" ? null : new NoFallMotionCheck());
		$drop = 0.0;
		$impact = null;
		$reports = [];
		for($tick = 0; $tick <= 32; ++$tick){
			$now = 2_250_000_000 + intdiv($tick, 8) * 400_000_000;
			if($tick === 11 && $case !== "normal"){
				$drop = $case === "both" ? 0.15 : 0.0;
				if($case === "impulse"){
					$fall->exempt($now + 50_000_000);
				}elseif($case === "correction"){
					$queue->changes()->correction = clone $feet;
				}elseif($case === "floor update"){
					$queue->changes()->setBlock(0, 63, 0, 0, 0);
				}
			}
			$y = max(64.0, $feet->y - $drop);
			$input = new Input($tick, new Vector3(0.5, $y + 1.62, 0.5), 0.0, 0.0, 1, 1, 0.0, 0.0, false, false,
				$y === 64.0 || ($case === "both" && $tick >= 5 && $tick <= 8));
			$result = $fall->input($player, $latency, $input, $now, true);
			if($result !== null){
				$reports[$tick] = $result[0];
			}
			$feet->y = $y;
			if($impact === null && $y === 64.0){
				$impact = $tick;
				if($case !== "unobserved"){
					$fall->damage($player, 5.0, $case === "cancelled");
				}
			}
			$drop = ($drop + 0.08) * 0.98;
		}
		self::assertNotNull($impact);
		self::assertSame($expected === null ? [] : [$impact + 2 => $expected], $reports);
	}
}
