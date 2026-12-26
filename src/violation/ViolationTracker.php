<?php

declare(strict_types=1);

namespace cairn\violation;

use function intdiv;
use function max;

final class ViolationTracker{
	private int $level = 0;
	private int $lastViolationNs = 0;
	private ?int $lastAlertNs = null;

	public function __construct(private int $decayIntervalNs){}

	public function getLevel(int $nowNs) : int{
		return max(0, $this->level - intdiv($nowNs - $this->lastViolationNs, $this->decayIntervalNs));
	}

	public function record(int $nowNs) : int{
		$this->level = $this->getLevel($nowNs) + 1;
		$this->lastViolationNs = $nowNs;
		return $this->level;
	}

	public function shouldAlert(int $nowNs, int $cooldownNs) : bool{
		if($this->lastAlertNs !== null && $nowNs - $this->lastAlertNs < $cooldownNs){
			return false;
		}
		$this->lastAlertNs = $nowNs;
		return true;
	}
}
