<?php

declare(strict_types=1);

namespace cairn\tests\core;

use cairn\core\CairnConfig;
use cairn\core\PlayerSession;
use cairn\core\state\Position;
use cairn\platform\altay\AltayWorld;
use cairn\platform\altay\SessionManager;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class PlayerSessionTest extends TestCase{
	private function makeSession() : PlayerSession{
		return new PlayerSession(CairnConfig::fromArray(Environment::settings()), new Position(0, 64, 0, null), 0, true, 1);
	}

	public function testHistoryWrapAndSetback() : void{
		$session = $this->makeSession();
		for($i = 1; $i <= 96; ++$i){
			$session->recordMovement(new Position($i - 1, 64, 0, null), new Position($i, 64, 0, null), $i * 10, $i === 61);
		}
		self::assertNull($session->getMovements()->getAtOrBefore(329));
		self::assertEquals(33, $session->getMovements()->getAtOrBefore(330)?->x);
		self::assertEquals(63, $session->getMovements()->getAtOrBefore(639)?->x);
		self::assertEquals(96, $session->getMovements()->getAtOrBefore(1000)?->x);
		self::assertEquals(1, $session->getMovements()->getDelta(15)?->x);
		self::assertEquals(61, $session->getSetbackPosition()?->x);
	}

	public function testRetainedDeltaDoesNotChangeWhenHistoryWraps() : void{
		$session = $this->makeSession();
		$history = $session->getMovements();
		$history->record(Vector3::zero(), new Vector3(1, 2, 3), null, 1);
		$delta = $history->getDelta();
		for($i = 1; $i <= 16; ++$i){
			$history->record(Vector3::zero(), new Vector3($i, 0, 0), null, $i + 1);
		}
		self::assertEquals(new Vector3(1, 2, 3), $delta);
		self::assertEquals(new Vector3(16, 0, 0), $history->getDelta());
	}

	public function testHistoryCopiesAdjustedOriginsAndWrapsBothWindows() : void{
		$session = $this->makeSession();
		$history = $session->getMovements();
		$origin = Vector3::zero();
		for($i = 1; $i <= 130; ++$i){
			$origin->x = -$i;
			$history->record($origin, new Vector3($i, 0, 0), null, $i);
			$origin->x = 0;
			for($age = 0; $age < 16; ++$age){
				self::assertEquals($age < $i ? 2 * ($i - $age) : null, $history->getDelta($age)?->x);
			}
		}
		self::assertNull($history->getAtOrBefore(66));
		self::assertEquals(67, $history->getAtOrBefore(67)?->x);
	}

	public function testResetPreservesViolationsAndAlerts() : void{
		$session = $this->makeSession();
		$session->toggleAlerts();
		$session->recordAttack(9, 1);
		$session->recordInput(2, 1);
		$session->recordPlace(2);
		$session->recordBreak(3);
		$session->getMovements()->recordMotion(new Vector3(1, 2, 3), 10);
		self::assertEquals(2, $session->getMovements()->getMotion(12, 2)?->y);
		self::assertNull($session->getMovements()->getMotion(13, 2));
		$session->getViolations("test", 100)->record(1);
		$session->reset(new Position(10, 64, 0, null), 20);
		self::assertNull($session->getMovements()->getAtOrBefore(19));
		self::assertNull($session->getSetbackPosition());
		self::assertNull($session->getLastTargetId());
		self::assertNull($session->getLastAttackNs());
		self::assertNull($session->getLastInputTick());
		self::assertNull($session->getLastPlaceNs());
		self::assertNull($session->getLastBreakNs());
		self::assertNull($session->getMovements()->getMotion(20, 100));
		self::assertTrue($session->hasAlerts());
		self::assertSame(["test" => 1], $session->getLevels(20));
	}

	public function testWorldChangeClearsMovement() : void{
		$session = $this->makeSession();
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$session->recordMovement(new Position(0, 64, 0, null), new Position(10, 64, 0, AltayWorld::from($world)), 5, false);
		self::assertNull($session->getMovements()->getAtOrBefore(4));
		self::assertNull($session->getMovements()->getDelta());
		self::assertNull($session->getSetbackPosition());
	}

	public function testReconfigureWhileOnline() : void{
		$data = Environment::settings();
		$manager = new SessionManager(CairnConfig::fromArray($data));
		$player = new SimulatedPlayer("Tester");
		$session = $manager->add($player);
		$session->toggleAlerts();
		$session->getViolations("test", 100)->record(0);
		$data["checks"] = ["input-rate" => ["enabled" => false, "max-inputs-per-second" => 1, "decay-interval" => 30, "alert" => 1, "kick" => 0, "cancel" => 0, "setback" => 0]];
		$manager->reconfigure(CairnConfig::fromArray($data));
		self::assertTrue($session->hasAlerts());
		self::assertSame([], $session->getLevels(1));
		for($i = 0; $i < 100; ++$i){
			self::assertFalse($session->recordInput($i, $i * 100_000_000));
		}
		$manager->remove($player);
		self::assertNull($manager->get($player));
	}
}
