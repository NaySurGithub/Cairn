<?php

declare(strict_types=1);

namespace cairn\movement\velocity;

final readonly class VelocityMeasurement{
	/**
	 * @param list<float> $horizontal
	 * @param array<string, string> $violations
	 */
	public function __construct(
		public int $sentNs,
		public array $horizontal,
		public float $vertical,
		public array $violations
	){}
}
