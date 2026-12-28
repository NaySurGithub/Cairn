<?php

declare(strict_types=1);

namespace cairn\tests\core\network;

use cairn\core\CairnConfig;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\altay\SessionManager;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\world\Position;

final class LatencyTrackerTest extends TestCase{
	private SimulatedConnection $connection;

	protected function setUp() : void{
		$this->connection = new SimulatedConnection(new SimulatedPlayer("Tester"));
	}

	private function send(LatencyTracker $latency, int $nowNs) : int{
		$latency->probe($this->connection->sendProbe(...), $nowNs);
		return $this->connection->probeId ?? throw new \LogicException();
	}

	/** @return iterable<string, array{int}> */
	public static function scales() : iterable{
		yield "PS5" => [1_000];
		yield "nanoseconds" => [1_000_000];
		yield "direct echo" => [1];
	}

	#[DataProvider("scales")]
	public function testMatchingScaleAndReplay(int $scale) : void{
		$latency = new LatencyTracker();
		$id = $this->send($latency, 0);
		self::assertFalse($latency->acknowledge($id * $scale + 1, 1000));
		self::assertTrue($latency->acknowledge($id * $scale, 2_000_000_000));
		self::assertFalse($latency->acknowledge($id * $scale, 2_100_000_000));
		self::assertSame(2_000_000_000, $latency->getRttNs(2_200_000_000));
		$second = $this->send($latency, 2_500_000_000);
		self::assertFalse($latency->acknowledge($second * ($scale === 1 ? 1000 : 1), 3_000_000_000));
		self::assertTrue($latency->acknowledge($second * $scale, 4_500_000_000));
		self::assertSame(0, $latency->getJitterNs(4_500_000_000));
		self::assertNull($latency->getRttNs(12_500_000_000));
	}

	public function testSimultaneousJoinsSpreadTransactionsWithoutDelayingConfirmation() : void{
		$manager = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$second = new SimulatedConnection(new SimulatedPlayer("Second"));
		$a = $manager->add($this->connection->getPlayer())->getLatency();
		$b = $manager->add($second->getPlayer())->getLatency();
		$a->probe($this->connection->sendProbe(...), 0);
		$b->probe($second->sendProbe(...), 0);
		$a->getTransactions()->changes()->gameMode = 0;
		$b->getTransactions()->changes()->gameMode = 1;
		for($tick = 1; $tick <= 8; ++$tick){
			$now = $tick * 50_000_000 - 2_000_000;
			foreach([$now, $now + 2_000_000] as $time){
				$a->probe($this->connection->sendProbe(...), $time);
				$b->probe($second->sendProbe(...), $time);
			}
			self::assertSame(2 + $tick, $this->connection->probes + $second->probes);
			$a->getTransactions()->changes()->gameMode = 0;
			$b->getTransactions()->changes()->gameMode = 1;
		}
		self::assertSame(5, $this->connection->probes);
		self::assertSame(5, $second->probes);
		self::assertTrue($a->acknowledge($this->connection->probeId ?? 0, 2_348_000_000));
		self::assertTrue($b->acknowledge($second->probeId ?? 0, 2_400_000_000));
		self::assertSame(0, $a->getTransactions()->getConfirmed()->getGameMode());
		self::assertSame(1, $b->getTransactions()->getConfirmed()->getGameMode());
		self::assertSame(2_000_000_000, $a->getRttNs(2_400_000_000));
		self::assertSame(2_000_000_000, $b->getRttNs(2_400_000_000));
	}

	public function testSchedulerSkewDoesNotMergeProbeGroupsOrAccumulate() : void{
		$a = new LatencyTracker(true);
		$b = new LatencyTracker(false);
		self::assertNotNull($a->beginProbe(0));
		self::assertNotNull($b->beginProbe(0));
		for($tick = 1; $tick <= 40; ++$tick){
			$now = $tick * 50_000_000 + ($tick % 4 < 2 ? 2_000_000 : -2_000_000);
			foreach([$a, $b] as $i => $tracker){
				$tracker->getTransactions()->changes()->gameMode = 0;
				$id = $tracker->beginProbe($now, scheduled: true);
				self::assertSame(($tick + $i) % 2 === 1, $id !== null);
				if($id !== null){
					self::assertTrue($tracker->acknowledge($id, $now + 1_000_000));
					self::assertSame($now, $tracker->getLastConfirmedSendNs($now + 1_000_000));
				}
			}
		}
		$b->getTransactions()->changes()->gameMode = 0;
		self::assertNotNull($b->beginProbe(2_097_000_000, scheduled: true));
		$b->getTransactions()->changes()->gameMode = 0;
		self::assertNull($b->beginProbe(2_192_000_000, scheduled: true));
		self::assertNull($b->beginProbe(2_197_000_000));
		self::assertNotNull($b->beginProbe(2_202_000_000));
	}

	public function testDiscardedProbeCannotConfirmItsBatch() : void{
		$latency = new LatencyTracker();
		$queue = $latency->getTransactions();
		$queue->changes()->gameMode = 1;
		$id = $latency->beginProbe(0);
		self::assertNotNull($id);
		$latency->discardProbe($id);
		self::assertFalse($latency->acknowledge($id, 10_000_000));
		self::assertNull($queue->getConfirmed()->getGameMode());
		$next = $latency->beginProbe(500_000_000);
		self::assertNotNull($next);
		self::assertTrue($latency->acknowledge($next, 2_500_000_000));
		self::assertSame(1, $queue->getConfirmed()->getGameMode());
	}

	public function testOutOfOrderExpiredAndFailedProbes() : void{
		$latency = new LatencyTracker();
		$first = $this->send($latency, 0);
		$latency->probe($this->connection->sendProbe(...), 499_999_999);
		self::assertSame(1, $this->connection->probes);
		$second = $this->send($latency, 500_000_000);
		self::assertTrue($latency->acknowledge($second, 600_000_000));
		self::assertFalse($latency->acknowledge($first, 650_000_000));
		self::assertSame(500_000_000, $latency->getLastConfirmedSendNs(650_000_000));
		$third = $this->send($latency, 1_000_000_000);
		self::assertFalse($latency->acknowledge($third, 9_000_000_000));
		self::assertNull($latency->getRttNs(9_000_000_000));
		$this->connection->canSend = false;
		$this->send($latency, 10_000_000_000);
		self::assertFalse($latency->hasPending());
	}

	public function testJitterIsBoundedAndExpires() : void{
		$latency = new LatencyTracker();
		self::assertTrue($latency->acknowledge($this->send($latency, 0), 50_000_000));
		$id = $this->send($latency, 500_000_000);
		self::assertTrue($latency->acknowledge($id, 6_500_000_000));
		self::assertSame(250_000_000, $latency->getJitterAllowanceNs(6_500_000_000));
		self::assertSame(0, $latency->getJitterAllowanceNs(15_000_000_000));
	}

	public function testSlowOrMissingRepliesNeverDisableChecks() : void{
		foreach([true, false] as $reply){
			$manager = new SessionManager(CairnConfig::fromArray(Environment::settings()));
			$player = $this->connection->getPlayer();
			$session = $manager->add($player);
			$latency = $session->getLatency();
			$pending = [];
			$reports = 0;
			for($i = 0; $i < 1200; ++$i){
				$nowNs = $i * 25_000_000;
				if($i % 20 === 0){
					$pending[$i + 80] = $this->send($latency, $nowNs);
				}
				if($reply && isset($pending[$i])){
					self::assertTrue($latency->acknowledge($pending[$i] * 1000, $nowNs));
				}
				if($i % 80 === 0){
					$session->reset(AltayPlayer::position($player->getPosition()), $nowNs);
				}
				if($session->recordInput(0, $nowNs)){
					++$reports;
				}
			}
			self::assertSame($reply ? 2_000_000_000 : null, $latency->getRttNs(30_000_000_000));
			self::assertGreaterThan(0, $reports);
		}
	}

	public function testPositionAtProbeDoesNotCrossTeleports() : void{
		$manager = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$player = $this->connection->getPlayer();
		$session = $manager->add($player);
		$latency = $session->getLatency();
		$position = $player->getPosition();
		$session->reset(AltayPlayer::position($position), 0);
		$id = $this->send($latency, 1);
		for($tick = 1; $tick <= 40; ++$tick){
			$next = new Position($tick, 64, 0, null);
			$session->recordMovement(AltayPlayer::position($position), AltayPlayer::position($next), $tick * 50_000_000, true);
			$position = $next;
		}
		self::assertTrue($latency->acknowledge($id * 1000, 2_000_000_001));
		self::assertEquals(0, $session->getPositionAtLastAcknowledgedProbe(2_000_000_001)?->x);
		$nextId = $this->send($latency, 2_100_000_000);
		$session->reset(AltayPlayer::position($position), 2_200_000_000);
		self::assertTrue($latency->acknowledge($nextId * 1000, 2_300_000_000));
		self::assertNull($session->getPositionAtLastAcknowledgedProbe(2_300_000_000));
	}

	public function testAltayDecodeAndReceive() : void{
		$plugin = Environment::enable(Environment::settings());
		try{
			(new PlayerJoinEvent($this->connection->getPlayer(), ""))->call();
			(new DataPacketReceiveEvent($this->connection, new SimulatedInput(10)))->call();
			$id = $this->connection->probeId;
			self::assertNotNull($id);
			$decode = new DataPacketDecodeEvent($this->connection, NetworkStackLatencyPacket::NETWORK_ID, "");
			$decode->cancel();
			$decode->call();
			self::assertFalse($decode->isCancelled());
			$foreign = new DataPacketReceiveEvent($this->connection, NetworkStackLatencyPacket::response(123));
			$foreign->call();
			self::assertFalse($foreign->isCancelled());
			$reply = new DataPacketReceiveEvent($this->connection, NetworkStackLatencyPacket::request($id * 1000));
			$reply->call();
			self::assertTrue($reply->isCancelled());
			$duplicate = new DataPacketReceiveEvent($this->connection, NetworkStackLatencyPacket::response($id * 1000));
			$duplicate->call();
			self::assertFalse($duplicate->isCancelled());
		}finally{
			Environment::disable($plugin);
		}
	}
}
