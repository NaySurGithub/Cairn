<?php

declare(strict_types=1);

namespace cairn\combat\aim;

use cairn\network\TransactionQueue;
use pocketmine\entity\Living;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;

/** @internal */
final class TargetBox{
	private function __construct(){}

	public static function relative(Living $target, Vector3 $point, Vector3 $eyes, Vector3 $previous, Vector3 $input, float $margin) : AxisAlignedBB{
		$box = new AxisAlignedBB($point->x, $point->y, $point->z, $point->x, $point->y, $point->z);
		$size = $target->getSize();
		$offset = $target->getOffsetPosition(new Vector3(0, 0, 0))->y;
		$padding = $margin + max(abs($eyes->x), abs($eyes->y), abs($eyes->z)) / 4_194_304.0;
		$radius = $size->getWidth() * 0.5 + $padding;
		$box->expand($radius, $padding, $radius);
		//allow every combination of visible target position and eye position during this step
		$box->minX -= max($eyes->x, $previous->x, $input->x);
		$box->minY -= max($eyes->y, $previous->y, $input->y) + $offset;
		$box->minZ -= max($eyes->z, $previous->z, $input->z);
		$box->maxX -= min($eyes->x, $previous->x, $input->x);
		$box->maxY += $size->getHeight() - min($eyes->y, $previous->y, $input->y) - $offset;
		$box->maxZ -= min($eyes->z, $previous->z, $input->z);
		return $box;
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
