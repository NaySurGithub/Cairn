<?php

declare(strict_types=1);

namespace cairn\movement\velocity;

use cairn\movement\MovementTerrain;
use cairn\network\TransactionQueue;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use function floor;
use function max;
use function min;
use function sqrt;

final readonly class VelocitySample{
	public function __construct(
		public Position $from,
		public Vector3 $delta,
		public bool $raw,
		public bool $grounded,
		public bool $steering,
		public bool $jumping
	){}

	public function horizontal() : float{
		return sqrt($this->delta->x ** 2 + $this->delta->z ** 2);
	}

	public function isClear(Vector3 $motion, Size $size, TransactionQueue $queue, int $nowNs) : bool{
		$from = $this->from;
		if(!$from->isValid() || $size->getWidth() > 2.0 || $size->getHeight() > 4.0 ||
			!$from->getWorld()->isInLoadedTerrain($from) || MovementTerrain::inspect($from, $size) !== MovementTerrain::NORMAL){
			return false;
		}

		//include the path the knockback would have taken even if the player didn't move
		$world = $from->getWorld();
		$radius = $size->getWidth() * 0.5 + 0.01;
		$box = new AxisAlignedBB(
			$from->x - $radius + min(0.0, $motion->x, $this->delta->x), $from->y + 0.01,
			$from->z - $radius + min(0.0, $motion->z, $this->delta->z),
			$from->x + $radius + max(0.0, $motion->x, $this->delta->x),
			$from->y + $size->getHeight() + max(0.0, $motion->y, $this->delta->y) + 0.01,
			$from->z + $radius + max(0.0, $motion->z, $this->delta->z)
		);
		$minX = (int) floor($box->minX);
		$minY = (int) floor($from->y - 0.1);
		$minZ = (int) floor($box->minZ);
		$maxX = (int) floor($box->maxX);
		$maxY = (int) floor($box->maxY);
		$maxZ = (int) floor($box->maxZ);
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				if(($x === $minX || ($x & 15) === 0) && ($z === $minZ || ($z & 15) === 0) && !$world->isChunkLoaded($x >> 4, $z >> 4)){
					return false;
				}
				for($y = $minY; $y <= $maxY; ++$y){
					if($queue->hasUnsettledBlock($x, $y, $z, $nowNs, TransactionQueue::HISTORY_NS)){
						return false;
					}
				}
			}
		}
		return $world->getBlockCollisionBoxes($box) === [];
	}
}
