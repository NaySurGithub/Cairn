<?php

declare(strict_types=1);

namespace cairn\core\state;

interface CorrectablePlayer extends PlayerView{
	public function getFallDistance() : float;

	public function setFallDistance(float $distance) : void;

	public function restoreFallDamage(float $distance) : ?float;

	public function teleport(Position $position) : bool;

	public function resyncMovement(Position $position) : void;
}
