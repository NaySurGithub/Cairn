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
	private const MIN_STEP = 0.006;
	private const MAX_DIVISOR = 16;

	/** @var list<float> */
	private array $samples = [];
	private ?float $step = null;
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
		if($this->step === null){
			$this->sample($yaw, $pitch);
			return false;
		}

		$step = $this->step;
		$tolerance = max(0.0005, $step * 0.04);
		if($yaw <= $tolerance && $pitch <= $tolerance){
			return false;
		}
		$error = max(abs($yaw - round($yaw / $step) * $step), abs($pitch - round($pitch / $step) * $step));
		$regular = $error <= $tolerance;
		if($regular){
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
				//few distinct counts can still be consistent with a new sensitivity
				$this->continuous = self::estimate($this->samples, 1) === null;
			}
			return;
		}

		$step = self::estimate($this->samples, 4);
		if($step !== null){
			$this->step = $step;
			$this->regular = self::SAMPLE_COUNT;
			$this->trial = false;
			$this->continuous = false;
		}elseif($this->step !== null){
			$this->continuous = self::estimate($this->samples, 1) === null;
		}
		$this->samples = [];
	}

	/** @param non-empty-list<float> $samples */
	private static function estimate(array $samples, int $minCounts) : ?float{
		//float rotations rarely have an exact divisor. try the largest common step first
		$smallest = min($samples);
		$largest = max($samples);
		if($minCounts > 1){
			//the smallest possible step gives the widest range of rounded counts
			$maxCount = round($largest / ($smallest / self::MAX_DIVISOR));
			if($maxCount - round($smallest / ($largest / $maxCount)) + 1 < $minCounts){
				return null;
			}
		}
		for($divisor = 1; $divisor <= self::MAX_DIVISOR; ++$divisor){
			$step = $smallest / $divisor;
			if($step < self::MIN_STEP){
				break;
			}
			//use the longest turn to reduce the rounding error of a single count
			$maxCount = round($largest / $step);
			$step = $largest / $maxCount;
			//even a perfect fit can't give us more distinct counts than this
			if($minCounts > 1 && $maxCount - round($smallest / $step) + 1 < $minCounts){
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
			if(count($counts) >= $minCounts){
				return $sum / $weight;
			}
		}
		return null;
	}
}
