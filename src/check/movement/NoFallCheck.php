<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\core\movement\FallMovement;
use cairn\core\movement\FallTerrain;
use function max;
use function sprintf;

final class NoFallCheck extends FallCheck{
	public const NAME = "no-fall-a";

	private const MIN_CLAIM_TICKS = 3;
	private const MIN_CLAIM_DROP = 0.6;
	private const MIN_CLAIM_STEP = 0.1;

	private int $claimTicks = 0;
	private float $claimDrop = 0.0;

	protected function clearEvidence() : void{
		$this->claimTicks = 0;
		$this->claimDrop = 0.0;
	}

	protected function recordStep(FallMovement $last, FallMovement $movement, float $drop, float $tolerance) : bool{
		if($drop <= $tolerance){
			return false;
		}
		if($movement->verticalCollision === true && $movement->terrain === FallTerrain::CLEAR &&
			$last->terrain === FallTerrain::CLEAR && $drop >= max(self::MIN_CLAIM_STEP, 2.0 * $tolerance)){
			++$this->claimTicks;
			$this->claimDrop += $drop;
		}
		return true;
	}

	protected function hasEvidence() : bool{
		return $this->claimTicks >= self::MIN_CLAIM_TICKS && $this->claimDrop >= self::MIN_CLAIM_DROP;
	}

	protected function describeEvidence() : string{
		return sprintf("%d unsupported vertical collisions across %.3f blocks", $this->claimTicks, $this->claimDrop);
	}
}
