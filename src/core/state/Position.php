<?php

declare(strict_types=1);

namespace cairn\core\state;

use pocketmine\math\Vector3;
use function is_finite;

final class Position extends Vector3{
	public function __construct(float|int $x, float|int $y, float|int $z, public readonly ?WorldView $world){
		parent::__construct($x, $y, $z);
	}

	public static function at(Vector3 $point, ?WorldView $world) : self{
		return new self($point->x, $point->y, $point->z, $world);
	}

	public function isValid() : bool{
		return $this->world !== null && $this->world->isLoaded() && is_finite($this->x) && is_finite($this->y) && is_finite($this->z);
	}

	public function getWorld() : WorldView{
		return $this->world ?? throw new \LogicException("No world for this position");
	}

	public function asPosition() : self{
		return clone $this;
	}
}
