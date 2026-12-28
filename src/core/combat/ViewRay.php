<?php

declare(strict_types=1);

namespace cairn\core\combat;

use pocketmine\math\AxisAlignedBB;

/** @internal */
final class ViewRay{
	private function __construct(){}

	public static function isForward(AxisAlignedBB $box, float $yaw, float $pitch) : bool{
		$yaw = deg2rad($yaw);
		$pitch = deg2rad($pitch);
		$x = -sin($yaw) * cos($pitch);
		$y = -sin($pitch);
		$z = cos($yaw) * cos($pitch);
		return max($box->minX * $x, $box->maxX * $x) + max($box->minY * $y, $box->maxY * $y) +
			max($box->minZ * $z, $box->maxZ * $z) > 0.0;
	}

	/** Smallest uniform expansion in blocks for which the forward ray intersects the box. */
	public static function expansion(AxisAlignedBB $box, float $yaw, float $pitch) : float{
		$yaw = deg2rad($yaw);
		$pitch = deg2rad($pitch);
		$flat = cos($pitch);
		$x = -sin($yaw) * $flat;
		$y = -sin($pitch);
		$z = cos($yaw) * $flat;
		$lx = $x < 0.0 ? -$box->maxX : $box->minX;
		$ly = $y < 0.0 ? -$box->maxY : $box->minY;
		$lz = $z < 0.0 ? -$box->maxZ : $box->minZ;
		$hx = $x < 0.0 ? -$box->minX : $box->maxX;
		$hy = $y < 0.0 ? -$box->minY : $box->maxY;
		$hz = $z < 0.0 ? -$box->minZ : $box->maxZ;
		$x = abs($x);
		$y = abs($y);
		$z = abs($z);

		//after reflecting negative axes, every entry time must precede every exit time
		//(lo_i - r) / d_i <= (hi_j + r) / d_j. solve for r without dividing by a zero component
		return max(0.0, -$hx, -$hy, -$hz,
			$x + $y > 1.0e-12 ? max($lx * $y - $hy * $x, $ly * $x - $hx * $y) / ($x + $y) : 0.0,
			$x + $z > 1.0e-12 ? max($lx * $z - $hz * $x, $lz * $x - $hx * $z) / ($x + $z) : 0.0,
			$y + $z > 1.0e-12 ? max($ly * $z - $hz * $y, $lz * $y - $hy * $z) / ($y + $z) : 0.0);
	}
}
