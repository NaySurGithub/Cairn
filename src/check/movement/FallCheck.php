<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\core\movement\FallDamage;
use cairn\core\movement\FallMovement;
use cairn\core\movement\FallTerrain;
use function abs;
use function is_finite;
use function max;
use function sprintf;

/** @internal */
abstract class FallCheck{
	private const MIN_FALL = 4.0;
	private const MAX_VERTICAL_STEP = 4.25;

	private ?FallMovement $last = null;
	private ?float $startY = null;
	private ?float $landingDrop = null;
	private bool $damageObserved = false;
	private ?float $unreportedDrop = null;
	/** @var array<int, FallDamage> */
	private array $damage = [];
	private string $measurement = "";

	public function reset() : void{
		$this->last = null;
		$this->clearDescent();
		$this->damage = [];
		$this->measurement = "";
		$this->unreportedDrop = null;
	}

	private function clearDescent() : void{
		$this->startY = $this->landingDrop = null;
		$this->damageObserved = false;
		$this->clearEvidence();
	}

	abstract protected function clearEvidence() : void;

	abstract protected function recordStep(FallMovement $last, FallMovement $movement, float $drop, float $tolerance) : bool;

	abstract protected function hasEvidence() : bool;

	abstract protected function describeEvidence() : string;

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
		//the server can register contact slightly before the feet reach the surface
		$this->damageObserved = true;
		$previous = $this->damage[$damage->tick] ?? null;
		if($previous === null || (!$previous->cancelled && $previous->amount > 0.0)){
			$this->damage[$damage->tick] = $damage;
		}
	}

	public function getUnreportedDrop() : ?float{
		return $this->unreportedDrop;
	}

	public function recordMovement(FallMovement $movement) : bool{
		$this->unreportedDrop = null;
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
				if(!$this->damageObserved && $damage === null){
					$this->unreportedDrop = $this->landingDrop;
				}
				$this->measurement = sprintf("%.3f blocks descended, %s, %s",
					$this->landingDrop, $this->describeEvidence(),
					$damage === null ? "fall damage unobserved" : sprintf("%.2f reported fall damage", $damage->amount));
			}
			$this->clearDescent();
			if($confirmed){
				return true;
			}
		}

		if($movement->terrain === FallTerrain::SUPPORTED){
			//wait for another supported frame to exclude a ledge brush or a transient collision
			if($this->startY !== null && $dy <= $tolerance && $this->hasEvidence() && $this->startY - $movement->feetY >= self::MIN_FALL){
				$this->landingDrop = $this->startY - $movement->feetY;
			}else{
				$this->clearDescent();
			}
			return false;
		}
		if($last->terrain === FallTerrain::NEAR_CONTACT && $movement->terrain === FallTerrain::CLEAR){
			//a passing ledge may have interrupted the fall even if no frame showed support
			$this->clearDescent();
		}
		if($dy > $tolerance || !$this->recordStep($last, $movement, -$dy, $tolerance)){
			$this->clearDescent();
		}else{
			$this->startY ??= $last->feetY;
		}
		return false;
	}

	public function getMeasurement() : string{
		return $this->measurement;
	}
}
