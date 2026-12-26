<?php

declare(strict_types=1);

namespace cairn\movement\fall;

/** @internal */
final readonly class FallMovement{
	public function __construct(
		public int $tick,
		public float $feetY,
		public int $receivedNs,
		public FallTerrain $terrain,
		public ?bool $verticalCollision = null,
		public bool $eligible = true
	){}
}
