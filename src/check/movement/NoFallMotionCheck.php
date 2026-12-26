<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\movement\fall\FallMovement;
use cairn\movement\fall\FallTerrain;
use function abs;
use function sprintf;

final class NoFallMotionCheck extends FallCheck{
	public const NAME = "no-fall-b";

	private const MIN_GRAVITY_STEPS = 3;
	private const RECOVERY_STEPS = 2;
	private const MIN_CAP_STEPS = 5;

	private ?float $previous = null;
	private int $gravitySteps = 0;
	private int $recovery = 0;
	private float $before = 0.0;
	private float $after = 0.0;
	private int $capSteps = 0;
	private float $cap = 0.0;
	private bool $confirmed = false;

	protected function clearEvidence() : void{
		$this->previous = null;
		$this->gravitySteps = $this->recovery = $this->capSteps = 0;
		$this->confirmed = false;
	}

	protected function recordStep(FallMovement $last, FallMovement $movement, float $drop, float $tolerance) : bool{
		if($last->terrain !== FallTerrain::CLEAR || $movement->terrain !== FallTerrain::CLEAR){
			return $drop > $tolerance;
		}
		if($this->confirmed){
			return $drop > $tolerance;
		}
		$previous = $this->previous;
		$this->previous = $drop;
		if($previous === null){
			return $drop > $tolerance;
		}

		//the last displacement into the floor can be arbitrarily short, so only compare clear steps
		$expected = ($previous + 0.08) * 0.98;
		$error = $expected - $drop;
		if(abs($error) <= $tolerance){
			++$this->gravitySteps;
			$this->capSteps = 0;
			if($this->recovery > 0 && --$this->recovery === 0){
				$this->confirmed = true;
			}
			return true;
		}

		$established = $this->gravitySteps >= self::MIN_GRAVITY_STEPS;
		$this->gravitySteps = $this->recovery = 0;
		if($established && $previous >= 0.45 && $error > 0.30 + $tolerance && $drop >= 0.0 && $drop < $previous * 0.55){
			$this->before = $previous;
			$this->after = $drop;
			$this->recovery = self::RECOVERY_STEPS;
			$this->capSteps = 0;
			return true;
		}

		//a real fall also approaches constant speed as drag catches up with gravity
		if($error > 2.0 * $tolerance && $drop >= 0.25 && abs($drop - $previous) < $tolerance){
			if($established){
				$this->cap = $previous;
				$this->capSteps = 1;
			}elseif($this->capSteps > 0 && abs($drop - $this->cap) < $tolerance){
				$this->confirmed = ++$this->capSteps >= self::MIN_CAP_STEPS;
			}else{
				$this->capSteps = 0;
			}
		}else{
			$this->capSteps = 0;
		}
		return $drop > $tolerance;
	}

	protected function hasEvidence() : bool{
		return $this->confirmed;
	}

	protected function describeEvidence() : string{
		return $this->capSteps > 0 ?
			sprintf("descent capped at %.3f blocks/tick for %d steps", $this->cap, $this->capSteps) :
			sprintf("descent reset from %.3f to %.3f blocks/tick", $this->before, $this->after);
	}
}
