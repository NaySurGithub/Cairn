<?php

declare(strict_types=1);

namespace cairn\state;

use pocketmine\math\Vector3;

final readonly class Input{
	public function __construct(
		public int $tick,
		public Vector3 $position,
		public float $yaw,
		public float $pitch,
		public int $mode,
		public int $interaction,
		public float $interactionYaw,
		public float $interactionPitch,
		public bool $steering,
		public bool $jumping,
		public ?bool $verticalContact
	){}
}
