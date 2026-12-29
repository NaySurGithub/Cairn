<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\check\movement\FlyCheck;
use cairn\core\CairnConfig;
use cairn\core\CombatProcessor;
use cairn\core\Profiler;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\altay\CombatListener;
use cairn\platform\altay\PacketListener;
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
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\CameraAimAssistPacket;
use pocketmine\network\mcpe\protocol\CameraInstructionPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistActionType;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistTargetMode;
use pocketmine\network\mcpe\protocol\types\HandSlot;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\world\World;
use function atan2;
use function hrtime;
use function rad2deg;
use function round;
use function spl_object_id;

final class CombatListenerTest extends TestCase{
	public function testSecondHitPreviewDoesNotSanction() : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["aim-assist"]["cancel"] = $checks["aim-assist"]["alert"] = $checks["aim-assist"]["kick"] = 1;
		$data["checks"] = $checks;
		$config = CairnConfig::fromArray($data);
		$sessions = new SessionManager($config);
		$player = new SimulatedPlayer("Tester");
		$player->grants[] = "cairn.command.alerts";
		$session = $sessions->add($player);
		if(!$session->hasAlerts()){
			$session->toggleAlerts();
		}
		$logger = new \SimpleLogger();
		$processor = new CombatProcessor((new ViolationHandler($sessions, $logger))->getPolicy(), new Profiler(false), $logger->debug(...));
		$target = AltayPlayer::actor($this->zombie());
		$latency = $session->getLatency();
		$latency->getTransactions()->recordActor($target->id, new Vector3(0, 64, 3));
		$start = hrtime(true);
		$id = $latency->beginProbe($start - 50_000_000);
		self::assertNotNull($id);
		self::assertTrue($latency->acknowledge($id, $start));
		$aim = $session->getAimAssist() ?? throw new \LogicException();
		foreach([16.0, 12.0, 9.0, 6.75, 5.0625] as $i => $yaw){
			$now = $start + $i * 50_000_000;
			$aim->recordInput($i, InputMode::MOUSE_KEYBOARD, $yaw, 8, new Vector3(0, 65.62, 0), $now, $latency);
			if($i === 0 || $i === 4){
				self::assertFalse($processor->attack(new AltayPlayer($player), $session, $target, null, $config, $now));
				self::assertCount($i === 0 ? 0 : 1, $player->messages);
				self::assertSame([], $session->getLevels($now));
			}
		}
		self::assertIsString($player->messages[0]);
		self::assertStringContainsString("Preliminary", $player->messages[0]);
		self::assertStringNotContainsString("VL", $player->messages[0]);
	}

	private function zombie() : Zombie{
		return new class extends Zombie{
			public function __construct(){}

			public function __destruct(){
				//NOOP
			}

			public function getId() : int{
				return spl_object_id($this);
			}

			public function getSize() : EntitySizeInfo{
				return new EntitySizeInfo(1.9, 0.6);
			}
		};
	}

	private function attack(SimulatedPlayer $player, Living $target, int $cause = EntityDamageEvent::CAUSE_ENTITY_ATTACK) : EntityDamageByEntityEvent{
		return new class($player, $target, $cause) extends EntityDamageByEntityEvent{
			public function __construct(private SimulatedPlayer $attacker, Living $target, int $cause){
				parent::__construct($this->attacker, $target, $cause, 1.0);
			}

			protected function addAttackerModifiers(Entity $damager) : void{
				//NOOP
			}

			public function getDamager() : SimulatedPlayer{
				return $this->attacker;
			}
		};
	}

	/** @return iterable<string, array{bool, bool}> */
	public static function targets() : iterable{
		yield "player" => [true, true];
		yield "zombie" => [false, true];
		yield "unconfirmed zombie" => [false, false];
	}

	/** @return iterable<string, array{bool, bool, bool, bool}> */
	public static function reachTargets() : iterable{
		foreach(self::targets() as $name => [$pvp, $acknowledge]){
			yield $name => [$pvp, $acknowledge, false, false];
			if($acknowledge){
				yield "delayed $name" => [$pvp, true, true, false];
				yield "stalled clock $name" => [$pvp, true, false, true];
			}
		}
	}

	#[DataProvider("targets")]
	public function testTransactionsDuringDamageImmunity(bool $pvp, bool $acknowledge) : void{
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$player = new SimulatedPlayer("Tester");
		$target = $pvp ? new SimulatedPlayer("Victim") : $this->zombie();
		$session = $sessions->add($player);
		$connection = new SimulatedConnection($player);
		$profiler = new Profiler(false);
		$violations = new ViolationHandler($sessions, $this->createStub(\Logger::class));
		$combat = new CombatListener($sessions, $violations, $profiler);
		$packets = new PacketListener($sessions, $violations, $profiler);
		$now = hrtime(true);
		$session->getTransactions()->recordActor($target->getId(), new Vector3(0, $pvp ? 65.621 : 64, -2.5));
		$session->getLatency()->probe($connection->sendProbe(...), $now - 2_000_000_000);
		if($acknowledge){
			self::assertTrue($session->getLatency()->acknowledge($connection->probeId ?? 0, $now));
		}
		for($tick = 1; $tick <= 6; ++$tick){
			$input = new DataPacketReceiveEvent($connection, new SimulatedInput($tick));
			$packets->onReceive($input);
			self::assertFalse($input->isCancelled());
			if($tick === 1 || $tick === 6){
				continue;
			}
			$transaction = UseItemOnEntityTransactionData::new([], $target->getId(), UseItemOnEntityTransactionData::ACTION_ATTACK, 0,
				HandSlot::MAIN_HAND, new ItemStackWrapper(0, ItemStack::null()), $player->getEyePos(), new Vector3(0, 0, 0));
			$packets->onReceive(new DataPacketReceiveEvent($connection, InventoryTransactionPacket::create(0, [], $transaction)));
			$event = $this->attack($player, $target);
			$event->cancel();
			$combat->onAttack($event);
			$combat->onAttack($event);
		}
		self::assertStringContainsString("0/4 matched", $session->getAimAssist()?->getTrackingReport() ?? "");
		self::assertNull($session->getLastTargetId());
		self::assertStringContainsString("3/40 intervals", $session->getAutoClicker()?->getReport() ?? "");
		self::assertSame($acknowledge ? ["kill-aura-a" => 1] : [], $session->getLevels(hrtime(true)));
	}

	#[DataProvider("targets")]
	public function testHitboxConfirmationDoesNotCancelMovement(bool $pvp, bool $acknowledge) : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["hitbox-a"]["cancel"] = 1;
		$checks["reach-a"]["enabled"] = $checks["kill-aura-a"]["enabled"] = false;
		$data["checks"] = $checks;
		$sessions = new SessionManager(CairnConfig::fromArray($data));
		$player = new SimulatedPlayer("Tester");
		$target = $pvp ? new SimulatedPlayer("Victim") : $this->zombie();
		$session = $sessions->add($player);
		$connection = new SimulatedConnection($player);
		$profiler = new Profiler(false);
		$violations = new ViolationHandler($sessions, $this->createStub(\Logger::class));
		$combat = new CombatListener($sessions, $violations, $profiler);
		$packets = new PacketListener($sessions, $violations, $profiler);
		$listener = new TransactionListener($sessions, new TransactionTask($sessions, $profiler), $profiler);
		$pos = new Vector3(0.55, $pvp ? 65.621 : 64.0, 2.5);
		$listener->onSend(new DataPacketSendEvent([$connection], [
			MoveActorAbsolutePacket::create($target->getId(), $pos, 0, 0, 0, 0)
		]));
		$now = hrtime(true);
		$session->getLatency()->probe($connection->sendProbe(...), $now - 2_000_000_000);
		if($acknowledge){
			self::assertTrue($session->getLatency()->acknowledge($connection->probeId ?? 0, $now));
		}
		for($tick = 1; $tick <= 5; ++$tick){
			$input = new DataPacketReceiveEvent($connection, new SimulatedInput($tick));
			$packets->onReceive($input);
			self::assertFalse($input->isCancelled());
			if($tick === 1){
				continue;
			}
			$transaction = UseItemOnEntityTransactionData::new([], $target->getId(), UseItemOnEntityTransactionData::ACTION_ATTACK, 0,
				HandSlot::MAIN_HAND, new ItemStackWrapper(0, ItemStack::null()), $player->getEyePos(), new Vector3(0, 0, 0));
			$packets->onReceive(new DataPacketReceiveEvent($connection, InventoryTransactionPacket::create(0, [], $transaction)));
			$hit = $this->attack($player, $target);
			$combat->onAttack($hit);
			self::assertSame($acknowledge && $tick === 5, $hit->isCancelled());
		}
		self::assertSame($acknowledge ? ["hitbox-a" => 1] : [], $session->getLevels(hrtime(true)));
		foreach([true, false] as $attached){
			$listener->onSend(new DataPacketSendEvent([$connection], [
				CameraInstructionPacket::create(null, null, null, null, null, null, null, $attached ? $target->getId() : null, !$attached)
			]));
			self::assertSame($attached, $session->getHitbox() === null);
		}
	}

	#[DataProvider("reachTargets")]
	public function testReachPacketAndDamageEvent(bool $pvp, bool $acknowledge, bool $delayed, bool $stalled) : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["reach-a"]["cancel"] = 1;
		$checks["aim-assist"]["enabled"] = false;
		$data["checks"] = $checks;
		$sessions = new SessionManager(CairnConfig::fromArray($data));
		$player = new SimulatedPlayer("Tester");
		$session = $sessions->add($player);
		$connection = new SimulatedConnection($player);
		$target = $pvp ? new SimulatedPlayer("Victim") : $this->zombie();
		$profiler = new Profiler(false);
		$violations = new ViolationHandler($sessions, new \SimpleLogger());
		$combat = new CombatListener($sessions, $violations, $profiler);
		$packets = new PacketListener($sessions, $violations, $profiler);
		$listener = new TransactionListener($sessions, new TransactionTask($sessions, $profiler), $profiler);
		$pos = new Vector3(0, $pvp ? 65.621 : 64.0, 3.3001);
		if($delayed){
			$listener->onSend(new DataPacketSendEvent([$connection], [
				MoveActorAbsolutePacket::create($target->getId(), $pos->subtract(0, 0, 0.2), 0, 0, 0, 0)
			]));
		}
		$listener->onSend(new DataPacketSendEvent([$connection], [
			MoveActorAbsolutePacket::create($target->getId(), $pos, 0, 0, 0, 0)
		]));
		$latency = $session->getLatency();
		$now = hrtime(true);
		$latency->probe($connection->sendProbe(...), $now - ($delayed ? 1_000_000_000 : 2_000_000_000));
		if($acknowledge){
			self::assertTrue($latency->acknowledge(($connection->probeId ?? 0) * 1000, $now - ($delayed ? 500_000_000 : 0)));
		}
		$violation = $acknowledge && !$delayed;
		$packets->onReceive(new DataPacketReceiveEvent($connection, new SimulatedInput(1)));
		$packets->onReceive(new DataPacketReceiveEvent($connection, new SimulatedInput($stalled ? 1 : 2)));
		foreach([UseItemOnEntityTransactionData::ACTION_INTERACT, UseItemOnEntityTransactionData::ACTION_ATTACK] as $action){
			$transaction = UseItemOnEntityTransactionData::new([], $target->getId(), $action, 0, HandSlot::MAIN_HAND,
				new ItemStackWrapper(0, ItemStack::null()), $player->getEyePos(), new Vector3(0, 0, 0));
			$packets->onReceive(new DataPacketReceiveEvent($connection, InventoryTransactionPacket::create(0, [], $transaction)));
			$event = $this->attack($player, $target);
			$combat->onAttack($event);
			self::assertSame($violation && $action === UseItemOnEntityTransactionData::ACTION_ATTACK, $event->isCancelled());
		}
		self::assertSame($violation ? ["reach-a" => 1] : [], $session->getLevels(hrtime(true)));
		if($delayed){
			self::assertStringContainsString("1 delayed", $session->getReach()?->getReport() ?? "");
		}
	}

	#[DataProvider("targets")]
	public function testMeleeDamageWaitsForPosition(bool $pvp, bool $acknowledge) : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturn($this->createStub(\pocketmine\block\Air::class));
		$world->method("getBlockCollisionBoxes")->willReturn([new \pocketmine\math\AxisAlignedBB(-1, 63, -1, 1, 64, 1)], []);
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$player = new SimulatedPlayer("Tester", $world);
		$target = $pvp ? new SimulatedPlayer("Victim") : $this->zombie();
		$session = $sessions->add($player);
		$movement = $session->getMovementChecks() ?? throw new \LogicException();
		$movement->getSetback()->recordGround(AltayPlayer::position($player->getPosition()));
		self::assertTrue($movement->correct(new AltayPlayer($player), $session->getLatency(), FlyCheck::NAME, hrtime(true)));
		$combat = new CombatListener($sessions, new ViolationHandler($sessions, new \SimpleLogger()), new Profiler(false));
		$hit = $this->attack($player, $target);
		$combat->onAttack($hit);
		self::assertTrue($hit->isCancelled());
		self::assertNull($session->getLastTargetId());
		if($acknowledge){
			self::assertTrue($movement->getSetback()->acceptsPosition($player->getEyePos()));
			$hit = $this->attack($player, $target);
			$combat->onAttack($hit);
			self::assertFalse($hit->isCancelled());
		}
	}

	#[DataProvider("targets")]
	public function testMeleeUsesRecipientState(bool $pvp, bool $acknowledge) : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["aim-assist"]["cancel"] = 1;
		$checks["aim-assist"]["alert"] = 0;
		$data["checks"] = $checks;
		$sessions = new SessionManager(CairnConfig::fromArray($data));
		$player = new SimulatedPlayer("Tester");
		$session = $sessions->add($player);
		$connection = new SimulatedConnection($player);
		$target = $pvp ? new SimulatedPlayer("Victim") : $this->zombie();
		$profiler = new Profiler(false);
		$violations = new ViolationHandler($sessions, new \SimpleLogger());
		$combat = new CombatListener($sessions, $violations, $profiler);
		$listener = new TransactionListener($sessions, new TransactionTask($sessions, $profiler), $profiler);
		$combat->onAttack($this->attack($player, $target, EntityDamageEvent::CAUSE_PROJECTILE));
		self::assertNull($session->getLastTargetId());
		$start = hrtime(true) - 2_000_000_000;
		$latency = $session->getLatency();
		$aim = $session->getAimAssist() ?? throw new \LogicException();
		for($i = 0; $i <= 5; ++$i){
			$pos = new Vector3($i * 0.3, $pvp ? 65.621 : 64.0, 3.0);
			$listener->onSend(new DataPacketSendEvent([$connection], [
				MoveActorAbsolutePacket::create($target->getId(), $pos, 0, 0, 0, 0)
			]));
			$latency->probe($connection->sendProbe(...), $start + $i * 150_000_000);
			if($acknowledge){
				self::assertTrue($latency->acknowledge(($connection->probeId ?? 0) * 1000, hrtime(true)));
			}
			$session->recordInput(0, hrtime(true));
			$aim->recordInput($session->getInputSequence(), InputMode::TOUCHSCREEN, rad2deg(atan2(-$pos->x, $pos->z)), 0, new Vector3(0, 65.62, 0), hrtime(true));
			$hit = $this->attack($player, $target);
			$combat->onAttack($hit);
			self::assertSame($acknowledge && $i === 5, $hit->isCancelled());
		}
		self::assertSame($target->getId(), $session->getLastTargetId());
		self::assertSame($acknowledge ? ["aim-assist" => 1] : [], $session->getLevels(hrtime(true)));
	}

	/** @return iterable<string, array{bool, bool, bool, bool}> */
	public static function horizontalTracking() : iterable{
		yield "approach zombie" => [false, true, true, true];
		yield "approach player" => [true, true, true, true];
		yield "straight ahead with fixed yaw" => [false, true, false, false];
		yield "same mouse step without tracking" => [false, true, true, false];
		yield "missing confirmation" => [false, false, true, true];
	}

	#[DataProvider("horizontalTracking")]
	public function testHorizontalTrackingWithoutManualTurns(bool $pvp, bool $acknowledge, bool $turn, bool $track) : void{
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$player = new SimulatedPlayer("Tester");
		$session = $sessions->add($player);
		$connection = new SimulatedConnection($player);
		$target = $pvp ? new SimulatedPlayer("Target") : $this->zombie();
		$profiler = new Profiler(false);
		$combat = new CombatListener($sessions, new ViolationHandler($sessions, new \SimpleLogger()), $profiler);
		$listener = new TransactionListener($sessions, new TransactionTask($sessions, $profiler), $profiler);
		$aim = $session->getAimAssist() ?? throw new \LogicException();
		$latency = $session->getLatency();
		$start = hrtime(true) - 2_000_000_000;
		$yaw = -3.0;
		for($i = 0; $i < 9; ++$i){
			$pos = new Vector3(0.35, $pvp ? 65.62 : 64.0, 3.2 + 0.21 * $i);
			$listener->onSend(new DataPacketSendEvent([$connection], [
				MoveActorAbsolutePacket::create($target->getId(), $pos, 0, 0, 0, 0)
			]));
			$latency->probe($connection->sendProbe(...), $start + $i * 150_000_000);
			if($acknowledge){
				self::assertTrue($latency->acknowledge(($connection->probeId ?? 0) * 1000, hrtime(true)));
			}
			for($j = 0; $j < 6; ++$j){
				$tick = $i * 6 + $j;
				$eye = new Vector3(0, 65.62, $tick * 0.07);
				if($turn){
					$yaw = $track ? round(rad2deg(atan2(-0.17, $pos->z - $eye->z - 0.18)) / 0.15) * 0.15 : -3.0 + ($tick % 4) * 0.15;
				}
				$aim->recordInput($tick, InputMode::MOUSE_KEYBOARD, $yaw, 8.0, $eye, hrtime(true));
			}
			$combat->onAttack($this->attack($player, $target));
		}
		self::assertSame($acknowledge && $turn && $track, isset($session->getLevels(hrtime(true))["aim-assist"]));
	}

	#[DataProvider("devices")]
	public function testOffGridMeleeThroughServerEvents(int $mode, bool $smallTurns = false) : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["aim-assist"]["cancel"] = 1;
		$checks["aim-assist"]["alert"] = 0;
		$data["checks"] = $checks;
		$plugin = Environment::enable($data);
		try{
			$player = new SimulatedPlayer("Tester");
			$target = $this->zombie();
			$connection = new SimulatedConnection($player);
			(new PlayerJoinEvent($player, ""))->call();
			$yaw = 0.0;
			for($tick = 0; $tick <= 70; ++$tick){
				$hit = $tick >= 40 && $tick % 10 === 0;
				if($smallTurns && $tick >= 30){
					$yaw += match($tick % 10){
						5 => 0.041,
						6 => 0.023,
						7 => 0.009,
						default => 0.0
					};
				}else{
					$yaw += $hit ? 0.225 : 0.15 * ($tick % 5 + 1);
				}
				(new DataPacketReceiveEvent($connection, new SimulatedInput($tick, $mode, $yaw)))->call();
				if($hit){
					$event = $this->attack($player, $target);
					$event->call();
					self::assertSame($tick === 70, $event->isCancelled());
				}
			}
		}finally{
			Environment::disable($plugin);
		}
	}

	/** @return iterable<string, array{int, 1?: bool}> */
	public static function devices() : iterable{
		yield "small mouse corrections on zombie" => [InputMode::MOUSE_KEYBOARD, true];
		yield "gamepad" => [InputMode::GAME_PAD];
		yield "touch" => [InputMode::TOUCHSCREEN];
		yield "mouse" => [InputMode::MOUSE_KEYBOARD];
	}

	public function testServerCameraAssistanceAndInputSampling() : void{
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$player = new SimulatedPlayer("Tester");
		$session = $sessions->add($player);
		$connection = new SimulatedConnection($player);
		$profiler = new Profiler(false);
		$violations = new ViolationHandler($sessions, new \SimpleLogger());
		$listener = new TransactionListener($sessions, new TransactionTask($sessions, $profiler), $profiler);
		$input = new PacketListener($sessions, $violations, $profiler);
		$combat = new CombatListener($sessions, $violations, $profiler);
		$target = new SimulatedPlayer("Target");
		$yaw = 0.0;
		foreach([CameraAimAssistActionType::SET, CameraAimAssistActionType::CLEAR] as $action){
			$listener->onSend(new DataPacketSendEvent([$connection], [
				CameraAimAssistPacket::create("", new Vector2(30, 30), 4, CameraAimAssistTargetMode::ANGLE, $action, false)
			]));
			for($i = 0; $i <= 70; ++$i){
				$hit = $i >= 40 && $i % 10 === 0;
				$yaw += $hit ? 0.225 : 0.15 * ($i % 5 + 1);
				$input->onReceive(new DataPacketReceiveEvent($connection, new SimulatedInput($i, InputMode::MOUSE_KEYBOARD, $yaw)));
				if($hit){
					$event = $this->attack($player, $target);
					$combat->onAttack($event);
					self::assertFalse($event->isCancelled());
				}
			}
			self::assertSame($action === CameraAimAssistActionType::SET ? [] : ["aim-assist" => 1], $session->getLevels(hrtime(true)));
		}
	}
}
