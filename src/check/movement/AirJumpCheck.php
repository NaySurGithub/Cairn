<?php

declare(strict_types=1);

namespace cairn\check\movement;

use function abs;
use function sprintf;

final class AirJumpCheck{
	public const NAME = "air-jump-a";

	private ?float $previous = null;
	private ?float $launch = null;
	private float $from = 0.0;
	private float $to = 0.0;

	public function reset() : void{
		$this->previous = $this->launch = null;
	}

	public function isPending() : bool{
		return $this->launch !== null;
	}

	public function record(float $dy, float $jump, float $precision) : bool{
		$last = $this->previous;
		$this->previous = $dy;
		$launch = $this->launch;
		$this->launch = null;

		//a fresh impulse should be followed by the first gravity step of a jump
		$tolerance = 0.012 + 2.0 * $precision;
		if($launch !== null && abs($dy - ($launch - 0.08) * 0.98) <= $tolerance){
			return true;
		}
		if($last !== null && $dy - $last > 0.04 && abs($dy - $jump) <= $tolerance){
			$this->launch = $dy;
			$this->from = $last;
			$this->to = $dy;
		}
		return false;
	}

	public function getMeasurement() : string{
		return sprintf("%+.3f to %+.3f blocks/tick", $this->from, $this->to);
	}
}
