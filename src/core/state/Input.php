<?php

declare(strict_types=1);

namespace cairn\core\state;

use pocketmine\math\Vector3;

final readonly class Input{
	public const MODE_MOUSE_KEYBOARD = 1;
	public const MODE_TOUCHSCREEN = 2;
	public const MODE_GAME_PAD = 3;

	public const INTERACTION_CROSSHAIR = 1;
	public const INTERACTION_CLASSIC = 2;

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
