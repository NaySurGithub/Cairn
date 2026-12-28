<?php

declare(strict_types=1);

namespace cairn\tests\core\movement;

use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\JesusCheck;
use cairn\check\movement\MovementChecks;
use cairn\check\movement\NoSlowCheck;
use cairn\check\movement\PhaseCheck;
use cairn\check\movement\SpeedCheck;
use cairn\core\CairnConfig;
use cairn\core\network\LatencyTracker;
use cairn\core\PlayerSession;
use cairn\core\Profiler;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\altay\PacketListener;
use cairn\platform\altay\PlayerListener;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\TransactionListener;
use cairn\platform\altay\TransactionTask;
use cairn\platform\altay\ViolationHandler;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\block\Water;
use pocketmine\event\entity\EntityTeleportEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\types\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\world\Position;
use pocketmine\world\World;
use function hrtime;

final class MovementSetbackTest extends TestCase{
	private SimulatedPlayer $player;
	private SimulatedConnection $connection;
	private PlayerSession $session;
	private MovementChecks $movement;
	private LatencyTracker $latency;
	private ViolationHandler $handler;
	private PacketListener $packets;
	private TransactionListener $transactions;
	private TransactionTask $task;
	private CairnConfig $config;
	private int $start;
	private int $teleports = 0;
	private bool $blocked = false;
	private bool $loaded = true;
	private bool $support = true;
	private Block $block;
	private ?Water $water = null;

	protected function setUp() : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("isChunkLoaded")->willReturnCallback(fn() => $this->loaded);
		$this->block = $this->createStub(Air::class);
		$world->method("getBlockAt")->willReturnCallback(fn(int $x, int $y) =>
			$this->water !== null && $x >= 1 && $y === 63 ? $this->water : $this->block);
		$world->method("getCollisionBlocks")->willReturn([]);
		$world->method("getBlockCollisionBoxes")->willReturnCallback(function(AxisAlignedBB $body) : array{
			if($this->blocked){
				return [$body];
			}
			return $this->support && $body->minY < 64 ? [new AxisAlignedBB(-100, 63, -100, 100, 64, 100)] : [];
		});
		$this->player = new SimulatedPlayer("Tester", $world);
		$this->connection = new SimulatedConnection($this->player);
		$this->config = CairnConfig::fromArray(Environment::settings());
		$sessions = new SessionManager($this->config);
		$this->session = $sessions->add($this->player);
		$this->movement = $this->session->getMovementChecks() ?? throw new \LogicException();
		$this->latency = $this->session->getLatency();
		$this->handler = new ViolationHandler($sessions, $this->createStub(\Logger::class));
		$profiler = new Profiler(false);
		$this->packets = new PacketListener($sessions, $this->handler, $profiler);
		$players = new PlayerListener($sessions, $profiler);
		$this->task = new TransactionTask($sessions, $profiler);
		$this->transactions = new TransactionListener($sessions, $this->task, $profiler);
		$this->player->onTeleport = function(Vector3 $to) use ($players) : bool{
			self::assertInstanceOf(Position::class, $to);
			++$this->teleports;
			$players->onTeleport(new EntityTeleportEvent($this->player, $this->player->getPosition(), $to));
			$this->transactions->onSend(new DataPacketSendEvent([$this->connection], [
				MovePlayerPacket::create($this->player->getId(), $this->player->getOffsetPosition($to), 0, 0, 0,
					MovePlayerPacket::MODE_TELEPORT, true, 0, 0, 0, 0)
			]));
			return true;
		};
		$this->start = hrtime(true);
	}

	private function step(int $tick, float $dx, float $dy, bool $ground) : bool{
		$now = $this->start + $tick * 50_000_000;
		$from = $this->player->getPosition();
		$this->player->feet->x += $dx;
		$this->player->feet->y += $dy;
		$this->player->grounded = $ground;
		$this->session->recordMovement(AltayPlayer::position($from), AltayPlayer::position($this->player->getPosition()), $now, $ground);
		$check = $this->movement->recordInput(new AltayPlayer($this->player), $this->latency, $tick, $now);
		if($check === null){
			return false;
		}
		$rules = match($check){
			SpeedCheck::NAME => $this->config->speed,
			FlyCheck::NAME => $this->config->fly,
			JesusCheck::NAME => $this->config->jesus,
			PhaseCheck::NAME => $this->config->phase,
			NoSlowCheck::NAME => $this->config->noSlow,
			AirJumpCheck::NAME => $this->config->airJump
		};
		return $this->handler->handle($this->player, $this->session, $check, $rules, $now);
	}

	/** @return iterable<string, array{float, int}> */
	public static function launches() : iterable{
		foreach([1, 40] as $delay){
			yield "wind charge $delay" => [0.6, $delay];
			yield "wind charge during fall $delay" => [0.42, $delay];
			yield "mace wind burst III $delay" => [2.77, $delay];
			yield "knockback $delay" => [0.4, $delay];
		}
	}

	#[DataProvider("launches")]
	public function testServerLaunchDuringFall(float $velocity, int $delay) : void{
		$this->player->feet->y = 120.0;
		$this->step(0, 0, -0.28, false);
		$this->step(1, 0, -0.36, false);
		$this->transactions->onSend(new DataPacketSendEvent([$this->connection], [
			SetActorMotionPacket::create($this->player->getId(), new Vector3(0.7, $velocity, 0), 0)
		]));
		$this->start = hrtime(true);
		$this->latency->probe($this->connection->sendProbe(...), $this->start);
		$dy = $velocity;
		for($tick = 2; $tick <= 90; ++$tick){
			if($tick === $delay + 1){
				self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->start + $delay * 50_000_000));
			}
			self::assertFalse($this->step($tick, 0.7, $dy, false));
			$dy = ($dy - 0.08) * 0.98;
		}
		self::assertSame([], $this->session->getLevels($this->start + 4_500_000_000));
		self::assertSame(0, $this->teleports);
		for(; $tick < 121; ++$tick){
			$this->step($tick, 0, 0, false);
		}
		self::assertArrayHasKey(FlyCheck::NAME, $this->session->getLevels($this->start + 6_000_000_000));
	}

	public function testSpeedUsesTheLastCleanGroundAndWaitsForTheCoveringAck() : void{
		$this->latency->probe($this->connection->sendProbe(...), $this->start);
		$before = $this->connection->probeId ?? 0;
		self::assertFalse($this->step(0, 0, 0, true));
		self::assertFalse($this->step(1, 0.25, 0, true));
		for($tick = 2; $tick <= 8; ++$tick){
			self::assertFalse($this->step($tick, 0.7, 0, true));
		}
		self::assertSame([SpeedCheck::NAME => 1], $this->session->getLevels($this->start + 400_000_000));
		self::assertTrue($this->step(9, 0.7, 0, true));
		self::assertEquals(0.25, $this->player->destination?->x);
		$this->latency->probe($this->connection->sendProbe(...), $this->start + 500_000_000);
		$after = $this->connection->probeId ?? 0;
		for($tick = 10; $tick < 50; ++$tick){
			if($tick === 40){
				self::assertTrue($this->latency->acknowledge($before, $this->start + 2_000_000_000));
				$this->movement->discardInput();
			}
			self::assertFalse($this->step($tick, 0.7, 0, true));
		}
		self::assertTrue($this->movement->getSetback()->isPending($this->latency, $this->start + 2_450_000_000));
		self::assertSame([SpeedCheck::NAME => 2], $this->session->getLevels($this->start + 2_500_000_000));
		self::assertTrue($this->latency->acknowledge($after, $this->start + 2_500_000_000));
		self::assertTrue($this->movement->getSetback()->acceptsPosition(new Vector3(0.25, 65.62, 0)));
		$this->player->feet->x = 0.25;
		for(; $tick < 70; ++$tick){
			self::assertFalse($this->step($tick, 0.2, 0, true));
		}
		self::assertSame(1, $this->teleports);
		self::assertStringNotContainsString("awaiting ACK", $this->movement->getSetback()->getReport());
		for(; $tick < 73; ++$tick){
			self::assertFalse($this->step($tick, 0.7, 0, true));
		}
		self::assertTrue($this->step(73, 0.7, 0, true));
		self::assertNotNull($this->player->destination);
		self::assertEqualsWithDelta(4.25, $this->player->destination->x, 0.00001);
	}

	public function testFlyReturnsToGroundAtTheFirstViolation() : void{
		self::assertFalse($this->step(0, 0, 0, true));
		self::assertFalse($this->step(1, 0.2, 0, true));
		for($tick = 2; $tick <= 18; ++$tick){
			self::assertSame($tick === 18, $this->step($tick, 0.4, 0, false));
		}
		self::assertEquals(0.2, $this->player->destination?->x);
		self::assertEquals(64, $this->player->destination?->y);
		self::assertSame([FlyCheck::NAME => 1], $this->session->getLevels($this->start + 900_000_000));
	}

	/** @return iterable<string, array{bool, bool}> */
	public static function liquidCrossings() : iterable{
		yield "airborne" => [false, true];
		yield "grounded" => [true, true];
		yield "bank removed" => [false, false];
	}

	#[DataProvider("liquidCrossings")]
	public function testJesusRechecksTheBankOnTheFirstViolation(bool $grounded, bool $support) : void{
		$this->water = $this->createStub(Water::class);
		$this->block = (new \ReflectionClass(Air::class))->newInstanceWithoutConstructor();
		$id = $this->latency->beginProbe($this->start - 2_000_000_000);
		self::assertNotNull($id);
		self::assertTrue($this->latency->acknowledge($id, $this->start));
		self::assertFalse($this->step(0, 0, 0, true));
		$this->support = $support;
		for($tick = 1; $tick <= 19; ++$tick){
			$corrected = $this->step($tick, 0.25, 0, $grounded);
			if($corrected){
				break;
			}
		}
		self::assertSame([JesusCheck::NAME => 1], $this->session->getLevels($this->start + 950_000_000));
		self::assertSame($support, $corrected);
		self::assertSame($support ? 1 : 0, $this->teleports);
		if($support){
			self::assertNotNull($this->player->destination);
			self::assertLessThan(0.7, $this->player->destination->x);
			self::assertEquals(64, $this->player->destination->y);
		}
	}

	public function testAirJumpRollsBackOnlyTheImpulseAndRestoresTheFall() : void{
		$this->player->feet->y = 73;
		self::assertFalse($this->step(0, 0, -0.5, false));
		$this->player->setFallDistance(5.5);
		self::assertFalse($this->step(1, 0.2, -0.6, false));
		$this->player->setFallDistance(5.08);
		self::assertFalse($this->step(2, 0.2, 0.42, false));
		self::assertTrue($this->step(3, 0.2, 0.3332, false));
		self::assertEquals(0.2, $this->player->destination?->x);
		self::assertNotNull($this->player->destination);
		self::assertEqualsWithDelta(71.9, $this->player->destination->y, 0.00001);
		self::assertSame(5.5, $this->player->getFallDistance());
		self::assertSame([AirJumpCheck::NAME => 1], $this->session->getLevels($this->start + 150_000_000));
	}

	public function testMissingAckDoesNotStopCheckingAfterThePlayerReturns() : void{
		$this->step(0, 0, 0, true);
		self::assertTrue($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start));
		self::assertTrue($this->movement->getSetback()->acceptsPosition(new Vector3(0, 65.62, 0)));
		for($tick = 1; $tick <= 13; ++$tick){
			self::assertFalse($this->step($tick, 0.7, 0, true));
		}
		self::assertSame([SpeedCheck::NAME => 2], $this->session->getLevels($this->start + 650_000_000));
		self::assertSame(1, $this->teleports);
	}

	public function testLostAckTimesOutWithoutAnAutomaticRetry() : void{
		self::assertFalse($this->step(0, 0, 0, true));
		self::assertTrue($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start));
		$end = $this->start + LatencyTracker::TIMEOUT_NS;
		$setback = $this->movement->getSetback();
		self::assertTrue($setback->isPending($this->latency, $end - 1));
		self::assertFalse($setback->isPending($this->latency, $end));
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $end + 1));
		self::assertSame(1, $this->teleports);
		self::assertStringContainsString("1 expired", $setback->getReport());
	}

	public function testBlockedUnloadedAndUnsettledDestinationsAreRejected() : void{
		$this->step(0, 0, 0, true);
		$now = $this->start;
		$this->blocked = true;
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $now));
		$this->blocked = false;
		$this->support = false;
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $now += 1_000_000_000));
		$this->support = true;
		$this->loaded = false;
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $now += 1_000_000_000));
		$this->loaded = true;
		$this->block = $this->createStub(Water::class);
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $now += 1_000_000_000));
		$this->block = $this->createStub(Air::class);
		$this->latency->getTransactions()->changes()->setBlock(0, 63, 0, 0, 0);
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $now + 1_000_000_000));
		self::assertSame(0, $this->teleports);
	}

	public function testInvalidLatestPointFallsBackAndRespawnClearsHistory() : void{
		for($tick = 0; $tick < 7; ++$tick){
			$this->step($tick, 0.25, 0, true);
		}
		$this->latency->getTransactions()->changes()->setBlock(2, 63, 0, 0, 0);
		self::assertTrue($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start + 400_000_000));
		self::assertEquals(1.5, $this->player->destination?->x);
		$this->session->reset(AltayPlayer::position($this->player->getPosition()), $this->start + 500_000_000, respawn: true);
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start + 600_000_000));
	}

	public function testWrappedGroundHistorySurvivesATeleport() : void{
		$setback = $this->movement->getSetback();
		$player = new AltayPlayer($this->player);
		for($x = 0; $x < 10; ++$x){
			$this->player->feet->x = $x + 0.5;
			$setback->recordGround($player->getPosition());
		}
		$queue = $this->latency->getTransactions();
		$queue->changes()->setBlock(8, 63, 0, 0, 0);
		$queue->changes()->setBlock(9, 63, 0, 0, 0);
		self::assertTrue($this->movement->correct($player, $this->latency, FlyCheck::NAME, $this->start));
		self::assertSame(7.5, $this->player->destination?->x);
		self::assertTrue($setback->acceptsPosition($player->getOffsetPosition($player->getPosition())));

		$now = $this->start + LatencyTracker::TIMEOUT_NS;
		self::assertFalse($setback->isPending($this->latency, $now));
		self::assertTrue($this->movement->correct($player, $this->latency, FlyCheck::NAME, $now + 1_000_000_000));
		self::assertSame(9.5, $this->player->destination->x);
	}

	private function input(int $tick, Vector3 $eyes) : bool{
		$event = new DataPacketReceiveEvent($this->connection, new SimulatedInput($tick, testPosition: $eyes));
		$this->packets->onReceive($event);
		return $event->isCancelled();
	}

	private function attack() : bool{
		$transaction = UseItemOnEntityTransactionData::new([], 42, UseItemOnEntityTransactionData::ACTION_ATTACK, 0, HandSlot::MAIN_HAND,
			new ItemStackWrapper(0, ItemStack::null()), $this->player->getEyePos(), new Vector3(0, 0, 0));
		$event = new DataPacketReceiveEvent($this->connection, InventoryTransactionPacket::create(0, [], $transaction));
		$this->packets->onReceive($event);
		return $event->isCancelled();
	}

	public function testStalledClockStillDetectsAirJump() : void{
		$this->player->feet->y = 73;
		$this->player->grounded = false;
		foreach([0.0, -0.2, 0.42, 0.3332] as $i => $dy){
			$this->player->feet->y += $dy;
			self::assertSame($i === 3, $this->input(1, $this->player->getOffsetPosition($this->player->getPosition())));
		}
		self::assertSame([AirJumpCheck::NAME => 1], $this->session->getLevels(hrtime(true)));
		self::assertSame(1, $this->teleports);
	}

	public function testStalledClockCannotResetSpeedOrIgnoreCorrection() : void{
		$this->player->feet->y = 63.99;
		for($tick = 0; $tick <= 8; ++$tick){
			$this->player->feet->x = 0.7 * $tick;
			self::assertSame($tick === 8, $this->input(0, $this->player->getOffsetPosition($this->player->getPosition())));
		}
		self::assertSame(1, $this->teleports);
		self::assertEquals(0, $this->player->destination?->x);
		self::assertEquals(64, $this->player->destination?->y);
		self::assertSame(8, $this->session->getIrregularInputs());
		$now = hrtime(true);
		$this->latency->probe($this->connection->sendProbe(...), $now + 200_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $now + 2_200_000_000));
		for($i = 0; $i < 40; ++$i){
			self::assertTrue($this->input(0, new Vector3(6, 65.62, 0)));
		}
		$setback = $this->movement->getSetback();
		self::assertTrue($setback->awaitsPosition());
		self::assertTrue($this->attack());
		$levels = $this->session->getLevels($now);
		foreach([3, 6, 9, 19] as $seconds){
			$time = $now + $seconds * 1_000_000_000;
			$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $time);
			$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $time + 1);
		}
		self::assertSame(4, $this->connection->getResetCount());
		self::assertSame($levels, $this->session->getLevels($now + 19_000_000_000));
		self::assertFalse($this->input(0, new Vector3(0, 65.62, 0)));
		self::assertFalse($setback->awaitsPosition());
		$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $now + 23_000_000_000);
		self::assertSame(4, $this->connection->getResetCount());
		self::assertFalse($this->attack());
		self::assertSame(1, $this->teleports);
	}

	public function testResyncRunsWithoutInputsAfterTheQueueDrains() : void{
		$now = hrtime(true);
		$this->start = $now - 3_000_000_000;
		$this->step(0, 0, 0, true);
		self::assertTrue($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start));
		$this->latency->probe($this->connection->sendProbe(...), $this->start + 100_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->start + 200_000_000));
		self::assertSame(0, $this->session->getTransactions()->getPendingCount());
		$this->player->setFallDistance(3.0);
		$this->player->feet->x = 2.0;
		$this->task->onRun();
		self::assertSame(1, $this->connection->getResetCount());
		self::assertEquals(2.0, $this->connection->resets[0]->x);
		self::assertSame(3.0, $this->player->getFallDistance());
		self::assertTrue($this->input(1, new Vector3(0, 65.62, 0)));
		self::assertFalse($this->input(2, new Vector3(2, 65.62, 0)));
		self::assertFalse($this->movement->getSetback()->awaitsPosition());
		self::assertSame(1, $this->teleports);
		self::assertSame([], $this->session->getLevels(hrtime(true)));
	}

	public function testResendsAdaptToRttAndStopAtRespawn() : void{
		$this->step(0, 0, 0, true);
		self::assertTrue($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start));
		$setback = $this->movement->getSetback();
		$this->latency->probe($this->connection->sendProbe(...), $this->start + 1);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->start + 50_000_001));
		$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $this->start + 499_999_999);
		self::assertSame(0, $this->connection->getResetCount());
		$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $this->start + 500_000_000);
		self::assertSame(1, $this->connection->getResetCount());
		$this->transactions->onSend(new DataPacketSendEvent([$this->connection], [
			MovePlayerPacket::create($this->player->getId(), $this->player->getEyePos(), 0, 0, 0,
				MovePlayerPacket::MODE_RESET, true, 0, null, null, 0)
		]));
		$this->latency->probe($this->connection->sendProbe(...), $this->start + 600_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->start + 2_600_000_000));
		$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $this->start + 3_000_000_000);
		self::assertSame(1, $this->connection->getResetCount());
		$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $this->start + 4_000_000_000);
		self::assertSame(2, $this->connection->getResetCount());
		$this->session->reset(AltayPlayer::position($this->player->getPosition()), $this->start + 5_000_000_000, respawn: true);
		$setback->resync(new AltayPlayer($this->player, $this->connection), $this->latency, $this->start + 15_000_000_000);
		self::assertSame(2, $this->connection->getResetCount());
		self::assertFalse($setback->awaitsPosition());
	}

	public function testIrregularClockAloneDoesNotFlagAndFlyRemainsActive() : void{
		for($i = 0; $i < 40; ++$i){
			$this->player->feet->x += 0.28;
			self::assertFalse($this->input($i % 2, $this->player->getOffsetPosition($this->player->getPosition())));
		}
		self::assertSame([], $this->session->getLevels(hrtime(true)));
		$this->player->grounded = false;
		for($i = 0; $i < 17; ++$i){
			$this->player->feet->y += 0.02;
			self::assertSame($i === 16, $this->input(0, $this->player->getOffsetPosition($this->player->getPosition())));
		}
		self::assertSame([FlyCheck::NAME => 1], $this->session->getLevels(hrtime(true)));
		self::assertSame(1, $this->teleports);
	}

	public function testCancelledTeleportDoesNotLockThePlayer() : void{
		$this->step(0, 0, 0, true);
		$this->player->onTeleport = static fn(Vector3 $to) => false;
		self::assertFalse($this->movement->correct(new AltayPlayer($this->player), $this->latency, FlyCheck::NAME, $this->start));
		self::assertFalse($this->movement->getSetback()->awaitsPosition());
		self::assertFalse($this->movement->getSetback()->isPending($this->latency, $this->start + 1));
	}
}
