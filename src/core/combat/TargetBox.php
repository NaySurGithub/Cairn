<?php

declare(strict_types=1);

namespace cairn\core\combat;

use cairn\core\network\TransactionQueue;
use cairn\core\state\Actor;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use function abs;
use function max;
use function min;

/** @internal */
final class TargetBox{
	private function __construct(){}

	public static function relative(Actor $target, Vector3 $point, Vector3 $eyes, Vector3 $previous, Vector3 $input, float $margin) : AxisAlignedBB{
		$size = $target->size;
		$offset = $target->networkOffset;
		$padding = $margin + max(abs($eyes->x), abs($eyes->y), abs($eyes->z)) / 4_194_304.0;
		$radius = $size->getWidth() * 0.5 + $padding;
		//allow every combination of visible target position and eye position during this step
		return new AxisAlignedBB(
			$point->x - $radius - max($eyes->x, $previous->x, $input->x),
			$point->y - $padding - (max($eyes->y, $previous->y, $input->y) + $offset),
			$point->z - $radius - max($eyes->z, $previous->z, $input->z),
			$point->x + $radius - min($eyes->x, $previous->x, $input->x),
			$point->y + $padding + ($size->getHeight() - min($eyes->y, $previous->y, $input->y) - $offset),
			$point->z + $radius - min($eyes->z, $previous->z, $input->z)
		);
	}

	public static function includeHistory(AxisAlignedBB $box, Vector3 $point, TransactionQueue $queue, int $id, int $nowNs) : bool{
		$history = $queue->getActorBounds($id, $nowNs, TransactionQueue::HISTORY_NS);
		if($history === null){
			return false;
		}
		$box->minX += min(0.0, $history->minX - $point->x);
		$box->minY += min(0.0, $history->minY - $point->y);
		$box->minZ += min(0.0, $history->minZ - $point->z);
		$box->maxX += max(0.0, $history->maxX - $point->x);
		$box->maxY += max(0.0, $history->maxY - $point->y);
		$box->maxZ += max(0.0, $history->maxZ - $point->z);
		return true;
	}
}
