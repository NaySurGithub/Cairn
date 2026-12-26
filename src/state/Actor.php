<?php

declare(strict_types=1);

namespace cairn\state;

final readonly class Actor{
	public function __construct(public int $id, public Size $size, public float $networkOffset){}
}
