<?php

declare(strict_types=1);

namespace cairn\core\combat;

use function array_count_values;
use function array_sum;
use function count;
use function max;
use function min;
use function sprintf;
use function sqrt;

/** @internal */
final readonly class ClickRhythm{
	public const INTERVALS = 40;

	private function __construct(
		public float $period,
		public float $slowdown,
		public float $rms,
		public float $spread,
		public float $drift,
		public int $repeat,
		public float $agreement
	){}

	/**
	 * @param list<int> $times Cumulative input ticks, including the origin.
	 * @param list<float> $work Cumulative load predicted before each interval.
	 */
	public static function measure(array $times, array $work) : self{
		$n = count($times);
		$centre = ($n - 1) / 2;
		$mean = array_sum($times) / $n;
		$averageWork = array_sum($work) / $n;
		$xx = $n * ($n * $n - 1) / 12;
		$xt = $xw = $wt = $ww = 0.0;
		foreach($times as $i => $time){
			$x = $i - $centre;
			$t = $time - $mean;
			$w = $work[$i] - $averageWork;
			$xt += $x * $t;
			$xw += $x * $w;
			$wt += $w * $t;
			$ww += $w * $w;
		}

		//remove the linear part first. at steady load the two predictors are nearly collinear
		$period = $xt / $xx;
		$workSlope = $xw / $xx;
		$variance = $ww - $workSlope * $xw;
		$slowdown = $variance > 0.0001 ? max(0.0, min(0.6 * $period, ($wt - $workSlope * $xt) / $variance)) : 0.0;
		$errors = [];
		$low = INF;
		$high = -INF;
		$squares = 0.0;
		foreach($times as $i => $time){
			$x = $i - $centre;
			$error = $time - $mean - $period * $x - $slowdown * ($work[$i] - $averageWork - $workSlope * $x);
			$errors[] = $error;
			$low = min($low, $error);
			$high = max($high, $error);
			$squares += $error * $error;
		}

		//adjacent averages at two timescales separate tick rounding from accumulating timing errors
		$drift = max(self::deviation($errors, 4), self::deviation($errors, 8));
		[$repeat, $agreement] = self::repetition($times);
		return new self($period, $slowdown, sqrt($squares / $n), $high - $low, $drift, $repeat, $agreement);
	}

	/** @param list<float> $errors */
	private static function deviation(array $errors, int $width) : float{
		$span = 2 * $width;
		$n = count($errors) - $span;
		$sum = 0.0;
		for($i = 0; $i < $n; ++$i){
			$difference = $errors[$i + $span] - 2 * $errors[$i + $width] + $errors[$i];
			$sum += $difference * $difference;
		}
		return sqrt($sum / (2 * $n));
	}

	/**
	 * @param list<int> $times
	 * @return array{int, float}
	 */
	private static function repetition(array $times) : array{
		$gaps = [];
		$n = count($times) - 1;
		for($i = 0; $i < $n; ++$i){
			$gaps[] = $times[$i + 1] - $times[$i];
		}
		$counts = array_count_values($gaps);
		if(count($counts) === 1){
			return [1, 1.0];
		}

		//common gaps also match by chance. compare against a shuffle of the same histogram
		$pairs = 0;
		foreach($counts as $frequency){
			$pairs += $frequency * ($frequency - 1);
		}
		$chance = $pairs / ($n * ($n - 1));
		$best = 0.0;
		$period = 0;
		for($lag = 2; 3 * $lag <= $n; ++$lag){
			$misses = 0;
			for($i = $lag; $i < $n; ++$i){
				if($gaps[$i] !== $gaps[$i - $lag] && ++$misses > 2){
					continue 2;
				}
			}
			$agreement = 1.0 - $misses / (($n - $lag) * (1.0 - $chance));
			if($agreement > $best){
				$period = $lag;
				$best = $agreement;
				if($misses === 0){
					break;
				}
			}
		}
		return [$period, $best];
	}

	public function getReport() : string{
		return sprintf("%.1f CPS, phase %.3f t, drift %.3f t, load slope %.3f%s",
			20.0 / $this->period, $this->rms, $this->drift, $this->slowdown,
			$this->repeat > 0 ? sprintf(", cycle %d (%.0f%% adjusted)", $this->repeat, $this->agreement * 100.0) : "");
	}
}
