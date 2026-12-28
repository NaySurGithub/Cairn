<?php

declare(strict_types=1);

namespace cairn\check\world;

use function intdiv;
use function is_finite;
use function max;

final class NukerCheck{
	public const NAME = "nuker-a";

	private ?int $tick = null;
	private ?int $startNs = null;
	private ?int $startTick = null;
	private int $x = 0;
	private int $y = 0;
	private int $z = 0;
	private bool $finished = false;

	public function reset() : void{
		$this->tick = $this->startNs = null;
	}

	public function beginInput(int $tick) : void{
		if($this->tick !== null && $tick !== $this->tick + 1){
			$this->reset();
		}
		$this->tick = $tick;
	}

	public function abort() : void{
		$this->startNs = null;
	}

	public function start(int $x, int $y, int $z, int $nowNs) : void{
		if($this->startNs !== null && !$this->finished && $this->matches($x, $y, $z)){
			return;
		}
		$this->mark($x, $y, $z, $nowNs, false);
	}

	private function matches(int $x, int $y, int $z) : bool{
		return $this->x === $x && $this->y === $y && $this->z === $z;
	}

	private function mark(int $x, int $y, int $z, int $nowNs, bool $finished) : void{
		$this->x = $x;
		$this->y = $y;
		$this->z = $z;
		$this->startNs = $nowNs;
		$this->startTick = $this->tick;
		$this->finished = $finished;
	}

	/** Returns the available mining ticks, or null without a reliable starting point. */
	public function predict(int $x, int $y, int $z, int $nowNs) : ?int{
		$ticks = null;
		if($this->startNs !== null && $this->startTick !== null && $this->tick !== null && $nowNs >= $this->startNs &&
			$this->matches($x, $y, $z) !== $this->finished){
			//a different block may have been started immediately after the previous prediction
			$ticks = max($this->tick - $this->startTick, intdiv($nowNs - $this->startNs + 49_999_999, 50_000_000));
		}
		$this->mark($x, $y, $z, $nowNs, true);
		return $ticks;
	}

	public static function isTooFast(?int $ticks, float $minimumTicks) : bool{
		//give the client both boundary ticks and round the required time down
		return $ticks !== null && is_finite($minimumTicks) && $ticks + 2 < (int) $minimumTicks;
	}
}
