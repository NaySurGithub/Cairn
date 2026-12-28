<?php

declare(strict_types=1);

namespace cairn\movement\velocity;

use cairn\network\TransactionQueue;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\Vector3;
use function sqrt;

final readonly class VelocitySample{
	public function __construct(
		public Position $from,
		public Vector3 $delta,
		public bool $raw,
		public bool $grounded,
		public bool $steering,
		public bool $jumping
	){}

	public function horizontal() : float{
		return sqrt($this->delta->x ** 2 + $this->delta->z ** 2);
	}

	public function isClear(Vector3 $motion, Size $size, TransactionQueue $queue, int $nowNs) : bool{
		$frame = new VelocityFrame(
			$this->from, $this->delta->x, $this->delta->y, $this->delta->z,
			$this->raw, $this->grounded, $this->steering, $this->jumping
		);
		return $frame->isClear($motion, $size, $queue, $nowNs);
	}
}
