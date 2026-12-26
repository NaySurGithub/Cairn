<?php

declare(strict_types=1);

namespace cairn\movement\velocity;

use pocketmine\math\Vector3;

final class VelocityTracker{
	private ?Vector3 $motion = null;
	private int $receivedNs = 0;

	public function record(Vector3 $motion, int $nowNs) : void{
		$this->motion = $motion->lengthSquared() > 0 ? clone $motion : null;
		$this->receivedNs = $nowNs;
	}

	public function getMotion(int $nowNs, int $maxAgeNs) : ?Vector3{
		if($this->motion === null || $nowNs < $this->receivedNs || $nowNs - $this->receivedNs > $maxAgeNs){
			return null;
		}
		return clone $this->motion;
	}
}
