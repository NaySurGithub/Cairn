<?php

declare(strict_types=1);

namespace cairn\core\state;

final readonly class Size{
	public function __construct(private float $height, private float $width){}

	public function getHeight() : float{
		return $this->height;
	}

	public function getWidth() : float{
		return $this->width;
	}
}
