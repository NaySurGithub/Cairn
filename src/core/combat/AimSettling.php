<?php

declare(strict_types=1);

namespace cairn\core\combat;

use function abs;
use function count;
use function max;
use function min;
use function round;
use function sprintf;

/** Compare short bursts of camera movement independently of horizontal actor interpolation. */
final class AimSettling{
	private const LENGTH = 16;

	/** @var array<int, float> */
	private array $pitch = [];
	/** @var array<int, float> */
	private array $yaw = [];
	/** @var array<int, bool> */
	private array $towards = [];
	private int $cursor = 0;
	private int $firstSampleNs = 0;
	private int $lastMatchNs = 0;
	private float $previousStep = 0.0;
	private int $hits = 0;
	private int $evaluated = 0;
	private int $samples = 0;
	private int $moving = 0;
	private int $ends = 0;
	private int $firstStop = 0;
	private int $alignedEnds = 0;
	private int $verticalEnds = 0;
	private int $opposed = 0;
	private int $left = 0;
	private int $right = 0;
	private float $endPitch = 0.0;

	public function clear(bool $keepAttacks = false) : void{
		$this->moving = $this->ends = $this->verticalEnds = $this->alignedEnds = $this->opposed = $this->left = $this->right = 0;
		$this->endPitch = 0.0;
		$this->cursor = $this->evaluated = $this->samples = 0;
		$this->hits = $keepAttacks ? min(2, $this->hits) : 0;
		$this->pitch = $this->yaw = $this->towards = [];
	}

	public function record(float $turn, float $pitch, bool $towards, int $nowNs) : void{
		if(abs($pitch) > 2.0 || abs($turn) > 12.0){
			//a flick interrupts the camera trace but the engagement can continue
			$this->clear(true);
			return;
		}
		if($this->samples === 0){
			$this->firstSampleNs = $nowNs;
		}
		if(abs($turn) < 0.001 && abs($pitch) < 0.001){
			if($this->moving >= 2){
				$this->recordStop();
			}
			$this->moving = 0;
		}else{
			++$this->moving;
		}
		$this->pitch[$this->cursor] = $pitch;
		$this->yaw[$this->cursor] = $turn;
		$this->towards[$this->cursor] = $towards;
		$this->cursor = ($this->cursor + 1) % self::LENGTH;
		++$this->samples;
	}

	//look for a consistent final correction even when the preceding turn changes direction
	private function recordStop() : void{
		$last = ($this->cursor + self::LENGTH - 1) % self::LENGTH;
		$previous = ($this->cursor + self::LENGTH - 2) % self::LENGTH;
		$p = $this->pitch[$last];
		//a sub-step vertical correction may round to zero while horizontal motion continues
		$vertical = abs($p) >= 0.05;
		$small = abs($p) <= 1.0 && ($vertical || abs($this->yaw[$last]) > 0.1);
		if(!$small || ($vertical && $this->endPitch * $p < 0.0) || $this->ends >= 12 || $this->samples - $this->firstStop > 80){
			$this->endPitch = 0.0;
			$this->ends = $this->verticalEnds = $this->alignedEnds = $this->opposed = $this->left = $this->right = 0;
		}
		if(!$small){
			return;
		}
		if($this->ends === 0){
			$this->firstStop = $this->samples;
		}
		++$this->ends;
		if($vertical){
			$this->endPitch = $p;
			++$this->verticalEnds;
			$this->opposed += (int) ($p * $this->pitch[$previous] < -0.02);
		}
		if($this->towards[$last]){
			++$this->alignedEnds;
			$this->left += (int) ($this->yaw[$last] < -0.1);
			$this->right += (int) ($this->yaw[$last] > 0.1);
		}
	}

	/** @return array{bool, string}|null */
	public function attack(int $nowNs) : ?array{
		++$this->hits;
		if($this->hits < 3 || count($this->pitch) < self::LENGTH || $this->samples - $this->evaluated < 3){
			return null;
		}
		$this->evaluated = $this->samples;
		if(abs($nowNs - $this->firstSampleNs - ($this->samples - 1) * 50_000_000) > 200_000_000){
			$this->clear();
			return null;
		}

		if($this->ends >= 10 && $this->verticalEnds >= 6 && $this->alignedEnds * 5 >= $this->ends * 4 &&
			$this->opposed >= 3 && $this->left >= 2 && $this->right >= 2 && $this->hits >= 6){
			$detail = sprintf("%d/%d aligned stops, %d vertical reversals", $this->alignedEnds, $this->ends, $this->opposed);
			$this->clear();
			return [true, $detail];
		}

		//group adjacent inputs so that a pause between clicks doesn't look like braking
		$groups = [0.0, 0.0, 0.0, 0.0];
		$step = 2.0;
		$active = $both = $aligned = 0;
		$sum = $horizontal = 0.0;
		for($j = 0; $j < self::LENGTH; ++$j){
			$i = ($this->cursor + $j) % self::LENGTH;
			$v = $this->pitch[$i];
			$h = abs($this->yaw[$i]);
			$horizontal += $h;
			if(abs($v) < 0.001){
				continue;
			}
			if($sum * $v < 0.0){
				return null;
			}
			$sum += $v;
			++$active;
			$step = min($step, abs($v));
			$groups[$j >> 2] += abs($v);
			if($h > 0.001){
				++$both;
				$aligned += (int) $this->towards[$i];
				$step = min($step, $h);
			}
		}
		$travel = abs($sum);
		if($active < 7 || $both < 6 || $aligned < 4 || $horizontal < 1.5 || $travel < 2.4 ||
			$step < 0.01 || $step > 0.5 || $groups[3] < 0.1){
			return null;
		}
		$ratio = ($groups[2] + $groups[3]) / $travel;
		if($ratio < 0.18 || $ratio > 0.45 || $groups[0] < $groups[3] + 0.3 ||
			$groups[1] > $groups[0] + 0.45 || $groups[2] > $groups[1] + 0.45 || $groups[3] > $groups[2] + 0.45){
			return null;
		}
		$epsilon = max(0.0005, $step * 0.01);
		foreach($this->pitch as $i => $v){
			$h = abs($this->yaw[$i]);
			if(abs($v - round($v / $step) * $step) > $epsilon || abs($h - round($h / $step) * $step) > $epsilon){
				return null;
			}
		}

		$confirmed = $this->previousStep > 0.0 && abs($this->previousStep - $step) <= $epsilon &&
			$nowNs - $this->lastMatchNs <= 5_000_000_000;
		$this->previousStep = $step;
		$this->lastMatchNs = $nowNs;
		$this->clear();
		return [$confirmed, sprintf("coupled braking, %d turns, %d aligned, %.2f deg, tail %.2f", $both, $aligned, $travel, $ratio)];
	}
}
