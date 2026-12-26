<?php

declare(strict_types=1);

namespace cairn\movement;

use cairn\state\Position;
use cairn\state\WorldView;
use pocketmine\math\Vector3;

final class PositionHistory{
	private const CAPACITY = 64;

	/** @var Position[] */
	private array $positions = [];
	/** @var int[] */
	private array $times = [];
	private int $next = 0;

	public function record(Position $position, int $nowNs) : Position{
		return $this->recordPoint($position, $position->world, $nowNs);
	}

	public function recordPoint(Vector3 $position, ?WorldView $world, int $nowNs) : Position{
		$snapshot = Position::at($position, $world);
		$this->positions[$this->next] = $snapshot;
		$this->times[$this->next] = $nowNs;
		$this->next = ($this->next + 1) % self::CAPACITY;
		return $snapshot;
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
}
