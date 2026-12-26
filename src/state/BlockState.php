<?php

declare(strict_types=1);

namespace cairn\state;

final readonly class BlockState{
	public function __construct(
		public int $terrain,
		public bool $solid = false,
		public bool $hazard = false,
		public bool $fallExempt = false
	){}
}
