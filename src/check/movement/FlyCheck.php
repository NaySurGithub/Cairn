<?php

declare(strict_types=1);

namespace cairn\check\movement;

use function ceil;
use function max;
use function min;
use function sprintf;

final class FlyCheck{
	public const NAME = "fly-a";

	private int $airTicks = 0;
	private float $rise = 0.0;
	private float $jump = 0.0;
	private int $abovePeak = 0;
	private int $suspended = 0;

	public function reset() : void{
		$this->airTicks = $this->abovePeak = $this->suspended = 0;
		$this->rise = $this->jump = 0.0;
	}

	public function getAirTicks() : int{
		return $this->airTicks;
	}

	public function record(float $dy, float $jump, bool $slowFalling, float $precision) : bool{
		++$this->airTicks;
		$this->jump = max($this->jump, 0.42, $jump);
		$this->rise = max(0.0, $this->rise + $dy);

		//ignoring drag gives an upper bound on the height of a jump
		$apex = (int) ceil($this->jump / 0.08);
		$height = $apex * $this->jump - 0.04 * $apex * ($apex - 1);
		if($this->rise > $height + 0.18 + $precision){
			++$this->abovePeak;
		}else{
			$this->abovePeak = 0;
		}

		if($this->airTicks > $apex + 4){
			$fall = $slowFalling ? 0.018 : min(0.45, 0.06 * ($this->airTicks - $apex - 3));
			if($dy > -$fall + $precision){
				++$this->suspended;
			}else{
				$this->suspended = max(0, $this->suspended - 2);
			}
		}
		if($this->abovePeak >= 4 || $this->suspended >= 7){
			$this->abovePeak = $this->suspended = 0;
			return true;
		}
		return false;
	}

	public function getMeasurement() : string{
		return sprintf("%d airborne ticks, %.3f blocks of ascent", $this->airTicks, $this->rise);
	}
}
