<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\movement\MovementTerrain;
use cairn\state\BlockState;
use cairn\state\Position;
use cairn\state\WorldView;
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
	/** @var WeakMap<World, self>|null */
	private static ?WeakMap $worlds = null;
	/** @var WeakReference<World> */
	private WeakReference $world;

	private function __construct(World $world){
		$this->world = WeakReference::create($world);
	}

	public static function from(World $world) : self{
		self::$worlds ??= new WeakMap();
		return self::$worlds[$world] ??= new self($world);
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
		if($block === null || $block instanceof UnknownBlock){
			return null;
		}
		if($block::class === Air::class){
			/** @var BlockState|null $air */
			static $air = null;
			return $air ??= new BlockState(MovementTerrain::NORMAL, air: true);
		}
		if($block instanceof Liquid){
			/** @var BlockState|null $liquid */
			static $liquid = null;
			return $liquid ??= new BlockState(MovementTerrain::BOUNCE, hazard: true, liquid: true);
		}
		$terrain = match(true){
			$block instanceof Slime, $block instanceof Bed,
				$block::class === "pocketmine\\block\\BubbleColumn" => MovementTerrain::BOUNCE,
			$block->canClimb(), $block instanceof Cobweb, $block instanceof SweetBerryBush,
				$block::class === "pocketmine\\block\\HoneyBlock", $block::class === "pocketmine\\block\\PowderSnow" => MovementTerrain::CLIMBABLE,
			$block->getFrictionFactor() > 0.6, $block instanceof SoulSand => MovementTerrain::SLIPPERY,
			default => MovementTerrain::NORMAL
		};
		$hazard = $block instanceof BaseFire || $block instanceof Magma ||
			$block instanceof Cactus || $block instanceof Campfire || $block instanceof WitherRose ||
			$block instanceof SweetBerryBush || $block instanceof NetherPortal;
		return new BlockState($terrain, $block->isSolid(), $hazard, $block instanceof HayBale ||
			$block::class === "pocketmine\\block\\Scaffolding" || $block::class === "pocketmine\\block\\PaleMossCarpet");
	}

	public function getBlockCollisionBoxes(AxisAlignedBB $box) : ?array{
		return $this->world->get()?->getBlockCollisionBoxes($box);
	}

	public function hasSupport(AxisAlignedBB $box) : ?bool{
		$world = $this->world->get();
		return $world !== null ? $world->getCollisionBlocks($box, true) !== [] : null;
	}
}
