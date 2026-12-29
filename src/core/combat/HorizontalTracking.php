<?php

declare(strict_types=1);

namespace cairn\core\combat;

use function abs;
use function atan2;
use function max;
use function min;
use function rad2deg;
use function round;

final class HorizontalTracking{
	private ?int $targetId = null;
	private float $yaw = 0.0;
	private float $yawPerTick = 0.0;
	private float $pitch = 0.0;
	private float $bearing = 0.0;
	private float $x = 0.0;
	private float $z = 0.0;
	private int $hits = 0;
	private int $lastTurnTick = 0;

	public function reset() : void{
		$this->targetId = null;
		$this->yawPerTick = 0.0;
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
		return $this->recordBearing($id, $x, $z, $yaw, $pitch, $tick, $bearing, 0.35, 5);
	}

	public function recordBearing(int $id, float $x, float $z, float $yaw, ?float $pitch, int $tick, float $bearing, float $tolerance, int $required) : bool{
		$error = Angle::distance($yaw, $bearing);
		if($error > $tolerance || $this->targetId !== $id || ($pitch !== null && abs($pitch - $this->pitch) > 0.001) || $tick - $this->lastTurnTick > 60){
			$this->reset();
			if($error > $tolerance){
				return false;
			}
		}else{
			$elapsed = $tick - $this->lastTurnTick;
			if($elapsed <= 0 || Angle::distance($yaw, $this->yaw) < 0.1 || Angle::distance($bearing, $this->bearing) < 0.12 ||
				($x - $this->x) ** 2 + ($z - $this->z) ** 2 < 0.0025){
				return false;
			}
			//continuing a steady turn is neutral, only a correction adds evidence
			$predictedYaw = $this->yaw + $this->yawPerTick * $elapsed;
			if(Angle::distance($this->yaw, $bearing) <= $error + 0.06){
				$this->hits = max(0, $this->hits - 1);
			}elseif(Angle::distance($predictedYaw, $bearing) > $error + 0.06){
				++$this->hits;
			}
			$delta = $yaw - $this->yaw;
			$this->yawPerTick = ($delta - 360.0 * round($delta / 360.0)) / $elapsed;
		}
		$this->targetId = $id;
		$this->yaw = $yaw;
		$this->pitch = $pitch ?? 0.0;
		$this->bearing = $bearing;
		$this->x = $x;
		$this->z = $z;
		$this->lastTurnTick = $tick;
		return $this->hits >= $required;
	}
}
