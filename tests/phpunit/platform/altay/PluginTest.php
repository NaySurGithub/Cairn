<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\core\CairnConfig;
use cairn\core\Profiler;
use cairn\platform\altay\PacketListener;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\ViolationHandler;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\command\Command;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityMotionEvent;
use pocketmine\event\entity\EntityTeleportEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\player\PlayerRespawnEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\math\Vector3;
use pocketmine\plugin\PluginBase;
use pocketmine\utils\TextFormat as F;
use function hrtime;

final class PluginTest extends TestCase{
	public function testDispatchAndReload() : void{
		$data = Environment::settings();
		$data["profiling"] = true;
		$plugin = Environment::enable($data);
		$player = new SimulatedPlayer("Tester");
		$player->grants = ["cairn.command.profile", "cairn.command.reload", "cairn.command.alerts"];
		$command = $this->createStub(Command::class);
		$path = sys_get_temp_dir() . "/cairn-" . bin2hex(random_bytes(8)) . ".json";
		try{
			self::assertTrue(DataPacketReceiveEvent::hasHandlers());
			(new PlayerJoinEvent($player, ""))->call();
			$from = new Location(0, 64, 0, null, 0, 0);
			$to = new Location(1, 64, 0, null, 0, 0);
			$cancelled = new PlayerMoveEvent($player, $from, $to);
			$cancelled->cancel();
			$cancelled->call();
			(new PlayerMoveEvent($player, $from, $to))->call();
			(new EntityMotionEvent($player, new Vector3(1, 2, 3)))->call();
			(new EntityTeleportEvent($player, $to, $from))->call();
			(new PlayerRespawnEvent($player, $from))->call();
			$packet = new DataPacketReceiveEvent(new SimulatedConnection($player), new SimulatedInput(7));
			$packet->call();
			self::assertFalse($packet->isCancelled());
			self::assertTrue($plugin->onCommand($player, $command, "cairn", ["profile"]));
			self::assertStringContainsString("Movement / 1 call", F::clean($player->messages[1]));
			self::assertStringContainsString("Velocity / 1 call", F::clean($player->messages[2]));
			self::assertStringContainsString("Input Rate / 1 call", F::clean($player->messages[3]));

			self::assertStringContainsString("Movement Checks / 1 call", F::clean($player->messages[4]));
			self::assertStringContainsString("Aim Assist / 1 call", F::clean($player->messages[5]));
			(new \ReflectionProperty(PluginBase::class, "configFile"))->setValue($plugin, $path);
			file_put_contents($path, "{}");
			$plugin->onCommand($player, $command, "cairn", ["reload"]);
			self::assertStringContainsString("Kept previous settings", $player->messages[6]);
			$plugin->onCommand($player, $command, "cairn", ["profile"]);
			self::assertSame("CAIRN | Profiler / ON", F::clean($player->messages[7]));
			file_put_contents($path, json_encode(Environment::settings(), JSON_THROW_ON_ERROR));
			$plugin->onCommand($player, $command, "cairn", ["reload"]);
			$plugin->onCommand($player, $command, "cairn", ["profile"]);
			self::assertSame("CAIRN | Profiler / OFF", F::clean($player->messages[14]));
			(new PlayerQuitEvent($player, "", ""))->call();
			$plugin->onCommand($player, $command, "cairn", ["alerts"]);
			self::assertStringContainsString("Run this command in game.", $player->messages[15]);
		}finally{
			if(is_file($path)){
				unlink($path);
			}
			Environment::disable($plugin);
		}
		self::assertFalse(DataPacketReceiveEvent::hasHandlers());
	}

	public function testConfiguredCancellation() : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["input-rate"]["cancel"] = 1;
		$checks["input-rate"]["alert"] = 0;
		$data["checks"] = $checks;
		$sessions = new SessionManager(CairnConfig::fromArray($data));
		$player = new SimulatedPlayer("Test");
		$session = $sessions->add($player);
		$listener = new PacketListener($sessions, new ViolationHandler($sessions, new \SimpleLogger()), new Profiler(false));
		$start = hrtime(true) - 4_450_000_000;
		for($tick = 0; $tick < 178; ++$tick){
			$session->recordInput($tick, $start + $tick * 25_000_000);
		}
		$packet = new DataPacketReceiveEvent(new SimulatedConnection($player), new SimulatedInput(178));
		$listener->onReceive($packet);
		self::assertTrue($packet->isCancelled());
		self::assertSame(["input-rate" => 1], $session->getLevels(hrtime(true)));
	}
}
