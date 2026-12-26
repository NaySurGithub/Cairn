<?php

declare(strict_types=1);

namespace cairn\tests\fixture;

use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class SimulatedWorld extends World{
	private Air $air;

	public function __construct(){
		$this->air = (new \ReflectionClass(Air::class))->newInstanceWithoutConstructor();
	}

	public function isLoaded() : bool{ return true; }

	public function isChunkLoaded(int $x, int $z) : bool{ return true; }

	public function isInLoadedTerrain(Vector3 $pos) : bool{ return true; }

	public function getBlockCollisionBoxes(AxisAlignedBB $bb) : array{ return []; }

	public function getBlockAt(int $x, int $y, int $z, bool $cached = true, bool $addToCache = true) : Block{
		return $this->air;
	}
}
