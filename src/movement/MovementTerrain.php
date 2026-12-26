<?php

declare(strict_types=1);

namespace cairn\movement;

use cairn\network\TransactionQueue;
use pocketmine\block\Air;
use pocketmine\block\Bed;
use pocketmine\block\Cobweb;
use pocketmine\block\Liquid;
use pocketmine\block\Slime;
use pocketmine\block\SoulSand;
use pocketmine\block\SweetBerryBush;
use pocketmine\block\UnknownBlock;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\Position;
use function floor;

final class MovementTerrain{
	public const NORMAL = 0;
	public const SLIPPERY = 1;
	public const CLIMBABLE = 2;
	public const BOUNCE = 3;
	public const UNKNOWN = 4;

	//NOTE: these blocks aren't available on all supported builds
	private const EXTRA_BLOCKS = [
		"pocketmine\\block\\BubbleColumn" => self::BOUNCE,
		"pocketmine\\block\\HoneyBlock" => self::CLIMBABLE,
		"pocketmine\\block\\PowderSnow" => self::CLIMBABLE
	];

	private function __construct(){}

	public static function inspect(Position $feet, EntitySizeInfo $size, bool $checkCeiling = false) : int{
		$world = $feet->getWorld();
		$radius = $size->getWidth() * 0.5;
		if($radius > 1.0 || $size->getHeight() > 4.0){
			return self::UNKNOWN;
		}
		$minX = (int) floor($feet->x - $radius);
		$maxX = (int) floor($feet->x + $radius);
		$minZ = (int) floor($feet->z - $radius);
		$maxZ = (int) floor($feet->z + $radius);
		$minY = (int) floor($feet->y - 0.2);
		$head = $feet->y + $size->getHeight();
		$maxY = (int) floor($head + ($checkCeiling ? 0.25 : 0.0));
		$result = self::NORMAL;
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				if(!$world->isChunkLoaded($x >> 4, $z >> 4)){
					return self::UNKNOWN;
				}
				for($y = $minY; $y <= $maxY; ++$y){
					$block = $world->getBlockAt($x, $y, $z);
					if($block::class === Air::class){
						continue;
					}
					$extra = self::EXTRA_BLOCKS[$block::class] ?? self::NORMAL;
					if($block instanceof UnknownBlock){
						return self::UNKNOWN;
					}
					if($block instanceof Slime || $block instanceof Bed || $block instanceof Liquid || $extra === self::BOUNCE){
						return self::BOUNCE;
					}
					if($checkCeiling && $y >= $head - 0.01 && $block->isSolid() && $result === self::NORMAL){
						//a low ceiling allows repeated sprint jumps
						$result = self::SLIPPERY;
					}
					if($block->canClimb() || $block instanceof Cobweb || $block instanceof SweetBerryBush ||
						$extra === self::CLIMBABLE){
						$result = self::CLIMBABLE;
					}elseif($result === self::NORMAL && ($block->getFrictionFactor() > 0.6 || $block instanceof SoulSand)){
						$result = self::SLIPPERY;
					}
				}
			}
		}
		return $result;
	}

	public static function hasUnsettledFloor(Position $feet, EntitySizeInfo $size, TransactionQueue $queue, int $nowNs) : bool{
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

	public static function hasSupport(Position $feet, EntitySizeInfo $size) : bool{
		$radius = $size->getWidth() * 0.5 + 0.01;
		$box = new AxisAlignedBB(
			$feet->x - $radius, $feet->y - 0.2, $feet->z - $radius,
			$feet->x + $radius, $feet->y + 0.05, $feet->z + $radius
		);
		return $feet->getWorld()->getCollisionBlocks($box, true) !== [];
	}
}
