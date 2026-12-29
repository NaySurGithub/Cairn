<?php

declare(strict_types=1);

namespace cairn\tests\core;

use cairn\core\CairnConfig;
use cairn\core\CheckConfig;
use cairn\core\ViolationTracker;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\ViolationHandler;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\World;

final class ViolationTest extends TestCase{
	public function testDecayAndCooldown() : void{
		$tracker = new ViolationTracker(10);
		self::assertSame(1, $tracker->record(0));
		self::assertTrue($tracker->shouldAlert(0, 10));
		self::assertFalse($tracker->shouldAlert(9, 10));
		self::assertTrue($tracker->shouldAlert(10, 10));
		self::assertSame(2, $tracker->record(1));
		self::assertSame(2, $tracker->getLevel(10));
		self::assertSame(1, $tracker->getLevel(11));
		self::assertSame(0, $tracker->getLevel(21));
		self::assertSame(1, $tracker->record(100));
	}

	public function testDefaultAlertsShowEveryLevelEvenInOneTick() : void{
		$config = CairnConfig::fromArray(Environment::settings());
		$sessions = new SessionManager($config);
		$staff = new SimulatedPlayer("Staff");
		$staff->grants = ["cairn.command.alerts"];
		$sessions->add($staff)->toggleAlerts();
		$player = new SimulatedPlayer("Test");
		$session = $sessions->add($player);
		$logger = $this->createMock(\Logger::class);
		$logger->expects(self::exactly(23))->method("debug");
		$handler = new ViolationHandler($sessions, $logger);
		for($level = 1; $level <= 23; ++$level){
			$handler->handle($player, $session, "reach-a", $config->reach, 100);
			self::assertCount($level, $staff->messages);
		}
	}

	public function testAlertsAndEscalationAreIndependent() : void{
		$data = Environment::settings();
		$data["alert-cooldown"] = 5;
		$config = CairnConfig::fromArray($data);
		$sessions = new SessionManager($config);
		$staff = new SimulatedPlayer("Staff");
		$staff->grants = ["cairn.command.alerts"];
		$sessions->add($staff)->toggleAlerts();
		$player = new SimulatedPlayer("Test");
		$session = $sessions->add($player);
		$logger = $this->createMock(\Logger::class);
		$logger->expects(self::exactly(2))->method("debug");
		$handler = new ViolationHandler($sessions, $logger);
		$rules = new CheckConfig(30_000_000_000, 1, 2, 0, 3);
		self::assertFalse($handler->handle($player, $session, "a", $rules, 0));
		self::assertTrue($handler->handle($player, $session, "a", $rules, 1));
		$before = $player->kickReason;
		self::assertNull($before);
		$staff->grants = [];
		self::assertFalse($handler->handle($player, $session, "b", $rules, 2));
		self::assertSame(["a" => 2, "b" => 1], $session->getLevels(2));
		self::assertCount(1, $staff->messages);
		self::assertTrue($handler->handle($player, $session, "a", $rules, 3));
		self::assertSame($config->kickMessage, $player->kickReason);
	}

	public function testOnlySetBackToSupportedClearGround() : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$block = new AxisAlignedBB(0, 63, 0, 1, 64, 1);
		$world->method("getBlockCollisionBoxes")->willReturn([$block], [], [], [], [$block]);
		$sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$handler = new ViolationHandler($sessions, new \SimpleLogger());
		$player = new SimulatedPlayer("Test", $world);
		$session = $sessions->add($player);
		$rules = new CheckConfig(100, 0, 0, 1, 0);
		self::assertFalse($handler->handle($player, $session, "a", $rules, 0));
		self::assertFalse($handler->handle($player, $session, "a", $rules, 1));
		$before = $player->destination;
		self::assertNull($before);
		self::assertTrue($handler->handle($player, $session, "a", $rules, 2));
		self::assertEquals(64, $player->destination?->y);
	}
}
