<?php

declare(strict_types=1);

namespace cairn\tests\plugin\listener;

use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\player\SessionManager;
use cairn\player\ViolationHandler;
use cairn\plugin\CairnConfig;
use cairn\plugin\listener\CombatListener;
use cairn\plugin\listener\PacketListener;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\utils\Profiler;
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
	/** @return iterable<string, array{bool, bool}> */
	public static function cases() : iterable{
		yield "NoFall A" => [false, false];
		yield "NoFall B" => [true, false];
		yield "cancelled fall damage A" => [false, true];
		yield "cancelled fall damage B" => [true, true];
	}

	#[DataProvider("cases")]
	public function testAppliedInputAndFallDamage(bool $motion, bool $damageCancelled) : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("getBlockAt")->willReturn($this->createStub(Air::class));
		$floor = new AxisAlignedBB(0, 63, 0, 8, 64, 8);
		$world->method("getBlockCollisionBoxes")->willReturnCallback(static fn(AxisAlignedBB $box) => $box->intersectsWith($floor) ? [$floor] : []);

		$player = new SimulatedPlayer("Tester", $world);
		$settings = Environment::settings();
		$checks = $settings["checks"];
		if(!is_array($checks)){
			self::fail("Missing check options");
		}
		foreach(["speed-a", "fly-a", "air-jump-a", "velocity-a", "velocity-b"] as $name){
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
			$points = [70.5, 70.0, 69.7, 69.25, 68.7, 68.0, 67.2, 66.3, 65.3, 64.2];
		}
		$points = [...$points, 64.0, 64.0, 64.0];
		$impacted = false;
		foreach($points as $tick => $y){
			$feet = new Vector3(3.5, $y, 3.5);
			$event = new DataPacketReceiveEvent($connection, new SimulatedInput(
				$tick, testPosition: $player->getOffsetPosition($feet), verticalCollision: !$motion
			));
			$packets->onReceive($event);
			self::assertFalse($event->isCancelled());
			// publish the accepted point after the packet event, as the movement handler does
			$player->feet = $feet;
			$player->grounded = $y === 64.0;
			if($player->grounded && !$impacted){
				$impacted = true;
				$damage = new EntityDamageEvent($player, EntityDamageEvent::CAUSE_FALL, 4);
				if($damageCancelled){
					$damage->cancel();
				}
				$combat->onFallDamage($damage);
			}
		}
		$check = $motion ? NoFallMotionCheck::NAME : NoFallCheck::NAME;
		self::assertSame($damageCancelled ? [] : [$check => 1], $core->getLevels(hrtime(true)));
	}
}
