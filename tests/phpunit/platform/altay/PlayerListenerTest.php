<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\core\CairnConfig;
use cairn\core\Profiler;
use cairn\platform\altay\AltayWorld;
use cairn\platform\altay\PlayerListener;
use cairn\platform\altay\SessionManager;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\tests\fixture\SimulatedWorld;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\Location;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\world\World;
use const PHP_INT_MAX;

final class PlayerListenerTest extends TestCase{
	public function testRotationAndWorldChangeAtSameCoordinates() : void{
		$world = new class extends World{
			public int $reads = 0;

			public function __construct(){}

			public function isLoaded() : bool{
				++$this->reads;
				return true;
			}
		};
		$player = new SimulatedPlayer("Tester", $world);
		$config = CairnConfig::fromArray(Environment::settings());
		$sessions = new SessionManager($config);
		$session = $sessions->add($player);
		$profiler = new Profiler(false);
		$listener = new PlayerListener($sessions, $profiler);
		$from = new Location(0, 64, 0, $world, 0, 0);
		$turned = new Location(0, 64, 0, $world, 90, 0);
		$before = $world->reads;
		$listener->onMove(new PlayerMoveEvent($player, $from, $turned));
		self::assertSame($before, $world->reads);
		self::assertSame([], $profiler->getReport());

		$sessions->reconfigure($config);
		$profiler->setEnabled(true);
		$to = new Location(0, 64, 0.125, $world, 90, 0);
		$listener->onMove(new PlayerMoveEvent($player, $turned, $to));
		self::assertSame(0.125, $session->getMovements()->getDelta()?->z);
		self::assertNull($session->getMovements()->getDelta(1));
		self::assertSame(0.125, $session->getSetbackPosition()?->z);
		self::assertArrayHasKey("movement", $profiler->getReport());

		$other = new SimulatedWorld();
		$player->riding = true;
		$listener->onMove(new PlayerMoveEvent($player, $to, Location::fromObject($to, $other)));
		self::assertNull($session->getMovements()->getDelta());
		self::assertNull($session->getSetbackPosition());
		self::assertSame(AltayWorld::from($other), $session->getMovements()->getAtOrBefore(PHP_INT_MAX)?->world);
	}
}
