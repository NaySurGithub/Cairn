<?php

declare(strict_types=1);

namespace cairn\core\state;

use pocketmine\math\AxisAlignedBB;

interface WorldView{
	public function isLoaded() : bool;

	public function isInLoadedTerrain(Position $position) : bool;

	public function isChunkLoaded(int $x, int $z) : bool;

	public function getBlockAt(int $x, int $y, int $z) : ?BlockState;

	/** @return list<AxisAlignedBB>|null */
	public function getBlockCollisionBoxes(AxisAlignedBB $box) : ?array;

	public function hasSupport(AxisAlignedBB $box) : ?bool;
}
