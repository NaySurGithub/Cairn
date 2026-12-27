<?php

declare(strict_types=1);

namespace cairn\check\movement;

use function abs;
use function ceil;
use function max;
use function min;
use function sprintf;

final class FlyCheck{
	public const NAME = "fly-a";

	private int $airTicks = 0;
	private float $rise = 0.0;
	private float $jump = 0.0;
	private int $apex = 0;
	private float $height = 0.0;
	private int $abovePeak = 0;
	private int $suspended = 0;
	private ?float $previous = null;

	public function reset() : void{
		$this->airTicks = $this->abovePeak = $this->suspended = 0;
		$this->rise = $this->jump = 0.0;
		$this->previous = null;
	}

	public function getAirTicks() : int{
		return $this->airTicks;
	}

	public function record(float $dy, float $jump, bool $slowFalling, float $precision) : bool{
		++$this->airTicks;
		$this->rise = max(0.0, $this->rise + $dy);

		//ignoring drag gives an upper bound on the height of a jump
		if($this->jump === 0.0 || $jump > $this->jump){
			$this->jump = max(0.42, $jump);
			$this->apex = (int) ceil($this->jump / 0.08);
			$this->height = $this->apex * $this->jump - 0.04 * $this->apex * ($this->apex - 1);
		}
		if($this->rise > $this->height + 0.18 + $precision){
			++$this->abovePeak;
		}else{
			$this->abovePeak = 0;
		}

		if($this->airTicks > $this->apex + 4){
			$fall = $slowFalling ? 0.018 : min(0.45, 0.06 * ($this->airTicks - $this->apex - 3));
			if($dy > -$fall + $precision){
				++$this->suspended;
			}else{
				$this->suspended = max(0, $this->suspended - 2);
			}
		}
		$previous = $this->previous;
		$this->previous = $dy;
		//the sixth gravity step after a midair stop is still just below the suspension threshold
		if($this->suspended === 7 && $this->abovePeak < 4 && $previous !== null && $previous < 0.0 &&
			$dy < $previous - 0.04 && abs($dy - ($previous - 0.08) * 0.98) <= 0.012 + 2.0 * $precision){
			return false;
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
