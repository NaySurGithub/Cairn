<?php

declare(strict_types=1);

namespace cairn\movement;

use pocketmine\math\Vector3;

final class MovementHistory{
	private const CAPACITY = 16;

	/** @var Vector3[] */
	private array $deltas = [];
	private int $next = 0;

	public function record(Vector3 $from, Vector3 $to) : void{
		$delta = $this->deltas[$this->next] ??= Vector3::zero();
		$delta->x = $to->x - $from->x;
		$delta->y = $to->y - $from->y;
		$delta->z = $to->z - $from->z;
		$this->next = ($this->next + 1) % self::CAPACITY;
	}

	public function getDelta(int $age = 0) : ?Vector3{
		if($age < 0 || $age >= self::CAPACITY){
			throw new \InvalidArgumentException("Movement age out of range");
		}
		$index = ($this->next + self::CAPACITY - 1 - $age) % self::CAPACITY;
		return isset($this->deltas[$index]) ? clone $this->deltas[$index] : null;
	}
}
