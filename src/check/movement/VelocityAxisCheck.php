<?php

declare(strict_types=1);

namespace cairn\check\movement;

use function abs;
use function max;
use function sprintf;

final class VelocityAxisCheck{
	public const HORIZONTAL = "velocity-a";
	public const VERTICAL = "velocity-b";

	private int $lastNs = 0;
	private int $streak = 0;
	private int $measured = 0;
	private float $expected = 0.0;
	private float $actual = 0.0;

	public function record(float $expected, float $actual, float $tolerance, int $nowNs) : bool{
		++$this->measured;
		$delta = $actual - $expected;
		if($nowNs - $this->lastNs > 30_000_000_000 || ($this->actual - $this->expected) * $delta <= 0.0){
			$this->streak = 0;
		}
		$this->lastNs = $nowNs;
		$this->expected = $expected;
		$this->actual = $actual;
		$excess = abs($delta) - $tolerance;
		if($excess <= 0.0){
			$this->streak = 0;
			return false;
		}

		//near the precision limit require independent hits in the same direction
		$required = match(true){
			$excess >= max(0.10, $expected * 0.35) => 1,
			$excess >= max(0.01, $expected * 0.05) => 2,
			default => 4
		};
		if(++$this->streak < $required){
			return false;
		}
		$this->streak = 0;
		return true;
	}

	public function getMeasurement() : string{
		return sprintf("%.6f / %.6f (%+.3f%%)", $this->actual, $this->expected, 100.0 * ($this->actual / $this->expected - 1.0));
	}

	public function getReport() : string{
		return $this->measured === 0 ? "no sample" : $this->getMeasurement() . ", " . $this->measured . " measured";
	}
}
