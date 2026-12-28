<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\core\movement\MovementTerrain;
use cairn\core\state\BlockState;
use cairn\platform\altay\AltayWorld;
use cairn\tests\fixture\SimulatedWorld;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\block\HayBale;
use pocketmine\block\Ice;
use pocketmine\block\Opaque;
use pocketmine\block\Slime;
use pocketmine\block\SweetBerryBush;
use pocketmine\block\UnknownBlock;
use pocketmine\block\Water;
use pocketmine\world\World;

final class AltayWorldTest extends TestCase{
	public function testChangingPropertiesOnTheSameBlock() : void{
		$block = new class extends Opaque{
			public bool $solid = true;
			public bool $climbable = false;
			public float $friction = 0.6;

			public function __construct(){}

			public function isSolid() : bool{ return $this->solid; }

			public function canClimb() : bool{ return $this->climbable; }

			public function getFrictionFactor() : float{ return $this->friction; }
		};
		$world = $this->createStub(World::class);
		$world->method("getBlockAt")->willReturn($block);
		$view = AltayWorld::from($world);
		$original = $view->getBlockAt(0, 64, 0);
		self::assertEquals(new BlockState(MovementTerrain::NORMAL, solid: true), $original);
		$block->solid = false;
		self::assertEquals(new BlockState(MovementTerrain::NORMAL), $view->getBlockAt(0, 64, 0));
		$block->friction = 0.61;
		self::assertEquals(new BlockState(MovementTerrain::SLIPPERY), $view->getBlockAt(0, 64, 0));
		$block->climbable = true;
		self::assertEquals(new BlockState(MovementTerrain::CLIMBABLE), $view->getBlockAt(0, 64, 0));
		$block->solid = true;
		$block->climbable = false;
		$block->friction = 0.6;
		self::assertSame($original, $view->getBlockAt(0, 64, 0));
	}

	public function testBlockReplacementAtSameCoordinates() : void{
		$world = $this->createStub(World::class);
		$world->method("getBlockAt")->willReturn(
			(new \ReflectionClass(Air::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(Water::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(Ice::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(Slime::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(HayBale::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(SweetBerryBush::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(UnknownBlock::class))->newInstanceWithoutConstructor()
		);
		$view = AltayWorld::from($world);
		self::assertEquals(new BlockState(MovementTerrain::NORMAL, air: true), $view->getBlockAt(1, 2, 3));
		self::assertEquals(new BlockState(MovementTerrain::BOUNCE, hazard: true, liquid: true), $view->getBlockAt(1, 2, 3));
		self::assertEquals(new BlockState(MovementTerrain::SLIPPERY, solid: true), $view->getBlockAt(1, 2, 3));
		self::assertEquals(new BlockState(MovementTerrain::BOUNCE, solid: true), $view->getBlockAt(1, 2, 3));
		self::assertEquals(new BlockState(MovementTerrain::NORMAL, solid: true, fallExempt: true), $view->getBlockAt(1, 2, 3));
		self::assertEquals(new BlockState(MovementTerrain::CLIMBABLE, hazard: true), $view->getBlockAt(1, 2, 3));
		self::assertNull($view->getBlockAt(1, 2, 3));
	}

	public function testWorldLifetime() : void{
		$world = new SimulatedWorld();
		$view = AltayWorld::from($world);
		self::assertSame($view, AltayWorld::from($world));
		self::assertTrue($view->getBlockAt(0, 64, 0)?->air);
		unset($world);
		self::assertFalse($view->isLoaded());
		self::assertNull($view->getBlockAt(0, 64, 0));
	}
}
