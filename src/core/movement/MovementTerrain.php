<?php

declare(strict_types=1);

namespace cairn\core\movement;

use cairn\core\network\TransactionQueue;
use cairn\core\state\Position;
use cairn\core\state\Size;
use pocketmine\math\AxisAlignedBB;
use function floor;

final class MovementTerrain{
	public const NORMAL = 0;
	public const SLIPPERY = 1;
	public const CLIMBABLE = 2;
	public const BOUNCE = 3;
	public const UNKNOWN = 4;

	private function __construct(){}

	public static function inspect(Position $feet, Size $size, bool $checkCeiling = false) : int{
		$world = $feet->getWorld();
		$radius = $size->getWidth() * 0.5;
		$height = $size->getHeight();
		if($radius > 1.0 || $height > 4.0){
			return self::UNKNOWN;
		}
		$minX = (int) floor($feet->x - $radius);
		$maxX = (int) floor($feet->x + $radius);
		$minZ = (int) floor($feet->z - $radius);
		$maxZ = (int) floor($feet->z + $radius);
		$minY = (int) floor($feet->y - 0.2);
		$head = $feet->y + $height;
		$maxY = (int) floor($head + ($checkCeiling ? 0.25 : 0.0));
		$result = self::NORMAL;
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				//only the first column in each chunk needs a load check
				if(($x === $minX || ($x & 15) === 0) && ($z === $minZ || ($z & 15) === 0) && !$world->isChunkLoaded($x >> 4, $z >> 4)){
					return self::UNKNOWN;
				}
				for($y = $minY; $y <= $maxY; ++$y){
					$block = $world->getBlockAt($x, $y, $z);
					if($block === null){
						return self::UNKNOWN;
					}
					$terrain = $block->terrain;
					if($terrain === self::BOUNCE){
						return self::BOUNCE;
					}
					if($terrain > $result){
						$result = $terrain;
					}
					if($checkCeiling && $y >= $head - 0.01 && $block->solid && $result === self::NORMAL){
						//a low ceiling allows repeated sprint jumps
						$result = self::SLIPPERY;
					}
				}
			}
		}
		return $result;
	}

	public static function hasUnsettledFloor(Position $feet, Size $size, TransactionQueue $queue, int $nowNs) : bool{
		$radius = $size->getWidth() * 0.5;
		$maxX = (int) floor($feet->x + $radius);
		$maxZ = (int) floor($feet->z + $radius);
		$y = (int) floor($feet->y + 0.01);
		for($x = (int) floor($feet->x - $radius); $x <= $maxX; ++$x){
			for($z = (int) floor($feet->z - $radius); $z <= $maxZ; ++$z){
				if($queue->hasUnsettledBlock($x, $y - 1, $z, $nowNs) || $queue->hasUnsettledBlock($x, $y, $z, $nowNs)){
					return true;
				}
			}
		}
		return false;
	}

	public static function hasSupport(Position $feet, Size $size) : bool{
		$radius = $size->getWidth() * 0.5 + 0.01;
		$box = new AxisAlignedBB(
			$feet->x - $radius, $feet->y - 0.2, $feet->z - $radius,
			$feet->x + $radius, $feet->y + 0.05, $feet->z + $radius
		);
		return $feet->getWorld()->hasSupport($box) !== false;
	}
}
