<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\core\movement\MovementTerrain;
use cairn\core\state\BlockState;
use cairn\core\state\Position;
use cairn\core\state\WorldView;
use pocketmine\block\Air;
use pocketmine\block\BaseFire;
use pocketmine\block\Bed;
use pocketmine\block\Cactus;
use pocketmine\block\Campfire;
use pocketmine\block\Cobweb;
use pocketmine\block\HayBale;
use pocketmine\block\Liquid;
use pocketmine\block\Magma;
use pocketmine\block\NetherPortal;
use pocketmine\block\Slime;
use pocketmine\block\SoulSand;
use pocketmine\block\SweetBerryBush;
use pocketmine\block\UnknownBlock;
use pocketmine\block\WitherRose;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\World;
use WeakMap;
use WeakReference;

final class AltayWorld implements WorldView{
	/** @var WeakReference<World> */
	private WeakReference $world;

	private function __construct(World $world){
		$this->world = WeakReference::create($world);
	}

	public static function from(World $world) : self{
		/** @var WeakMap<World, self> $worlds */
		static $worlds = new WeakMap();
		return $worlds[$world] ??= new self($world);
	}

	public function getWorld() : ?World{
		return $this->world->get();
	}

	public function isLoaded() : bool{
		return $this->world->get()?->isLoaded() ?? false;
	}

	public function isInLoadedTerrain(Position $position) : bool{
		return $this->world->get()?->isInLoadedTerrain($position) ?? false;
	}

	public function isChunkLoaded(int $x, int $z) : bool{
		return $this->world->get()?->isChunkLoaded($x, $z) ?? false;
	}

	public function getBlockAt(int $x, int $y, int $z) : ?BlockState{
		$block = $this->world->get()?->getBlockAt($x, $y, $z);
		if($block === null){
			return null;
		}
		$class = $block::class;
		if($class === Air::class){
			/** @var BlockState $air */
			static $air = new BlockState(MovementTerrain::NORMAL, air: true);
			return $air;
		}
		if($block instanceof UnknownBlock){
			return null;
		}
		if($block instanceof Liquid){
			/** @var BlockState $liquid */
			static $liquid = new BlockState(MovementTerrain::BOUNCE, hazard: true, liquid: true);
			return $liquid;
		}

		/** @var array<class-string, int> $terrainByClass */
		static $terrainByClass = [];
		$terrain = $terrainByClass[$class] ??= match(true){
			$block instanceof Slime, $block instanceof Bed,
				$class === "pocketmine\\block\\BubbleColumn" => MovementTerrain::BOUNCE,
			$block instanceof Cobweb, $block instanceof SweetBerryBush,
				$class === "pocketmine\\block\\HoneyBlock", $class === "pocketmine\\block\\PowderSnow" => MovementTerrain::CLIMBABLE,
			$block instanceof SoulSand => MovementTerrain::SLIPPERY,
			default => MovementTerrain::NORMAL
		};

		//custom blocks can change these properties without changing class
		if($terrain < MovementTerrain::CLIMBABLE){
			if($block->canClimb()){
				$terrain = MovementTerrain::CLIMBABLE;
			}elseif($terrain === MovementTerrain::NORMAL && $block->getFrictionFactor() > 0.6){
				$terrain = MovementTerrain::SLIPPERY;
			}
		}
		$solid = $block->isSolid();
		$key = ($terrain << 1) | (int) $solid;
		/** @var array<class-string, array<int, BlockState>> $states */
		static $states = [];
		return $states[$class][$key] ??= new BlockState($terrain, $solid,
			$block instanceof BaseFire || $block instanceof Magma || $block instanceof Cactus ||
				$block instanceof Campfire || $block instanceof WitherRose || $block instanceof SweetBerryBush || $block instanceof NetherPortal,
			$block instanceof HayBale || $class === "pocketmine\\block\\Scaffolding" || $class === "pocketmine\\block\\PaleMossCarpet"
		);
	}

	public function getBlockCollisionBoxes(AxisAlignedBB $box) : ?array{
		return $this->world->get()?->getBlockCollisionBoxes($box);
	}

	public function hasSupport(AxisAlignedBB $box) : ?bool{
		$world = $this->world->get();
		return $world !== null ? $world->getCollisionBlocks($box, true) !== [] : null;
	}
}
