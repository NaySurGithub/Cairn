<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\movement\fall\FallDamage;
use cairn\movement\fall\FallMovement;
use cairn\movement\fall\FallTerrain;
use function abs;
use function is_finite;
use function max;
use function sprintf;

final class NoFallCheck{
	public const NAME = "no-fall-a";

	private const MIN_FALL = 4.0;
	private const MIN_CLAIM_TICKS = 3;
	private const MIN_CLAIM_DROP = 0.6;
	private const MIN_CLAIM_STEP = 0.1;
	private const MAX_VERTICAL_STEP = 4.25;

	private ?FallMovement $last = null;
	private ?float $startY = null;
	private int $claimTicks = 0;
	private float $claimDrop = 0.0;
	private ?float $landingDrop = null;
	/** @var array<int, FallDamage> */
	private array $damage = [];
	private string $measurement = "";

	public function reset() : void{
		$this->last = null;
		$this->clearDescent();
		$this->damage = [];
		$this->measurement = "";
	}

	private function clearDescent() : void{
		$this->startY = $this->landingDrop = null;
		$this->claimTicks = 0;
		$this->claimDrop = 0.0;
	}

	public function recordDamage(FallDamage $damage) : void{
		$last = $this->last;
		if($last === null || !is_finite($damage->amount) || $damage->amount < 0.0){
			return;
		}
		//damage can fire inside the movement handler, before the frame gets to the check
		$ahead = $damage->tick >= $last->tick ? $damage->tick - $last->tick : -1;
		if($ahead !== 1 && ($ahead !== 0 || $this->landingDrop === null)){
			return;
		}
		$previous = $this->damage[$damage->tick] ?? null;
		if($previous === null || (!$previous->cancelled && $previous->amount > 0.0)){
			$this->damage[$damage->tick] = $damage;
		}
	}

	public function recordMovement(FallMovement $movement) : bool{
		$last = $this->last;
		if(!$movement->eligible || $movement->terrain === FallTerrain::UNKNOWN ||
			$movement->tick < 0 || $movement->receivedNs < 0 || !is_finite($movement->feetY) ||
			($last !== null && ($movement->tick <= $last->tick || $movement->receivedNs < $last->receivedNs))){
			$this->reset();
			return false;
		}
		$this->last = $movement;
		if($last === null){
			return false;
		}
		$dy = $movement->feetY - $last->feetY;
		$tolerance = 0.02 + max(abs($movement->feetY), abs($last->feetY)) / 8_388_608.0;
		if($movement->tick - $last->tick !== 1 || abs($dy) > self::MAX_VERTICAL_STEP + $tolerance){
			$this->clearDescent();
			$this->damage = [];
			return false;
		}
		$damage = $this->damage[$last->tick] ?? null;
		unset($this->damage[$last->tick]);

		if($this->landingDrop !== null){
			$confirmed = $movement->terrain === FallTerrain::SUPPORTED && abs($dy) <= $tolerance &&
				($damage === null || (!$damage->cancelled && $damage->amount > 0.0));
			if($confirmed){
				$this->measurement = sprintf("%.3f blocks descended, %d unsupported vertical collisions across %.3f blocks, %s",
					$this->landingDrop, $this->claimTicks, $this->claimDrop,
					$damage === null ? "fall damage unobserved" : sprintf("%.2f reported fall damage", $damage->amount));
			}
			$this->clearDescent();
			if($confirmed){
				return true;
			}
		}

		if($movement->terrain === FallTerrain::SUPPORTED){
			//wait for another supported frame to exclude a ledge brush or a transient collision
			if($this->startY !== null && $dy <= $tolerance && $this->claimTicks >= self::MIN_CLAIM_TICKS &&
				$this->claimDrop >= self::MIN_CLAIM_DROP && $this->startY - $movement->feetY >= self::MIN_FALL){
				$this->landingDrop = $this->startY - $movement->feetY;
			}else{
				$this->clearDescent();
			}
			return false;
		}
		if($dy >= -$tolerance){
			$this->clearDescent();
			return false;
		}
		if($last->terrain === FallTerrain::NEAR_CONTACT && $movement->terrain === FallTerrain::CLEAR){
			//a passing ledge may have interrupted the fall even if no frame showed support
			$this->clearDescent();
		}
		$this->startY ??= $last->feetY;
		if($movement->verticalCollision === true && $movement->terrain === FallTerrain::CLEAR &&
			$last->terrain === FallTerrain::CLEAR && -$dy >= max(self::MIN_CLAIM_STEP, 2.0 * $tolerance)){
			++$this->claimTicks;
			$this->claimDrop -= $dy;
		}
		return false;
	}

	public function getMeasurement() : string{
		return $this->measurement;
	}
}
