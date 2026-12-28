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
	private float $baseLimit = 0.0;
	private int $carryTicks = 0;

	public function reset(bool $clearMomentum = false) : void{
		if($clearMomentum && $this->carryTicks !== 0){
			$this->peakSpeed = 0.0;
			$this->carryTicks = 0;
		}
		if($this->excess !== 0.0 || $this->overLimit !== 0){
			$this->excess = 0.0;
			$this->overLimit = 0;
		}
	}

	public function record(float $horizontalSquared, float $attribute, float $impulse, float $precision) : bool{
		//momentum can outlast a speed effect
		if($this->carryTicks === 0 || $attribute > $this->peakSpeed){
			$this->peakSpeed = $attribute;
			//on ordinary ground, 0.546 of the previous movement carries over
			$this->baseLimit = max(0.13, $attribute) / (1.0 - 0.546) + 0.016;
			$this->carryTicks = 16;
		}elseif($attribute === $this->peakSpeed){
			$this->carryTicks = 16;
		}else{
			--$this->carryTicks;
		}

		$this->limit = $this->baseLimit + $impulse + $precision;
		$this->distance = sqrt($horizontalSquared);
		$excess = $this->distance - $this->limit;
		if($excess <= 0.0){
			if($this->excess > 0.0){
				$this->excess = max(0.0, $this->excess + $excess - 0.025);
			}
			if($this->overLimit > 0){
				--$this->overLimit;
			}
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
