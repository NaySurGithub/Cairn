<?php

declare(strict_types=1);

namespace cairn\movement\fall;

/** @internal */
final readonly class FallDamage{
	public function __construct(
		public int $tick,
		public float $amount,
		public bool $cancelled = false
	){}
}
