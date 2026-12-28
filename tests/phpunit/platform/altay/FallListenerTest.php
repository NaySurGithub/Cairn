<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\core\CairnConfig;
use cairn\core\Profiler;
use cairn\platform\altay\CombatListener;
use cairn\platform\altay\PacketListener;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\ViolationHandler;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function array_sum;
use function hrtime;

final class FallListenerTest extends TestCase{
	/** @return iterable<string, array{bool, string}> */
	public static function cases() : iterable{
		foreach(["A" => false, "B" => true] as $name => $motion){
			foreach(["native", "cancelled", "missing", "early", "early cancelled", "disabled", "cancel restoration", "zero"] as $case){
				yield "NoFall $name $case" => [$motion, $case];
			}
		}
	}

	#[DataProvider("cases")]
	public function testAppliedInputAndFallDamage(bool $motion, string $case) : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("getBlockAt")->willReturn($this->createStub(Air::class));
		$floor = new AxisAlignedBB(0, 63, 0, 8, 64, 8);
		$world->method("getBlockCollisionBoxes")->willReturnCallback(static fn(AxisAlignedBB $box) => $box->intersectsWith($floor) ? [$floor] : []);

		$player = new SimulatedPlayer("Tester", $world);
		$settings = Environment::settings();
		$settings["restore-fall-damage"] = $case !== "disabled";
		$checks = $settings["checks"];
		if(!is_array($checks)){
			self::fail("Missing check options");
		}
		foreach(["speed-a", "fly-a", "air-jump-a", "jesus-a", "velocity-a", "velocity-b"] as $name){
			$checks[$name] = ["enabled" => false, "decay-interval" => 60, "alert" => 0, "cancel" => 0, "setback" => 0, "kick" => 0];
		}
		$settings["checks"] = $checks;
		$manager = new SessionManager(CairnConfig::fromArray($settings));
		$core = $manager->add($player);
		$logger = $this->createStub(\Logger::class);
		$profiler = new Profiler(false);
		$violations = new ViolationHandler($manager, $logger);
		$packets = new PacketListener($manager, $violations, $profiler);
		$combat = new CombatListener($manager, $violations, $profiler);
		$connection = new SimulatedConnection($player);
		$attempts = [];
		$player->onAttack = static function(EntityDamageEvent $source) use ($case, $combat, &$attempts) : void{
			self::assertSame(EntityDamageEvent::CAUSE_FALL, $source->getCause());
			if($case === "cancel restoration"){
				$source->cancel();
			}
			$combat->onFallDamage($source);
			$attempts[] = $source->isCancelled() ? 0.0 : $source->getFinalDamage();
		};

		if($motion){
			$steps = [0.0, 0.0784, 0.1552, 0.2305, 0.3043, 0.3766, 0.4475, 0.5169, 0.5850, 0.6517, 0.7171,
				0.0, 0.0784, 0.1552, 0.2305, 0.3043];
			$y = 64.81 + array_sum($steps);
			$points = [$y, $y];
			foreach($steps as $drop){
				$points[] = $y -= $drop;
			}
			$points[] = 64.11;
		}else{
			$points = [70.5, 70.0, 69.7, 69.25, 68.7, 68.0, 67.2, 66.3, 65.3, 64.11];
		}
		$points = [...$points, 64.0, 64.0, 64.0];
		$impacted = false;
		$early = $case === "early" || $case === "early cancelled";
		$damageCancelled = $case === "cancelled" || $case === "early cancelled";
		foreach($points as $tick => $y){
			$feet = new Vector3(3.5, $y, 3.5);
			$event = new DataPacketReceiveEvent($connection, new SimulatedInput(
				$tick, testPosition: $player->getOffsetPosition($feet), verticalCollision: !$motion
			));
			$packets->onReceive($event);
			self::assertFalse($event->isCancelled());
			// publish the accepted point after the packet event, as the movement handler does
			$player->feet = $feet;
			$player->grounded = $y === 64.0 || ($early && $y === 64.11);
			if($player->grounded && !$impacted && ($early || $case === "native" || $damageCancelled || $case === "zero")){
				$impacted = true;
				$damage = new EntityDamageEvent($player, EntityDamageEvent::CAUSE_FALL, $case === "zero" ? 0.0 : 4.0);
				if($damageCancelled){
					$damage->cancel();
				}
				$combat->onFallDamage($damage);
			}
		}
		$check = $motion ? NoFallMotionCheck::NAME : NoFallCheck::NAME;
		self::assertSame($damageCancelled || $case === "zero" ? [] : [$check => 1], $core->getLevels(hrtime(true)));
		self::assertSame(match($case){
			"missing" => [3.0],
			"cancel restoration" => [0.0],
			default => []
		}, $attempts);
	}
}
