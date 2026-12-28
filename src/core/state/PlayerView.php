<?php

declare(strict_types=1);

namespace cairn\core\state;

use pocketmine\math\Vector3;

interface PlayerView{
	public function getId() : int;

	public function getName() : string;

	public function getPosition() : Position;

	public function getOffsetPosition(Vector3 $position) : Vector3;

	public function getEyePos() : Vector3;

	public function getDirectionVector() : Vector3;

	public function getSize() : Size;

	public function isAlive() : bool;

	public function isConnected() : bool;

	public function isCreative(bool $literal = false) : bool;

	public function isSpectator() : bool;

	public function isRiding() : bool;

	public function isFlying() : bool;

	public function isSleeping() : bool;

	public function isGliding() : bool;

	public function isSwimming() : bool;

	public function isUsingItem() : bool;

	public function getSlowingItemId() : ?int;

	public function isOnGround() : bool;

	public function hasBlockCollision() : bool;

	public function hasGravity() : bool;

	public function allowsMovementChecks() : bool;

	public function allowsFallObservation() : bool;

	public function getAllowFlight() : bool;

	public function getMovementSpeed() : float;

	public function getJumpVelocity() : float;

	public function kick(string $reason) : bool;
}
