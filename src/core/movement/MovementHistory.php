<?php

declare(strict_types=1);

namespace cairn\core\movement;

use cairn\core\state\Position;
use cairn\core\state\WorldView;
use pocketmine\math\Vector3;

final class MovementHistory{
	private const CAPACITY = 64;
	private const DELTA_CAPACITY = 16;

	/** @var Position[] */
	private array $positions;
	/** @var int[] */
	private array $times;
	/** @var Vector3[] */
	private array $origins = [];
	private int $next = 1;
	private ?Vector3 $motion = null;
	private int $receivedNs = 0;

	public function __construct(Position $spawn, int $nowNs){
		$this->positions = [$spawn];
		$this->times = [$nowNs];
	}

	public function record(Vector3 $from, Vector3 $to, ?WorldView $world, int $nowNs) : Position{
		$index = $this->next;
		$last = $this->positions[($index + self::CAPACITY - 1) % self::CAPACITY];
		//a plugin may have changed the origin since the last move
		$this->origins[$index % self::DELTA_CAPACITY] = $last->x === $from->x && $last->y === $from->y && $last->z === $from->z ?
			$last : new Vector3($from->x, $from->y, $from->z);
		$this->times[$index] = $nowNs;
		$this->next = ($index + 1) % self::CAPACITY;
		return $this->positions[$index] = Position::at($to, $world);
	}

	public function getDelta(int $age = 0) : ?Vector3{
		if($age < 0 || $age >= self::DELTA_CAPACITY){
			throw new \InvalidArgumentException("Movement age out of range");
		}
		$index = ($this->next + self::CAPACITY - 1 - $age) % self::CAPACITY;
		$from = $this->origins[$index % self::DELTA_CAPACITY] ?? null;
		return $from === null ? null : $this->positions[$index]->subtractVector($from);
	}

	public function getAtOrBefore(int $timeNs) : ?Position{
		for($i = 1; $i <= self::CAPACITY; ++$i){
			$index = ($this->next + self::CAPACITY - $i) % self::CAPACITY;
			if(!isset($this->times[$index])){
				break;
			}
			if($this->times[$index] <= $timeNs){
				return clone $this->positions[$index];
			}
		}
		return null;
	}

	public function recordMotion(Vector3 $motion, int $nowNs) : void{
		$this->motion = $motion->lengthSquared() > 0 ? clone $motion : null;
		$this->receivedNs = $nowNs;
	}

	public function getMotion(int $nowNs, int $maxAgeNs) : ?Vector3{
		if($this->motion === null || $nowNs < $this->receivedNs || $nowNs - $this->receivedNs > $maxAgeNs){
			return null;
		}
		return clone $this->motion;
	}
}
