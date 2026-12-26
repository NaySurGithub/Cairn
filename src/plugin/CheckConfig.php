<?php

declare(strict_types=1);

namespace cairn\plugin;

final readonly class CheckConfig{
	public function __construct(
		public int $decayIntervalNs,
		public int $alert,
		public int $cancel,
		public int $setback,
		public int $kick
	){}
}
