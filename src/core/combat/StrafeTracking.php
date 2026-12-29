<?php

declare(strict_types=1);

namespace cairn\core\combat;

use function abs;
use function count;
use function sprintf;
use function sqrt;

final class StrafeTracking{
	private int $matches = 0;
	private int $lastTick = 0;
	private int $lastNs = 0;
	private float $gain = 0.0;
	private float $jerk = 0.0;
	private int $reaction = 0;
	private int $lag = 0;
	private string $report = "waiting for reversal";

	public function getReport() : string{
		return $this->report;
	}

	/**
	 * @param list<int> $indices
	 * @param list<int> $ticks
	 * @param list<float> $strafe signed change in bearing caused by the attacker alone
	 * @param list<float> $errors
	 * @param list<float> $turns
	 */
	public function evaluate(array $indices, array $ticks, array $strafe, array $errors, array $turns, int $nowNs, float $gain, int $lag, float $best, float $rms) : ?string{
		$first = $indices[0];
		$end = $indices[count($indices) - 1];
		if($nowNs - $this->lastNs > 10_000_000_000 || $nowNs < $this->lastNs){
			$this->matches = 0;
		}
		if($this->matches > 0 && $ticks[$first - 3] <= $this->lastTick){
			return null;
		}

		$left = $right = $overshoots = 0;
		$energy = $jerk = $travel = $aligned = 0.0;
		$reaction = null;
		foreach($indices as $i){
			$v = $turns[$i];
			$energy += $v * $v;
			$jerk += ($v - 2 * $turns[$i - 1] + $turns[$i - 2]) ** 2;
			$step = $strafe[$i];
			$left += (int) ($step < -0.5);
			$right += (int) ($step > 0.5);
			$travel += abs($step);
			if($step * $v > 0.0){
				$aligned += abs($step);
			}
			//measure a crossing during the turn, before either actor moves again
			if($errors[$i] * $v > 0.0 && abs($v) > abs($errors[$i]) + 0.3){
				++$overshoots;
			}
			if($reaction === null && abs($step) > 0.5 && abs($strafe[$i - 2]) > 0.5 &&
				($step * $strafe[$i - 1] < 0.0 || abs($strafe[$i - 1]) <= 0.5) &&
				$step * $strafe[$i - 2] < 0.0 && $step * $turns[$i - 1] < -0.1){
				$reaction = self::reaction($i, $end, $ticks, $strafe, $turns);
			}
		}
		if($reaction === null || $left < 3 || $right < 3 || $travel < 16.0 || $energy < 12.8){
			$this->report = "insufficient lateral reversals";
			return null;
		}
		$jerk = sqrt($jerk / $energy);
		$alignment = $aligned / $travel;
		$this->report = sprintf("strafe %.2f, overshoots %d, jerk %.2f, reversal %dt, gain %.3f, fit %.3f", $alignment, $overshoots, $jerk, $reaction, $gain, $best);
		if($alignment < 0.65 || $overshoots > 1 || $jerk > 0.48 || $reaction > 4 ||
			$lag > 1 || $gain < 0.1 || $gain > 1.05 || $best < 0.94 || $rms > 0.45){
			return null;
		}
		if($this->matches === 0 || $lag !== $this->lag || abs($reaction - $this->reaction) > 1 ||
			abs($gain - $this->gain) > 0.2 * $this->gain || abs($jerk - $this->jerk) > 0.14){
			$this->matches = 0;
			$this->gain = $gain;
			$this->jerk = $jerk;
			$this->reaction = $reaction;
			$this->lag = $lag;
		}
		$this->lastTick = $ticks[$end];
		$this->lastNs = $nowNs;
		$this->report .= ", " . ++$this->matches . "/3";
		if($this->matches < 3){
			return null;
		}
		$this->matches = 0;
		return "repeated strafe tracking, " . $this->report;
	}

	/**
	 * @param list<int> $ticks
	 * @param list<float> $strafe
	 * @param list<float> $turns
	 */
	private static function reaction(int $start, int $end, array $ticks, array $strafe, array $turns) : ?int{
		for($i = $start; $i <= $end && $i <= $start + 5; ++$i){
			if($ticks[$i] !== $ticks[$start] + $i - $start || $strafe[$i] * $strafe[$start] <= 0.0){
				break;
			}
			if($turns[$i] * $strafe[$start] > 0.1){
				return $i - $start;
			}
		}
		return null;
	}
}
