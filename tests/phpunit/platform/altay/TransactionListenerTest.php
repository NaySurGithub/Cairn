<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\core\CairnConfig;
use cairn\core\PlayerSession;
use cairn\core\Profiler;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\TransactionListener;
use cairn\platform\altay\TransactionTask;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\Attribute;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerLoginEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\MobEffectPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MoveActorDeltaPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\SetPlayerGameTypePacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\entity\UpdateAttribute;
use pocketmine\network\mcpe\protocol\types\UpdateSubChunkBlocksPacketEntry;
use pocketmine\network\mcpe\protocol\UpdateAttributesPacket;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\network\mcpe\protocol\UpdateSubChunkBlocksPacket;
use function hrtime;

final class TransactionListenerTest extends TestCase{
	private TransactionListener $listener;
	private TransactionTask $task;
	private SessionManager $sessions;
	private PlayerSession $session;
	private SimulatedConnection $connection;

	protected function setUp() : void{
		$this->sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$profiler = new Profiler(false);
		$this->task = new TransactionTask($this->sessions, $profiler);
		$this->listener = new TransactionListener($this->sessions, $this->task, $profiler);
		$player = new SimulatedPlayer("Tester");
		$this->session = $this->sessions->add($player);
		$this->connection = new SimulatedConnection($player);
	}

	public function testSingleProbeForCombinedChanges() : void{
		$id = $this->connection->getPlayer()->getId();
		$motion = new Vector3(0.2, 0.4, 0);
		$teleport = new Vector3(2, 66, 1);
		$packet = SetActorMotionPacket::create($id, $motion, 0);
		$this->listener->onSend(new DataPacketSendEvent([$this->connection], [
			$packet,
			MovePlayerPacket::create($id, $teleport, 0, 0, 0, MovePlayerPacket::MODE_TELEPORT, true, 0, 0, 0, 0),
			MobEffectPacket::add($id, false, 1, 2, true, 100, 0, false),
			UpdateAttributesPacket::create($id, [new UpdateAttribute(Attribute::MOVEMENT_SPEED, 0, 10, 0.25, 0, 10, 0.1, [])], 0),
			SetPlayerGameTypePacket::create(1),
			UpdateBlockPacket::create(new BlockPosition(2, 64, 0), 15, 2, 0),
			UpdateBlockPacket::create(new BlockPosition(2, 64, 0), 0, 2, 0),
			UpdateBlockPacket::create(new BlockPosition(500, 64, 0), 77, 2, 0),
			UpdateSubChunkBlocksPacket::create(new BlockPosition(0, 64, 0), [], [
				UpdateSubChunkBlocksPacketEntry::simple(new BlockPosition(2, 64, 0), 28)
			]),
			MoveActorAbsolutePacket::create(50001, new Vector3(3, 64, 1), 0, 0, 0, 0)
		]));
		$packet->motion = new Vector3(0, 0, 0);
		$queue = $this->session->getTransactions();
		self::assertSame(0, $this->connection->probes);
		self::assertSame(1, $queue->getPendingCount());
		$this->task->onRun();
		self::assertSame(1, $this->connection->probes);
		self::assertNull($queue->getConfirmed()->getMotion());
		$probe = $this->connection->probeId ?? throw new \LogicException();
		$now = hrtime(true) + 2_000_000_000;
		self::assertTrue($this->session->getLatency()->acknowledge($probe * 1000, $now));
		$state = $queue->getConfirmed();
		self::assertEquals($motion, $state->getMotion());
		self::assertEquals($teleport, $state->getCorrection());
		self::assertSame(2, $state->getEffectAmplifier(1, $now));
		self::assertNull($state->getEffectAmplifier(1, $now + 5_000_000_000));
		self::assertSame(0.25, $state->getAttribute(Attribute::MOVEMENT_SPEED));
		self::assertSame(1, $state->getGameMode());
		self::assertSame(0, $state->getBlockRuntimeId(2, 64, 0));
		self::assertSame(28, $state->getBlockRuntimeId(2, 64, 0, 1));
		self::assertNull($state->getBlockRuntimeId(500, 64, 0));
		self::assertEquals(3, $state->getActorPosition(50001)?->x);
		self::assertSame(0, $queue->getPendingCount());
	}

	public function testOwnCorrectionAndViewerMovementInOneBroadcast() : void{
		$viewer = new SimulatedPlayer("Viewer");
		$observer = $this->sessions->add($viewer);
		$connection = new SimulatedConnection($viewer);
		$unknown = new SimulatedConnection(new SimulatedPlayer("Unknown"));
		$id = $this->session->actorId;
		$position = new Vector3(2, 65, 3);
		$move = MoveActorAbsolutePacket::create($id, clone $position, 0, 0, 0, 0);
		$this->listener->onSend(new DataPacketSendEvent([$connection, $unknown, $this->connection], [$move]));
		$move->position->x = 50;
		$this->task->onRun();
		self::assertSame(0, $unknown->probes);
		$now = hrtime(true) + 2_000_000_000;
		self::assertTrue($observer->getLatency()->acknowledge($connection->probeId ?? throw new \LogicException(), $now));
		self::assertEquals($position, $observer->getTransactions()->getConfirmed()->getActorPosition($id));
		self::assertNull($observer->getTransactions()->getConfirmed()->getCorrection());
		self::assertNull($this->session->getTransactions()->getConfirmed()->getCorrection());
		self::assertTrue($this->session->getLatency()->acknowledge($this->connection->probeId ?? throw new \LogicException(), $now));
		self::assertEquals($position, $this->session->getTransactions()->getConfirmed()->getCorrection());
	}

	public function testBroadcastIsolationDeltaAndRemoval() : void{
		$other = new SimulatedPlayer("Other");
		$otherSession = $this->sessions->add($other);
		$second = new SimulatedConnection($other);
		$latency = $this->session->getLatency();
		$this->listener->onSend(new DataPacketSendEvent([$this->connection, $second], [
			SetActorMotionPacket::create($other->getId(), new Vector3(0, 1, 0), 0),
			MoveActorAbsolutePacket::create(50001, new Vector3(1, 64, 2), 0, 0, 0, 0),
			MoveActorDeltaPacket::create(50001, 4, null, null, null, null, null, true, false, false, false, 0)
		]));
		$this->task->onRun();
		$firstId = $this->connection->probeId ?? throw new \LogicException();
		$secondId = $second->probeId ?? throw new \LogicException();
		$now = hrtime(true);
		self::assertTrue($latency->acknowledge($firstId, $now + 1));
		$state = $this->session->getTransactions()->getConfirmed();
		self::assertEquals(new Vector3(4, 64, 2), $state->getActorPosition(50001));
		self::assertNull($state->getMotion());
		self::assertNull($otherSession->getTransactions()->getConfirmed()->getActorPosition(50001));
		self::assertTrue($otherSession->getLatency()->acknowledge($secondId, $now + 1));
		self::assertNotNull($otherSession->getTransactions()->getConfirmed()->getMotion());

		$this->listener->onSend(new DataPacketSendEvent([$this->connection], [RemoveActorPacket::create(50001)]));
		$latency->probe($this->connection->sendProbe(...), $now + 200_000_000);
		$removalId = $this->connection->probeId ?? throw new \LogicException();
		self::assertNotNull($state->getActorPosition(50001));
		self::assertTrue($latency->acknowledge($removalId, $now + 300_000_000));
		self::assertNull($state->getActorPosition(50001));
	}

	public function testInitialStateWaitsForJoin() : void{
		$plugin = Environment::enable(Environment::settings());
		try{
			$player = $this->connection->getPlayer();
			(new PlayerLoginEvent($player, ""))->call();
			$packet = new StartGamePacket();
			$packet->actorRuntimeId = $packet->actorUniqueId = $player->getId();
			$packet->playerGamemode = 1;
			(new DataPacketSendEvent([$this->connection], [$packet]))->call();
			$plugin->getScheduler()->mainThreadHeartbeat(1);
			self::assertSame(0, $this->connection->probes);
			(new PlayerJoinEvent($player, ""))->call();
			$plugin->getScheduler()->mainThreadHeartbeat(2);
			self::assertSame(1, $this->connection->probes);
			$id = $this->connection->probeId ?? throw new \LogicException();
			$reply = new DataPacketReceiveEvent($this->connection, NetworkStackLatencyPacket::response($id * 1000));
			$reply->call();
			self::assertTrue($reply->isCancelled());
		}finally{
			Environment::disable($plugin);
		}
	}

	public function testEffectRemovalWaitsForItsOwnReply() : void{
		$id = $this->connection->getPlayer()->getId();
		$latency = $this->session->getLatency();
		$this->listener->onSend(new DataPacketSendEvent([$this->connection], [
			MobEffectPacket::add($id, false, 1, 2, true, -1, 0, false)
		]));
		$latency->probe($this->connection->sendProbe(...), 0);
		$first = $this->connection->probeId ?? throw new \LogicException();
		$this->listener->onSend(new DataPacketSendEvent([$this->connection], [MobEffectPacket::remove($id, 1, 1)]));
		$latency->probe($this->connection->sendProbe(...), 100_000_000);
		$second = $this->connection->probeId ?? throw new \LogicException();
		$state = $latency->getTransactions()->getConfirmed();
		self::assertTrue($latency->acknowledge($first, 2_000_000_000));
		self::assertSame(2, $state->getEffectAmplifier(1, PHP_INT_MAX));
		self::assertTrue($latency->acknowledge($second, 2_100_000_000));
		self::assertNull($state->getEffectAmplifier(1, 2_100_000_000));
	}

	public function testScheduledDispatchSkipsCancelledPackets() : void{
		$plugin = Environment::enable(Environment::settings());
		try{
			(new PlayerJoinEvent($this->connection->getPlayer(), ""))->call();
			$event = new DataPacketSendEvent([$this->connection], [SetPlayerGameTypePacket::create(1)]);
			$event->cancel();
			$event->call();
			$plugin->getScheduler()->mainThreadHeartbeat(1);
			self::assertSame(0, $this->connection->probes);
			(new DataPacketSendEvent([$this->connection], [SetPlayerGameTypePacket::create(0)]))->call();
			$plugin->getScheduler()->mainThreadHeartbeat(2);
			$id = $this->connection->probeId ?? throw new \LogicException();
			$reply = new DataPacketReceiveEvent($this->connection, NetworkStackLatencyPacket::response($id * 1_000_000));
			$reply->call();
			self::assertTrue($reply->isCancelled());
			$plugin->getScheduler()->mainThreadHeartbeat(3);
			self::assertSame(1, $this->connection->probes);
		}finally{
			Environment::disable($plugin);
		}
	}

	public function testQuitDropsUnsentChanges() : void{
		$this->listener->onSend(new DataPacketSendEvent([$this->connection], [SetPlayerGameTypePacket::create(1)]));
		$this->sessions->remove($this->connection->getPlayer());
		$this->task->onRun();
		self::assertSame(0, $this->connection->probes);
	}
}
