<?php

declare(strict_types=1);

namespace cairn\combat\aim;

use cairn\math\Angle;
use function abs;
use function atan2;
use function max;
use function min;
use function rad2deg;

final class HorizontalTracking{
	private ?int $targetId = null;
	private float $yaw = 0.0;
	private float $pitch = 0.0;
	private float $bearing = 0.0;
	private float $x = 0.0;
	private float $z = 0.0;
	private int $hits = 0;
	private int $lastTurnTick = 0;

	public function reset() : void{
		$this->targetId = null;
		$this->hits = 0;
	}

	public function getHits() : int{
		return $this->hits;
	}

	public function record(int $id, float $width, float $x, float $z, float $yaw, float $pitch, int $tick) : bool{
		//the closest point inside the hitbox moves as the player approaches
		$radius = max(0.0, $width * 0.5 - 0.12);
		$nearX = $x - max(-$radius, min($radius, $x));
		$nearZ = $z - max(-$radius, min($radius, $z));
		if($nearX === 0.0 && $nearZ === 0.0){
			$this->reset();
			return false;
		}
		$bearing = rad2deg(atan2(-$nearX, $nearZ));
		$error = Angle::distance($yaw, $bearing);
		if($error > 0.35 || $this->targetId !== $id || abs($pitch - $this->pitch) > 0.001 || $tick - $this->lastTurnTick > 60){
			$this->reset();
			if($error > 0.35){
				return false;
			}
		}else{
			$turn = Angle::distance($yaw, $this->yaw);
			$shift = Angle::distance($bearing, $this->bearing);
			if($turn < 0.1 || $shift < 0.12 || ($x - $this->x) ** 2 + ($z - $this->z) ** 2 < 0.0025){
				return false;
			}
			//a fresh turn must bring the crosshair closer than leaving the camera still
			if(Angle::distance($this->yaw, $bearing) > $error + 0.06){
				++$this->hits;
			}else{
				$this->hits = max(0, $this->hits - 1);
			}
		}
		$this->targetId = $id;
		$this->yaw = $yaw;
		$this->pitch = $pitch;
		$this->bearing = $bearing;
		$this->x = $x;
		$this->z = $z;
		$this->lastTurnTick = $tick;
		return $this->hits >= 5;
	}
}
