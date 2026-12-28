<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\VelocityAxisCheck;
use cairn\check\movement\VelocityChecks;
use cairn\core\CairnConfig;
use cairn\core\network\LatencyTracker;
use cairn\core\Profiler;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\altay\CombatListener;
use cairn\platform\altay\PacketListener;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\TransactionListener;
use cairn\platform\altay\TransactionTask;
use cairn\platform\altay\ViolationHandler;
use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\block\Water;
use pocketmine\entity\Entity;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\world\World;
use function hrtime;
use function max;
use function spl_object_id;

final class VelocityChecksTest extends TestCase{
	private SimulatedPlayer $player;
	private SimulatedConnection $connection;
	private VelocityChecks $checks;
	private LatencyTracker $latency;
	private Block $block;
	private bool $blocked = false;
	private float $wallX = INF;
	private int $sequence = 0;
	private int $now = 1_000_000_000;

	protected function setUp() : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$this->block = $this->createStub(Air::class);
		$world->method("getBlockAt")->willReturnCallback(fn() => $this->block);
		$world->method("getBlockCollisionBoxes")->willReturnCallback(fn(AxisAlignedBB $box) => $this->blocked || $box->maxX > $this->wallX ? [$box] : []);
		$this->player = new SimulatedPlayer("Victim", $world);
		$this->connection = new SimulatedConnection($this->player);
		$this->checks = new VelocityChecks(true, true);
		$this->latency = new LatencyTracker();
	}

	private function send(Vector3 $motion, bool $hit = true) : int{
		if($hit){
			$this->checks->expectHit($this->sequence, $this->now);
		}
		$this->checks->sent($motion, $this->sequence, $this->now);
		$this->latency->getTransactions()->changes()->motion = $motion;
		$this->latency->probe($this->connection->sendProbe(...), $this->now + 1);
		return $this->connection->probeId ?? throw new \LogicException();
	}

	private function ack(int $id) : void{
		self::assertTrue($this->latency->acknowledge($id, $this->now));
		$this->checks->acknowledge($this->latency, $this->sequence);
	}

	/** @return array<string, string> */
	private function move(float $dx, float $dy, bool $steer = false, bool $jump = false, float $dz = 0.0) : array{
		$feet = $this->player->feet->add($dx, $dy, $dz)->round(4);
		$input = new SimulatedInput(++$this->sequence, testPosition: $this->player->getOffsetPosition($feet), moveX: $steer ? 1.0 : 0.0, jump: $jump);
		$result = $this->checks->recordInput(new AltayPlayer($this->player), InputPacket::read($input), $this->latency, $this->sequence, $this->now);
		$this->player->feet = $feet;
		$this->player->grounded = $dy === 0.0;
		return $result;
	}

	/** @return array<string, string> */
	private function hit(float $x, float $y, int $delay = 40, int $offset = 0, bool $steer = false, bool $jump = false, bool $burst = false, ?int $stop = null, float $drag = 0.91) : array{
		$this->player->grounded = true;
		$this->player->feet = new Vector3(434.0, 64.0, 144.0);
		$this->now += 500_000_000;
		$id = $this->send(new Vector3(0.4, 0.4, 0));
		$start = $this->now;
		$flags = [];
		for($tick = 1; $tick <= $delay + 6; ++$tick){
			$this->now = $start + ($burst ? max($delay, $tick) : $tick) * 50_000_000;
			if($tick === $delay){
				$this->ack($id);
			}
			$age = $tick - $delay - $offset;
			if($age > 0){
				$x *= $age === 1 ? $drag : 0.91;
				$y = ($y - 0.08) * 0.98;
			}
			if($this->checks->isTracking()){
				$flags += $this->move($age < 0 || ($stop !== null && $age >= $stop) ? 0 : $x, $age < 0 ? 0 : $y, $steer, $jump && $age === 0);
			}
		}
		self::assertFalse($this->checks->isTracking());
		return $flags;
	}

	/** @return iterable<string, array{int, int, bool}> */
	public static function delays() : iterable{
		yield "50ms" => [1, 0, false];
		yield "input after ACK" => [1, 2, false];
		yield "2000ms" => [40, 0, false];
		yield "2000ms before ACK" => [40, -3, false];
		yield "2000ms after ACK" => [40, 3, false];
		yield "2000ms burst" => [40, -2, true];
	}

	#[DataProvider("delays")]
	public function testLegitimateAndModifiedImpulses(int $delay, int $offset, bool $burst) : void{
		self::assertSame([], $this->hit(0.4, 0.4, $delay, $offset, burst: $burst));
		self::assertStringContainsString("1 measured", $this->checks->getReport());
		foreach([[0, 0.4, VelocityAxisCheck::HORIZONTAL], [0.8, 0.4, VelocityAxisCheck::HORIZONTAL],
			[0.4, 0, VelocityAxisCheck::VERTICAL], [0.4, 0.8, VelocityAxisCheck::VERTICAL]] as [$x, $y, $axis]){
			self::assertSame([$axis], array_keys($this->hit($x, $y, $delay, $offset, burst: $burst)));
		}
		self::assertCount(2, $this->hit(0, 0, $delay, $offset, burst: $burst));
	}

	public function testHorizontalStopAfterNormalLaunch() : void{
		foreach([1, 40] as $delay){
			foreach([1, 2, 3] as $stop){
				$flags = $this->hit(0.4, 0.4, $delay, stop: $stop, drag: 0.546);
				self::assertSame([VelocityAxisCheck::HORIZONTAL], array_keys($flags));
				self::assertStringContainsString("tick +$stop", $flags[VelocityAxisCheck::HORIZONTAL]);
				$measurement = $this->checks->getLastMeasurement();
				self::assertNotNull($measurement);
				self::assertSame($flags, $measurement->violations);
				self::assertEqualsWithDelta(0.4, $measurement->horizontal[0], 0.0001);
				self::assertSame(0.0, $measurement->horizontal[$stop]);
			}
		}
		self::assertStringContainsString("6 measured", $this->checks->getReport());
	}

	public function testTwelveHitsWithIndependentResults() : void{
		$detected = 0;
		for($i = 0; $i < 12; ++$i){
			$before = $this->now;
			$flags = $this->hit(0.4, 0.4, 1, stop: $i % 2 === 0 ? 2 : null);
			$measurement = $this->checks->getLastMeasurement();
			self::assertNotNull($measurement);
			self::assertGreaterThan($before, $measurement->sentNs);
			self::assertSame($flags, $measurement->violations);
			if(isset($flags[VelocityAxisCheck::HORIZONTAL])){
				++$detected;
			}
		}
		self::assertSame(6, $detected);
		self::assertStringContainsString("12 measured", $this->checks->getReport());
	}

	public function testLegitimateDragAndAmbiguousStops() : void{
		self::assertSame([], $this->hit(0.4, 0.4, drag: 0.546));
		self::assertSame([], $this->hit(0.4, 0.4, steer: true, stop: 1));
		self::assertSame([], $this->hit(0.4, 0.4, offset: 3, stop: 1));
		$this->wallX = 434.8;
		self::assertSame([], $this->hit(0.4, 0.4, stop: 1));
		self::assertStringContainsString("4 measured", $this->checks->getReport());
	}

	public function testConsistentSmallChangesInBothDirections() : void{
		foreach([0.3996, 0.4004] as $value){
			for($i = 1; $i <= 4; ++$i){
				self::assertCount($i === 4 ? 2 : 0, $this->hit($value, $value));
			}
		}
		for($i = 0; $i < 10; ++$i){
			self::assertSame([], $this->hit($i % 2 === 0 ? 0.3996 : 0.4004, 0.4));
		}
	}

	public function testFloatPositionsKeepSubRoundingChanges() : void{
		foreach([0.4, 0.39996, 0.40004] as $initial){
			for($hit = 1; $hit <= 4; ++$hit){
				$this->now += 500_000_000;
				$this->player->feet = new Vector3(8, 64, 8);
				$this->player->grounded = true;
				$id = $this->send(new Vector3(0.4, 0.4, 0));
				$flags = [];
				$x = 8.0;
				$y = 65.62;
				$dy = $initial;
				for($tick = 1; $tick <= 45; ++$tick){
					$this->now += 50_000_000;
					if($tick === 40){
						$this->ack($id);
					}
					if($tick >= 40){
						$x += $initial * 0.91 ** ($tick - 40);
						$y += $dy;
						$dy = ($dy - 0.08) * 0.98;
					}
					$pos = new Vector3(self::float32($x), self::float32($y), 8);
					$input = new SimulatedInput(++$this->sequence, testPosition: $pos);
					$flags += $this->checks->recordInput(new AltayPlayer($this->player), InputPacket::read($input), $this->latency, $this->sequence, $this->now);
					$this->player->feet = $pos->subtract(0, 1.62, 0)->round(4);
					$this->player->grounded = $tick < 40;
				}
				self::assertCount($initial !== 0.4 && $hit === 4 ? 2 : 0, $flags);
			}
		}
	}

	public function testOneDisagreeingAxisFallsBackToTheEntireServerDelta() : void{
		$id = $this->send(new Vector3(0.4, 0.4, 0));
		for($tick = 1; $tick < 40; ++$tick){
			$this->now += 50_000_000;
			self::assertSame([], $this->move(0, 0));
		}
		$this->now += 50_000_000;
		$this->ack($id);
		$feet = new Vector3(0.4, 64.4, 0);
		$reported = $this->player->getOffsetPosition($feet)->add(0.00004, 0.00004, 0.00011);
		$input = new SimulatedInput(++$this->sequence, testPosition: $reported);
		self::assertSame([], $this->checks->recordInput(new AltayPlayer($this->player), InputPacket::read($input), $this->latency, $this->sequence, $this->now));
		$this->player->feet = $feet;
		$this->player->grounded = false;
		$dy = 0.4;
		for($tick = 1; $tick <= 5; ++$tick){
			$this->now += 50_000_000;
			$dy = ($dy - 0.08) * 0.98;
			self::assertSame([], $this->move(0.4 * 0.91 ** $tick, $dy));
		}
		$measurement = $this->checks->getLastMeasurement();
		self::assertNotNull($measurement);
		self::assertSame(0.4, $measurement->horizontal[0]);
		self::assertSame(64.4 - 64.0, $measurement->vertical);
	}

	private static function float32(float $value) : float{
		$decoded = unpack("g", pack("g", $value));
		if($decoded === false || !is_float($decoded[1])){
			throw new \LogicException();
		}
		return $decoded[1];
	}

	public function testSteeringJumpAndUnsettledTerrain() : void{
		for($i = 0; $i < 5; ++$i){
			self::assertSame([], $this->hit(0.27, 0.4, steer: true));
			self::assertSame([], $this->hit(0.53, 0.4, steer: true));
			self::assertSame([], $this->hit(0.6, 0.42, jump: true));
		}
		$this->blocked = true;
		self::assertSame([], $this->hit(0, 0));
		$this->blocked = false;
		$this->latency->getTransactions()->changes()->setBlock(434, 65, 144, 0, 0);
		self::assertSame([], $this->hit(0, 0, 1));
		$this->block = $this->createStub(Water::class);
		self::assertSame([], $this->hit(0, 0));
	}

	public function testMissingReplySupersededMotionAndFlight() : void{
		$this->send(new Vector3(0.4, 0.4, 0));
		for($i = 0; $i < 170; ++$i){
			$this->now += 50_000_000;
			self::assertSame([], $this->move(0, 0));
		}
		self::assertFalse($this->checks->isTracking());
		$this->send(new Vector3(0.4, 0.4, 0));
		$this->now += 200_000_000;
		$this->send(new Vector3(0.2, 0.6, 0), false);
		self::assertFalse($this->checks->isTracking());
		$this->player->allowTestFlight = true;
		self::assertSame([], $this->hit(0, 0));
	}

	public function testOverlappingAcknowledgementsDoNotCreateTwoMeasurements() : void{
		$first = $this->send(new Vector3(0.4, 0.4, 0));
		$this->now += 150_000_000;
		$second = $this->send(new Vector3(0.4, 0.4, 0));
		$this->now += 1_850_000_000;
		$this->ack($first);
		self::assertSame([], $this->move(0, 0));
		$this->now += 150_000_000;
		$this->ack($second);
		self::assertFalse($this->checks->isTracking());
		self::assertSame([], $this->hit(0.4, 0.4));
		self::assertStringContainsString("1 measured", $this->checks->getReport());
	}

	public function testLateReplyAndBoundaryAreNotZeroKnockback() : void{
		self::assertSame([], $this->hit(0.4, 0.4, 40, -15));
		self::assertSame([], $this->hit(0.4, 0.4, 40, 4));
		self::assertStringContainsString("2 uncertain", $this->checks->getReport());
	}

	public function testEachAxisCanRunAlone() : void{
		$this->checks = new VelocityChecks(true, false);
		self::assertSame([VelocityAxisCheck::HORIZONTAL], array_keys($this->hit(0, 0)));
		$this->checks = new VelocityChecks(false, true);
		self::assertSame([VelocityAxisCheck::VERTICAL], array_keys($this->hit(0, 0)));
	}

	public function testComboWithFourHitsInFlightAtTwoSecondsRtt() : void{
		$acks = [];
		$dy = 0.0;
		$flags = [];
		for($tick = 0; $tick <= 77; ++$tick){
			$this->now += 50_000_000;
			if($tick < 40 && $tick % 10 === 0){
				$acks[$tick + 40] = $this->send(new Vector3(0.24, 0.4, -0.32));
			}
			if(isset($acks[$tick])){
				$this->ack($acks[$tick]);
				$dy = 0.4;
			}
			$scale = $tick >= 40 && $tick < 60 ? 1.0 : 0.0;
			if($this->checks->isTracking()){
				$flags += $this->move(0.24 * $scale, $dy, dz: -0.32 * $scale);
			}
			if($tick >= 40){
				$dy = ($dy - 0.08) * 0.98;
			}
		}
		self::assertSame([VelocityAxisCheck::HORIZONTAL], array_keys($flags));
		self::assertStringContainsString("4 measured", $this->checks->getReport());
	}

	public function testZeroMovementAndLostPreviousAck() : void{
		$stale = $this->send(new Vector3(0.4, 0.4, 0));
		$this->now += 500_000_000;
		$id = $this->send(new Vector3(0.4, 0.4, 0));
		$this->now += 1_500_000_000;
		$this->ack($stale);
		self::assertSame([], $this->move(0, 0));
		$this->now += 500_000_000;
		$this->ack($id);
		self::assertFalse($this->checks->isTracking());
		$this->now += 500_000_000;
		$id = $this->send(new Vector3(-0.15, 0.4, 0.31));
		$this->now += 2_000_000_000;
		$this->ack($id);
		$flags = [];
		for($i = 0; $i < 6; ++$i){
			$flags += $this->move(0, 0);
		}
		self::assertCount(2, $flags);
	}

	public function testMotionOutsideCombatDoesNotArmChecks() : void{
		foreach([0.6, 0.42, 2.77] as $dy){
			$this->now += 500_000_000;
			$this->send(new Vector3(0.3, $dy, 0), false);
			self::assertFalse($this->checks->isTracking());
		}
	}

	public function testMobDamageThroughTheListeners() : void{
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$session = $sessions->add($this->player);
		$profiler = new Profiler(false);
		$handler = new ViolationHandler($sessions, $this->createStub(\Logger::class));
		$combat = new CombatListener($sessions, $handler, $profiler);
		$packets = new PacketListener($sessions, $handler, $profiler);
		$task = new TransactionTask($sessions, $profiler);
		$listener = new TransactionListener($sessions, $task, $profiler);
		$zombie = new class extends Zombie{
			public function __construct(){}
			public function __destruct(){}
			public function getId() : int{ return spl_object_id($this); }
		};
		$hit = new class($zombie, $this->player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 1) extends EntityDamageByEntityEvent{
			protected function addAttackerModifiers(Entity $damager) : void{}
		};
		$combat->onDamage($hit);
		$listener->onSend(new DataPacketSendEvent([$this->connection], [
			SetActorMotionPacket::create($this->player->getId(), new Vector3(0.4, 0.4, 0), 0)
		]));
		$task->onRun();
		$packets->onReceive(new DataPacketReceiveEvent($this->connection, NetworkStackLatencyPacket::response($this->connection->probeId ?? 0)));
		for($i = 0; $i < 12; ++$i){
			$event = new DataPacketReceiveEvent($this->connection, new SimulatedInput(0));
			$packets->onReceive($event);
			self::assertFalse($event->isCancelled());
		}
		self::assertSame(["velocity-a" => 1, "velocity-b" => 1], $session->getLevels(hrtime(true)));
	}
}
