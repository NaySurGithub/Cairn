<?php

declare(strict_types=1);

namespace cairn\check\movement;

use function max;
use function sprintf;
use function sqrt;

final class NoSlowCheck{
	public const NAME = "no-slow-a";

	private const MOMENTUM_TICKS = 6;
	private const REQUIRED_TICKS = 6;

	private ?int $itemId = null;
	private int $grace = 0;
	private int $overLimit = 0;
	private float $distance = 0.0;
	private float $allowance = 0.0;
	private string $measurement = "";

	public function reset() : void{
		if($this->itemId === null){
			return;
		}
		$this->itemId = null;
		$this->clearRun();
	}

	private function clearRun() : void{
		$this->overLimit = 0;
		$this->distance = $this->allowance = 0.0;
	}

	public function record(float $horizontalSquared, float $attribute, float $precision, int $itemId) : bool{
		if($itemId !== $this->itemId){
			$this->clearRun();
			$this->itemId = $itemId;
			$this->grace = self::MOMENTUM_TICKS;
		}
		//after six ordinary ground steps less than 3% of the initial momentum remains
		if($this->grace > 0){
			--$this->grace;
			return false;
		}

		//item use scales input axes, not displacement. allow 60% of unrestricted ground speed
		//plus a margin for differences between items and coordinate rounding
		$limit = 0.60 * max(0.13, $attribute) / (1.0 - 0.546) + 0.012 + $precision;
		if($horizontalSquared <= $limit * $limit){
			$this->clearRun();
			return false;
		}

		$this->distance += sqrt($horizontalSquared);
		$this->allowance += $limit;
		if(++$this->overLimit < self::REQUIRED_TICKS){
			return false;
		}
		$this->measurement = sprintf("%.4f / %.4f blocks per tick over %d ticks, item %d",
			$this->distance / $this->overLimit, $this->allowance / $this->overLimit, $this->overLimit, $itemId);
		$this->clearRun();
		return true;
	}

	public function getMeasurement() : string{
		return $this->measurement;
	}
}
