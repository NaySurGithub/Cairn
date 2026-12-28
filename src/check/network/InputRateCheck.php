<?php

declare(strict_types=1);

namespace cairn\check\network;

use function intdiv;
use function max;
use function min;

final class InputRateCheck{
	public const NAME = "input-rate";

	private const BURST_NS = 2_000_000_000;
	private const CONFIRMATION_NS = 2_000_000_000;

	private int $intervalNs;
	private ?int $nextInputNs = null;
	private ?int $nextAcceptedNs = null;
	private ?int $overLimitSinceNs = null;
	private int $initialDebtNs = 0;
	private bool $excess = false;

	public function __construct(int $maxInputsPerSecond = 22){
		$this->intervalNs = intdiv(1_000_000_000, $maxInputsPerSecond);
	}

	public function recordInput(int $nowNs, int $jitterAllowanceNs = 0) : bool{
		$limitNs = self::BURST_NS + $jitterAllowanceNs;
		if($limitNs >= 0 && ($this->nextInputNs ?? $nowNs) <= $nowNs && ($this->nextAcceptedNs ?? $nowNs) <= $nowNs){
			$this->nextAcceptedNs = $this->nextInputNs = $nowNs + $this->intervalNs;
			$this->excess = false;
			$this->overLimitSinceNs = null;
			return false;
		}
		//a rejected input still counts towards detection, but mustn't delay a later valid input
		$acceptedNs = max($nowNs, $this->nextAcceptedNs ?? $nowNs);
		$this->excess = $acceptedNs - $nowNs > $limitNs;
		if(!$this->excess){
			$this->nextAcceptedNs = $acceptedNs + $this->intervalNs;
		}

		$debtNs = max(0, ($this->nextInputNs ?? $nowNs) - $nowNs);
		$this->nextInputNs = $nowNs + $debtNs + $this->intervalNs;
		if($debtNs <= $limitNs){
			$this->overLimitSinceNs = null;
			return false;
		}

		if($this->overLimitSinceNs === null){
			$this->overLimitSinceNs = $nowNs;
			$this->initialDebtNs = $debtNs;
			return false;
		}
		//include the rest of the initial server tick in the baseline
		if($nowNs - $this->overLimitSinceNs < 50_000_000){
			$this->initialDebtNs = max($this->initialDebtNs, $debtNs);
		}
		//the first input in a new batch may arrive after the queue has partly drained
		if($nowNs - $this->overLimitSinceNs < self::CONFIRMATION_NS || $debtNs <= $this->initialDebtNs){
			return false;
		}

		$this->overLimitSinceNs = $nowNs;
		$this->initialDebtNs = min($debtNs, $limitNs + self::CONFIRMATION_NS);
		$this->nextInputNs = $nowNs + $this->initialDebtNs + $this->intervalNs;
		return true;
	}

	public function isExcess() : bool{
		return $this->excess;
	}
}
