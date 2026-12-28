<?php

declare(strict_types=1);

namespace cairn\tests\core\network;

use cairn\core\network\LatencyTracker;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;

final class TransactionQueueTest extends TestCase{
	private SimulatedConnection $connection;
	private LatencyTracker $latency;

	protected function setUp() : void{
		$this->connection = new SimulatedConnection(new SimulatedPlayer("Tester"));
		$this->latency = new LatencyTracker();
	}

	private function probe(int $nowNs) : int{
		$count = $this->connection->probes;
		$this->latency->probe($this->connection->sendProbe(...), $nowNs);
		self::assertSame($count + 1, $this->connection->probes);
		return $this->connection->probeId ?? throw new \LogicException();
	}

	public function testBoundsAcrossBatchedRepliesAndWindowChanges() : void{
		$queue = $this->latency->getTransactions();
		$far = new Vector3(0, 64, 5);
		$queue->recordActor(1, $far);
		self::assertTrue($this->latency->acknowledge($this->probe(0), 1));
		for($i = 1; $i <= 4; ++$i){
			$queue->recordActor(1, $far);
			$this->probe($i * 100_000_000);
		}
		$bounds = $queue->getActorBounds(1, 450_000_000) ?? throw new \LogicException();
		$bounds->minZ = -100;
		self::assertSame(5.0, $queue->getActorBounds(1, 460_000_000)?->minZ);
		$queue->recordActor(1, new Vector3(0, 64, 2));
		$queue->recordActor(1, $far);
		self::assertTrue($this->latency->acknowledge($this->probe(500_000_000), 600_000_000));
		for($i = 7; $i <= 10; ++$i){
			$queue->recordActor(1, $far);
			$this->probe($i * 100_000_000);
		}
		self::assertSame(2.0, $queue->getActorBounds(1, 1_000_000_000, 750_000_000)?->minZ);
		self::assertSame(5.0, $queue->getActorBounds(1, 1_000_000_000, 250_000_000)?->minZ);
		$queue->recordActor(1, new Vector3(0, 64, 1));
		self::assertSame(1.0, $queue->getActorBounds(1, 1_000_000_000)?->minZ);
		$queue->reset(false);
		self::assertNull($queue->getActorBounds(1, 1_000_000_000));
	}

	public function testMovingBoundsMatchFullHistoryAcrossGroupedReplies() : void{
		$queue = $this->latency->getTransactions();
		$batches = $replies = [];
		for($tick = 1; $tick <= 94; ++$tick){
			$now = $tick * 100_000_000;
			$batch = $batches[$tick] = $queue->changes();
			if($tick % 4 !== 0){
				$queue->recordActor(1, new Vector3($tick, 64, $tick % 7));
				$queue->recordActor(1, new Vector3($tick + 0.5, 65, $tick % 5));
			}
			$queue->recordActor(7, new Vector3(-$tick, 62, 1));
			if($tick === 29){
				$batch->invalidateActor(1);
			}
			if($tick === 51){
				$batch->correction = new Vector3(1, 2, 3);
			}
			$replies[$tick] = $this->probe($now);
			if($tick <= 20 || $tick % 3 !== 0){
				continue;
			}
			$confirmed = $tick - 20;
			self::assertTrue($this->latency->acknowledge($replies[$confirmed], $now));
			foreach([$tick < 60 ? 1 : 7, $tick < 60 ? 7 : 1] as $index => $id){
				if($index === 1 && $tick % 15 !== 0){
					continue;
				}
				$point = $queue->getConfirmed()->getActorPosition($id);
				self::assertNotNull($point);
				foreach([1_000_000_000, 250_000_000, 0, 750_000_000] as $window){
					$expected = new AxisAlignedBB($point->x, $point->y, $point->z, $point->x, $point->y, $point->z);
					foreach($batches as $sent => $change){
						if(($sent > $confirmed || $now - $change->acknowledgedNs <= $window) && !$change->includeActor($id, $expected)){
							$expected = null;
							break;
						}
					}
					self::assertEquals($expected, $queue->getActorBounds($id, $now, $window), "tick $tick, actor $id, window $window");
				}
			}
		}
	}

	public function testIntermediateActorPositionsSurviveBurstsAndResets() : void{
		$queue = $this->latency->getTransactions();
		$start = new Vector3(0, 64, 2);
		$queue->recordActor(1, $start);
		self::assertTrue($this->latency->acknowledge($this->probe(0), 1));
		$batch = $queue->changes();
		$expected = [];
		$last = $start;
		foreach([5, 1, 7, 3] as $z){
			$expected[] = $last;
			$last = new Vector3(0, 64, $z);
			$queue->recordActor(1, $last);
			$queue->recordActor(1, clone $last);
			$queue->recordActor(2, new Vector3(0, 64, 100 + $z));
			self::assertEquals($expected, $batch->getPreviousPositions(1));
		}
		$bounds = $queue->getActorBounds(1, 2) ?? throw new \LogicException();
		self::assertSame(1.0, $bounds->minZ);
		self::assertSame(7.0, $bounds->maxZ);
		$batch->gameMode = 0;
		$queue->reset(false);
		self::assertSame([], $batch->getPreviousPositions(1));
		self::assertSame(0, $queue->changes()->gameMode);
	}

	public function testConsecutiveBatchesKeepExactActorSamples() : void{
		$queue = $this->latency->getTransactions();
		$start = new Vector3(1, 64, 0);
		$end = new Vector3(2, 64, 0);
		$queue->recordActor(1000, $start);
		$queue->recordActor(2000, $start);
		$queue->seal(0);

		$queue->recordActor(1000, $end);
		$queue->recordActor(2000, $end);
		$current = $queue->changes();
		$queue->seal(100_000_000);
		$queue->acknowledge(0, 100_000_001);
		$queue->expire(1_100_000_002);
		self::assertSame([$start], $current->getPreviousPositions(1000));
		self::assertSame([$start], $current->getPreviousPositions(2000));

		$queue->recordActor(1000, clone $end);
		$queue->recordActor(2000, $start);
		$partial = $queue->changes();
		$queue->seal(1_100_000_003);
		self::assertSame([], $partial->getPreviousPositions(1000));
		self::assertSame([$end], $partial->getPreviousPositions(2000));
	}

	public function testHistoryExpiresFromReplyTimeForAllCoveredBatches() : void{
		$queue = $this->latency->getTransactions();
		$queue->changes()->setBlock(1, 64, 0, 0, 1);
		$this->probe(0);
		$queue->changes()->setBlock(2, 64, 0, 0, 2);
		$probe = $this->probe(100_000_000);
		$queue->changes()->setBlock(3, 64, 0, 0, 3);
		$this->probe(200_000_000);
		self::assertTrue($this->latency->acknowledge($probe, 2_100_000_000));
		$queue->expire(3_100_000_000);
		foreach([1, 2] as $x){
			self::assertTrue($queue->hasUnsettledBlock($x, 64, 0, 3_100_000_000, 1_000_000_000));
		}
		$queue->expire(3_100_000_001);
		foreach([1, 2] as $x){
			self::assertFalse($queue->hasUnsettledBlock($x, 64, 0, 3_100_000_001, 2_000_000_000));
		}
		self::assertTrue($queue->hasUnsettledBlock(3, 64, 0, 3_100_000_001));
		self::assertSame(1, $queue->getPendingCount());
	}

	public function testPromotionPreservesIntermediateMovesAndInvalidation() : void{
		$queue = $this->latency->getTransactions();
		$path = [];
		for($x = 0; $x < 5; ++$x){
			$path[] = $point = new Vector3($x, 64, 0);
			$queue->recordActor(1, $point);
		}
		$queue->recordActor(2, $point);
		$queue->recordActor(2, null);
		self::assertFalse($queue->hasUnsettledPlayerState());
		self::assertFalse($queue->hasUnsettledFallState());
		self::assertFalse($queue->hasUnsettledSection("0:4:0", 0));
		$batch = $queue->changes();
		$batch->motion = new Vector3(0, 0.4, 0);
		self::assertSame($batch, $queue->changes());
		self::assertFalse($batch->isActorHistoryValid(2));
		$queue->recordActor(1, new Vector3(5, 64, 0));
		self::assertSame($path, $batch->getPreviousPositions(1));
		self::assertTrue($queue->hasUnsettledFallState());
		$queue->seal(1);
		$queue->acknowledge(1, 2_000_000_001);
		self::assertEquals(new Vector3(5, 64, 0), $queue->getConfirmed()->getActorPosition(1));
		self::assertNull($queue->getConfirmed()->getActorPosition(2));
	}

	public function testActorBatchCanGainTerrainAndPlayerChangesBeforeSeal() : void{
		$queue = $this->latency->getTransactions();
		$queue->recordActor(1, new Vector3(1, 2, 3));
		$queue->terrainChanges()->setBlock(5, 64, 2, 0, 7);
		$queue->changes()->gameMode = 1;
		$last = new Vector3(2, 2, 3);
		$queue->recordActor(1, $last);
		$id = $this->probe(0);
		self::assertTrue($queue->hasUnsettledPlayerState());
		self::assertTrue($queue->hasUnsettledBlock(5, 64, 2, 1));
		self::assertTrue($this->latency->acknowledge($id, 2_000_000_000));
		$state = $queue->getConfirmed();
		self::assertEquals($last, $state->getActorPosition(1));
		self::assertSame(1, $state->getGameMode());
		self::assertSame(7, $state->getBlockRuntimeId(5, 64, 2));
	}

	public function testTerrainIndexAcrossMixedBatchesAndResets() : void{
		$queue = $this->latency->getTransactions();
		$queue->recordActor(1, new Vector3(1, 2, 3));
		$this->probe(0);
		$queue->changes()->setSection(1, 4, 0, null);
		$queue->changes()->setBlock(1, 64, 0, 1, 2);
		$this->probe(100_000_000);
		$queue->recordActor(1, new Vector3(1, 3, 3));
		$id = $this->probe(200_000_000);
		self::assertTrue($queue->hasUnsettledSection("1:4:0", 2_000_000_000));
		self::assertTrue($queue->hasUnsettledBlock(1, 64, 0, 2_000_000_000));
		self::assertTrue($this->latency->acknowledge($id, 2_200_000_000));
		self::assertTrue($queue->hasUnsettledSection("1:4:0", 2_400_000_000));
		self::assertFalse($queue->hasUnsettledSection("1:4:0", 2_400_000_001));
		self::assertFalse($queue->hasUnsettledBlock(1, 64, 0, 2_400_000_001));
		$queue->changes()->clearBlocks = true;
		$this->probe(2_500_000_000);
		self::assertTrue($queue->hasUnsettledSection("2:4:0", 2_500_000_000));
		$queue->reset(false);
		self::assertFalse($queue->hasUnsettledSection("2:4:0", 2_500_000_000));
		self::assertFalse($queue->hasUnsettledBlock(1, 64, 0, 2_500_000_000, 1_000_000_000));
	}

	public function testPlayerMetadataAcrossActorBatchesAndPartialResets() : void{
		$queue = $this->latency->getTransactions();
		$queue->recordActor(1, new Vector3(1, 2, 3));
		$queue->recordPlayerState("riding", false);
		$queue->recordPlayerState("height", 1.8);
		$first = $this->probe(0);
		$queue->recordActor(1, new Vector3(2, 2, 3));
		$second = $this->probe(100_000_000);
		$queue->recordPlayerState("riding", false);
		self::assertFalse($queue->hasChanges());
		$queue->recordPlayerState("riding", true);
		$last = $this->probe(200_000_000);
		self::assertTrue($this->latency->acknowledge($first, 2_000_000_000));
		self::assertFalse($queue->getConfirmed()->playerState("riding"));
		self::assertSame(1.8, $queue->getConfirmed()->playerState("height"));
		self::assertTrue($this->latency->acknowledge($second, 2_100_000_000));
		self::assertEquals(2, $queue->getConfirmed()->getActorPosition(1)?->x);
		$queue->reset(false);
		$queue->recordPlayerState("riding", true);
		self::assertFalse($queue->hasChanges());
		self::assertTrue($this->latency->acknowledge($last, 2_200_000_000));
		self::assertTrue($queue->getConfirmed()->playerState("riding"));
		$queue->recordPlayerState("height", 1.5);
		$this->probe(2_300_000_000);
		$queue->expire(10_300_000_000);
		$queue->recordPlayerState("height", 1.5);
		self::assertTrue($queue->hasChanges());
		$queue->reset(true);
		$queue->recordPlayerState("riding", true);
		self::assertTrue($queue->hasChanges());
	}

	public function testOrderedRepliesAndUnsealedChanges() : void{
		$queue = $this->latency->getTransactions();
		$early = $this->probe(0);
		$queue->changes()->gameMode = 0;
		$first = $this->probe(100_000_000);
		$queue->changes()->gameMode = 1;
		$second = $this->probe(200_000_000);
		$queue->changes()->gameMode = 2;

		self::assertSame(3, $queue->getPendingCount());
		self::assertTrue($this->latency->acknowledge($early * 1000, 2_000_000_000));
		self::assertNull($queue->getConfirmed()->getGameMode());
		self::assertTrue($this->latency->acknowledge($first * 1000, 2_100_000_000));
		self::assertSame(0, $queue->getConfirmed()->getGameMode());
		self::assertTrue($this->latency->acknowledge($second * 1000, 2_200_000_000));
		self::assertSame(1, $queue->getConfirmed()->getGameMode());
		self::assertSame(1, $queue->getPendingCount());
		self::assertTrue($queue->hasChanges());
	}

	public function testLaterReplyCoversEarlierChangesWithoutRollback() : void{
		$queue = $this->latency->getTransactions();
		$queue->changes()->gameMode = 1;
		$queue->changes()->motion = new Vector3(1, 0, 0);
		$first = $this->probe(1);
		$queue->changes()->motion = new Vector3(2, 0, 0);
		$second = $this->probe(100_000_001);
		self::assertTrue($this->latency->acknowledge($second * 1_000_000, 2_000_000_000));
		self::assertFalse($this->latency->acknowledge($first * 1_000_000, 2_100_000_000));
		self::assertSame(0, $queue->getPendingCount());
		self::assertSame(1, $queue->getConfirmed()->getGameMode());
		self::assertEquals(2, $queue->getConfirmed()->getMotion()?->x);
		self::assertSame(100_000_001, $queue->getConfirmed()->getMotionSentNs());
	}

	public function testRejectedProbeNeedsLaterConfirmation() : void{
		$queue = $this->latency->getTransactions();
		$queue->changes()->gameMode = 1;
		$this->connection->canSend = false;
		$failed = $this->probe(0);
		self::assertFalse($this->latency->acknowledge($failed, 1));
		self::assertNull($queue->getConfirmed()->getGameMode());
		$this->connection->canSend = true;
		$id = $this->probe(500_000_000);
		self::assertTrue($this->latency->acknowledge($id, 1_000_000_000));
		self::assertSame(1, $queue->getConfirmed()->getGameMode());
	}

	public function testExpiredReplyClearsStaleStateWithoutWaitingForAnotherProbe() : void{
		$queue = $this->latency->getTransactions();
		$state = $queue->getConfirmed();
		$queue->changes()->gameMode = 0;
		$first = $this->probe(0);
		self::assertTrue($this->latency->acknowledge($first, 1));
		self::assertSame(0, $state->getGameMode());
		$queue->changes()->gameMode = 1;
		$second = $this->probe(100_000_000);
		self::assertFalse($this->latency->acknowledge($second, 8_100_000_000));
		self::assertSame(1, $queue->getExpiredCount());
		self::assertSame(0, $queue->getPendingCount());
		self::assertNull($state->getGameMode());
	}

	public function testLostRepliesStayBoundedAndNeverConfirmExpiredState() : void{
		$queue = $this->latency->getTransactions();
		$queue->changes()->gameMode = 1;
		$first = $this->probe(0);
		for($i = 1; $i <= 500; ++$i){
			$time = $i * 100_000_000;
			$queue->changes()->motion = new Vector3($i, 0, 0);
			$last = $this->probe($time);
			self::assertLessThanOrEqual(80, $queue->getPendingCount());
		}
		self::assertGreaterThan(0, $queue->getExpiredCount());
		self::assertFalse($this->latency->acknowledge($first, 50_000_000_001));
		self::assertTrue($this->latency->acknowledge($last, 50_000_000_002));
		self::assertNull($queue->getConfirmed()->getGameMode());
		self::assertEquals(500, $queue->getConfirmed()->getMotion()?->x);
	}

	public function testResetInvalidatesSpatialUpdatesInFlight() : void{
		$queue = $this->latency->getTransactions();
		$queue->changes()->setBlock(0, 64, 0, 0, 5);
		$queue->changes()->gameMode = 1;
		$queue->recordActor(1, new Vector3(1, 64, 0));
		$first = $this->probe(1);
		$queue->reset(false);
		$queue->changes()->correction = new Vector3(0, 66, 0);
		self::assertTrue($this->latency->acknowledge($first, 100));
		self::assertNull($queue->getConfirmed()->getBlockRuntimeId(0, 64, 0));
		self::assertNull($queue->getConfirmed()->getActorPosition(1));
		self::assertNull($queue->getConfirmed()->getCorrection());
		self::assertSame(1, $queue->getConfirmed()->getGameMode());
		$second = $this->probe(100_000_001);
		$queue->reset(true);
		self::assertTrue($this->latency->acknowledge($second, 200_000_000));
		self::assertNull($queue->getConfirmed()->getCorrection());
		self::assertNull($queue->getConfirmed()->getGameMode());
	}

	public function testDiscardedSpatialBatchesCannotExpirePersistentState() : void{
		$queue = $this->latency->getTransactions();
		$queue->changes()->gameMode = 0;
		$first = $this->probe(0);
		self::assertTrue($this->latency->acknowledge($first, 1));
		$queue->changes()->motion = new Vector3(1, 0, 0);
		$this->probe(100_000_000);
		$queue->changes()->setBlock(0, 64, 0, 0, 1);
		$queue->reset(false);
		self::assertSame(0, $queue->getPendingCount());
		$queue->expire(10_000_000_000);
		self::assertSame(0, $queue->getExpiredCount());
		self::assertSame(0, $queue->getConfirmed()->getGameMode());
	}

	public function testOverflowDoesNotKeepStaleEntries() : void{
		$queue = $this->latency->getTransactions();
		for($i = 0; $i < 300; ++$i){
			$queue->changes()->setBlock($i, 64, 0, 0, $i);
			$queue->recordActor($i, new Vector3($i, 64, 0));
		}
		$id = $this->probe(1);
		self::assertTrue($this->latency->acknowledge($id, 2));
		self::assertNull($queue->getConfirmed()->getBlockRuntimeId(0, 64, 0));
		self::assertSame(299, $queue->getConfirmed()->getBlockRuntimeId(299, 64, 0));
		self::assertNull($queue->getConfirmed()->getActorPosition(0));
		self::assertEquals(299, $queue->getConfirmed()->getActorPosition(299)?->x);
	}
}
