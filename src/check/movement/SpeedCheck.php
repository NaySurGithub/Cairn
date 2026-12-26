<?php

declare(strict_types=1);

namespace cairn\check\movement;

use function max;
use function sprintf;
use function sqrt;

final class SpeedCheck{
	public const NAME = "speed-a";

	private float $excess = 0.0;
	private int $overLimit = 0;
	private float $distance = 0.0;
	private float $limit = 0.0;
	private float $peakSpeed = 0.0;
	private int $carryTicks = 0;

	public function reset(bool $clearMomentum = false) : void{
		if($clearMomentum){
			$this->peakSpeed = 0.0;
			$this->carryTicks = 0;
		}
		$this->excess = 0.0;
		$this->overLimit = 0;
	}

	public function record(float $horizontalSquared, float $attribute, float $impulse, float $precision) : bool{
		//momentum can outlast a speed effect
		if($attribute >= $this->peakSpeed || $this->carryTicks === 0){
			$this->peakSpeed = $attribute;
			$this->carryTicks = 16;
		}else{
			--$this->carryTicks;
		}

		//on ordinary ground, 0.546 of the previous movement carries over
		$base = max(0.13, $this->peakSpeed) / (1.0 - 0.546);
		$this->limit = $base + 0.016 + $impulse + $precision;
		$this->distance = sqrt($horizontalSquared);
		$excess = $this->distance - $this->limit;
		if($excess <= 0.0){
			$this->excess = max(0.0, $this->excess + $excess - 0.025);
			$this->overLimit = max(0, $this->overLimit - 1);
			return false;
		}

		$this->excess += $excess;
		if(++$this->overLimit < 4 || $this->excess < 0.35){
			return false;
		}
		$this->overLimit = 0;
		$this->excess = 0.0;
		return true;
	}

	public function isWithinLimit() : bool{
		return $this->distance <= $this->limit && $this->excess === 0.0 && $this->overLimit === 0;
	}

	public function getMeasurement() : string{
		return sprintf("%.4f / %.4f blocks per tick", $this->distance, $this->limit);
	}
}
