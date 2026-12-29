<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\core\CairnConfig;
use cairn\core\Profiler;
use cairn\platform\altay\CairnCommand;
use cairn\platform\altay\Chat;
use cairn\platform\altay\SessionManager;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\Server;
use pocketmine\utils\TextFormat as F;
use function hrtime;

final class CairnCommandTest extends TestCase{
	public function testPermissionsInfoAndReload() : void{
		$config = CairnConfig::fromArray(Environment::settings());
		$sessions = new SessionManager($config);
		$staff = new SimulatedPlayer("Admin");
		$sessions->add($staff);
		$target = new SimulatedPlayer("Two Words");
		$sessions->add($target)->getViolations("input-rate", 30_000_000_000)->record(hrtime(true));
		$server = $this->createMock(Server::class);
		$server->expects(self::once())->method("getPlayerExact")->with("Two Words")->willReturn($target);
		$staff->testServer = $server;
		$command = new CairnCommand($sessions, new Profiler(false), static function() : void{
			throw new \InvalidArgumentException("Invalid option");
		});
		self::assertTrue($command->execute($staff, ["reload"]));
		self::assertStringContainsString("permission", $staff->messages[0]);
		$staff->grants = ["cairn.command.info", "cairn.command.reload", "cairn.command.alerts"];
		self::assertTrue($command->execute($staff, ["info", "Two", "Words"]));
		self::assertStringContainsString(F::MATERIAL_COPPER . F::BOLD . "CAIRN", $staff->messages[1]);
		self::assertSame("  Input Rate / VL 1", F::clean($staff->messages[2]));
		self::assertSame("  Network / No recent ACK", F::clean($staff->messages[3]));
		self::assertTrue($command->execute($staff, ["reload"]));
		self::assertSame("  ACK / 0 pending / 0 expired", F::clean($staff->messages[4]));
		self::assertStringContainsString("Aim / unknown / step learning", F::clean($staff->messages[5]));
		self::assertStringContainsString("Tracking / 0 off-grid turns", F::clean($staff->messages[6]));
		self::assertStringContainsString("Response / waiting for confirmed target", F::clean($staff->messages[7]));
		self::assertStringContainsString("KillAura A / 0 measured", F::clean($staff->messages[8]));
		self::assertStringContainsString("Hitbox A / 0 measured", F::clean($staff->messages[9]));
		self::assertStringContainsString("AutoClicker A / 0/40 intervals", F::clean($staff->messages[10]));
		self::assertStringContainsString("Reach A / unknown", F::clean($staff->messages[11]));
		self::assertStringContainsString("Movement / 0 samples", F::clean($staff->messages[12]));
		self::assertStringContainsString("0 setbacks", $staff->messages[13]);
		self::assertStringContainsString("Velocity / A no sample", F::clean($staff->messages[14]));
		self::assertStringContainsString("Kept previous settings", $staff->messages[15]);
		self::assertTrue($command->execute($staff, ["alerts"]));
		self::assertStringContainsString(F::GREEN . "ON", $staff->messages[16]);
		self::assertTrue($sessions->get($staff)?->hasAlerts());
		self::assertTrue($command->execute($staff, ["info"]));
		self::assertStringContainsString("Commands", $staff->messages[17]);
		self::assertTrue($command->execute($staff, ["unknown"]));
		self::assertStringContainsString("/cairn info <player>", $staff->messages[24]);
	}

	public function testProfiler() : void{
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$profiler = new Profiler(false);
		$staff = new SimulatedPlayer("Admin");
		$staff->grants = ["cairn.command.profile"];
		$command = new CairnCommand($sessions, $profiler, static function() : void{});
		$profiler->record("ignored", 10);
		self::assertTrue($command->execute($staff, ["profile", "on"]));
		$profiler->record("input-rate", 3000);
		$profiler->record("input-rate", 1000);
		self::assertTrue($command->execute($staff, ["profile", "off"]));
		self::assertStringContainsString("2 calls / 2.00 us avg / 3.00 us max", F::clean($staff->messages[2]));
		self::assertTrue($command->execute($staff, ["profile", "reset"]));
		self::assertSame([], $profiler->getReport());
	}

	public function testAlertsDistinguishChecksAndLevels() : void{
		$alerts = [
			"speed-a" => F::GOLD . "Speed A",
			"fly-a" => F::AQUA . "Fly A",
			"air-jump-a" => F::GREEN . "AirJump A",
			"jesus-a" => F::MATERIAL_LAPIS . "Jesus A",
			"no-fall-b" => F::MATERIAL_COPPER . "NoFall B",
			"hitbox-a" => F::MATERIAL_GOLD . "Hitbox A",
			"kill-aura-a" => F::MATERIAL_RESIN . "KillAura A",
			"auto-clicker-a" => F::MATERIAL_EMERALD . "AutoClicker A",
			"reach-a" => F::RED . "Reach A",
			"aim-assist" => F::LIGHT_PURPLE . "Aim Assist",
			"input-rate" => F::YELLOW . "Input Rate"
		];
		foreach($alerts as $name => $label){
			foreach([1 => F::YELLOW, 3 => F::GOLD, 8 => F::RED] as $vl => $colour){
				$message = Chat::alert("Tester", $name, $vl, "detail");
				self::assertStringContainsString($label, $message);
				self::assertStringContainsString($colour . F::BOLD . "VL $vl", $message);
				self::assertStringEndsWith("detail" . F::RESET, $message);
			}
		}
	}
}
