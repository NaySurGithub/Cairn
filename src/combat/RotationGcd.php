<?php

declare(strict_types=1);

namespace cairn\combat;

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
		return !$regular && $error >= 0.0015 && $step === $this->step;
	}

	private function sample(float $yaw, float $pitch) : void{
		$previous = count($this->samples);
		if($yaw >= self::MIN_STEP){
			$this->samples[] = $yaw;
		}
		if($pitch >= self::MIN_STEP){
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
			$this->tolerance = max(0.0005, $step * 0.04);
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
		if($calibrate){
			//the smallest possible step gives the widest range of rounded counts
			$maxCount = round($largest / ($smallest / self::MAX_DIVISOR));
			$calibrate = $maxCount - round($smallest / ($largest / $maxCount)) + 1 >= self::MIN_COUNTS;
			if(!$calibrate && !$trial){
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
			$tolerance = max(0.00035, $step * 0.015);
			$counts = [];
			$sum = 0.0;
			$weight = 0;
			foreach($samples as $angle){
				$n = (int) round($angle / $step);
				if(abs($angle - $n * $step) > $tolerance){
					continue 2;
				}
				$counts[$n] = true;
				$sum += $angle * $n;
				$weight += $n * $n;
			}
			if(!$calibrate){
				return [null, false];
			}
			$needFit = false;
			if(count($counts) >= self::MIN_COUNTS){
				return [$sum / $weight, false];
			}
		}
		return [null, $needFit];
	}
}
