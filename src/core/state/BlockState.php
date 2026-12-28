<?php

declare(strict_types=1);

namespace cairn\core\state;

final readonly class BlockState{
	public function __construct(
		public int $terrain,
		public bool $solid = false,
		public bool $hazard = false,
		public bool $fallExempt = false,
		public bool $liquid = false,
		public bool $air = false,
		public ?int $minimumBreakTicks = null
	){}
}
