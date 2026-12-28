<?php

declare(strict_types=1);

namespace cairn\core\combat;

use function abs;
use function count;
use function max;
use function min;
use function round;

final class RotationGcd{
	private const SAMPLE_COUNT = 24;
	private const TRIAL_COUNT = 8;
	private const MIN_COUNTS = 4;
	private const MIN_STEP = 0.006;
	private const MIN_MOUSE_STEP = 0.001;
	private const MAX_DIVISOR = 16;

	/** @var list<float> */
	private array $samples = [];
	private ?float $step = null;
	private float $tolerance = 0.0;
	private int $regular = 0;
	private bool $continuous = false;
	private bool $trial = false;

	public function isRecalibrating() : bool{
		return $this->trial && !$this->continuous;
	}

	public function getStep() : ?float{
		return $this->step;
	}

	public function reset() : void{
		$this->samples = [];
		$this->step = null;
		$this->regular = 0;
		$this->trial = false;
		$this->continuous = false;
	}

	public function record(float $yaw, float $pitch, bool $mouse = true) : bool{
		$step = $this->step;
		if($step === null){
			$this->sample($yaw, $pitch);
			return false;
		}

		$tolerance = $this->tolerance;
		if($yaw <= $tolerance && $pitch <= $tolerance){
			if($this->trial){
				$this->sample($yaw, $pitch);
			}
			return false;
		}
		$error = abs($yaw - round($yaw / $step) * $step);
		if($pitch !== 0.0){
			$error = max($error, abs($pitch - round($pitch / $step) * $step));
		}
		$regular = $error <= $tolerance;
		if($regular){
			if($this->regular >= 6){
				return false;
			}
			if(++$this->regular >= 6){
				$this->samples = [];
				$this->trial = false;
				$this->continuous = false;
				return false;
			}
		}else{
			if(!$mouse){
				//analog input can legitimately stop following a common step
				if($this->regular < 3){
					$this->reset();
					return false;
				}
				$this->regular = 0;
				return $error >= max(0.0015, $step * 0.2);
			}
			$this->regular = 0;
			$this->trial = true;
		}

		//keep collecting evidence while checking for a sensitivity change
		if($this->trial){
			$this->sample($yaw, $pitch);
		}
		return !$regular && $error >= min(0.0015, $step * 0.25) && $step === $this->step;
	}

	private function sample(float $yaw, float $pitch) : void{
		$previous = count($this->samples);
		$minimum = $this->trial ? self::MIN_MOUSE_STEP : self::MIN_STEP;
		if($yaw >= $minimum){
			$this->samples[] = $yaw;
		}
		if($pitch >= $minimum){
			$this->samples[] = $pitch;
		}
		$count = count($this->samples);
		if($count < self::SAMPLE_COUNT){
			if($this->step !== null && !$this->continuous && $previous < self::TRIAL_COUNT && $count >= self::TRIAL_COUNT){
				[, $this->continuous] = self::estimate($this->samples, true);
			}
			return;
		}

		[$step, $this->continuous] = self::estimate($this->samples, $this->step !== null);
		if($step !== null){
			$this->step = $step;
			$this->tolerance = max(min(0.0005, $step * 0.1), $step * 0.04);
			$this->regular = self::SAMPLE_COUNT;
			$this->trial = false;
		}
		$this->samples = [];
	}

	/**
	 * @param non-empty-list<float> $samples
	 * @return array{?float, bool} calibrated step and whether the trial ruled out a common step
	 */
	private static function estimate(array $samples, bool $trial) : array{
		//float rotations rarely have an exact divisor. try the largest common step first
		$smallest = min($samples);
		$largest = max($samples);
		if($smallest === $largest){
			return [null, false];
		}
		$calibrate = count($samples) >= self::SAMPLE_COUNT;
		if($calibrate && !$trial){
			//the smallest divisor-based step gives the widest range of rounded counts
			$maxCount = round($largest / ($smallest / self::MAX_DIVISOR));
			if($maxCount - round($smallest / ($largest / $maxCount)) + 1 < self::MIN_COUNTS){
				return [null, false];
			}
		}
		//a trial also needs to know if fewer distinct counts fit a new sensitivity
		$needFit = $trial;
		for($divisor = 1; $divisor <= self::MAX_DIVISOR; ++$divisor){
			$step = $smallest / $divisor;
			if($step < self::MIN_STEP){
				break;
			}
			//use the longest turn to reduce the rounding error of a single count
			$maxCount = round($largest / $step);
			$step = $largest / $maxCount;
			//even a perfect fit can't give us more distinct counts than this
			if(!$needFit && $maxCount - round($smallest / $step) + 1 < self::MIN_COUNTS){
				continue;
			}
			$fit = self::fit($samples, $step, max(0.00035, $step * 0.015));
			if($fit === null){
				continue;
			}
			if(!$calibrate){
				return [null, false];
			}
			$needFit = false;
			if($fit[1] >= self::MIN_COUNTS){
				return [$fit[0], false];
			}
		}

		if($trial){
			//even the shortest turn can span many counts. try adjacent counts instead
			$gap = $largest - $smallest;
			foreach($samples as $angle){
				$delta = $angle - $smallest;
				if($delta >= self::MIN_MOUSE_STEP && $delta < $gap){
					$gap = $delta;
				}
			}
			if($gap >= self::MIN_MOUSE_STEP){
				$step = $largest / round($largest / $gap);
				//a fixed tolerance could accept almost any angle on a fine grid
				$fit = self::fit($samples, $step, max(0.00006, $step * 0.015));
				if($fit !== null && $fit[1] >= self::MIN_COUNTS){
					return [$calibrate ? $fit[0] : null, false];
				}
			}
		}
		return [null, $needFit];
	}

	/**
	 * @param non-empty-list<float> $samples
	 * @return array{float, int}|null fitted step and number of distinct counts
	 */
	private static function fit(array $samples, float $step, float $tolerance) : ?array{
		$counts = [];
		$sum = 0.0;
		$weight = 0;
		foreach($samples as $angle){
			$n = (int) round($angle / $step);
			if($n === 0 || abs($angle - $n * $step) > $tolerance){
				return null;
			}
			$counts[$n] = true;
			$sum += $angle * $n;
			$weight += $n * $n;
		}
		return [$sum / $weight, count($counts)];
	}
}
