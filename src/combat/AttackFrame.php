<?php

declare(strict_types=1);

namespace cairn\combat;

use cairn\state\Input;
use cairn\state\InputMode;
use cairn\state\InteractionMode;
use cairn\utils\Angle;
use pocketmine\math\Vector3;
use function abs;
use function hypot;
use function is_finite;

final readonly class AttackFrame{
	public const MAX_AGE_NS = 150_000_000;

	private function __construct(
		public int $sequence,
		private int $tick,
		public int $timeNs,
		public int $mode,
		public int $interaction,
		public Vector3 $position,
		public float $yaw,
		public float $pitch
	){}

	public static function fromInput(int $sequence, Input $input, int $nowNs) : ?self{
		$position = $input->position;
		$yaw = $input->yaw;
		$pitch = $input->pitch;
		if(!is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z) ||
			!is_finite($yaw) || !is_finite($pitch) || abs($pitch) > 90.0){
			return null;
		}
		return new self($sequence, $input->tick, $nowNs, $input->mode, $input->interaction, clone $position, $yaw, $pitch);
	}

	public function forHitbox(Input $input) : ?self{
		if($this->mode !== InputMode::TOUCHSCREEN || $this->interaction === InteractionMode::CROSSHAIR){
			return $this;
		}
		//a direct tap can land anywhere on screen. a missing interaction ray tells us nothing
		$pitch = $input->interactionPitch;
		$yaw = $input->interactionYaw;
		if(!is_finite($pitch) || !is_finite($yaw) || abs($pitch) > 90.0 ||
			($pitch === 0.0 && $yaw === 0.0) ||
			(Angle::distance($yaw, $this->yaw) < 0.001 && abs($pitch - $this->pitch) < 0.001)){
			return null;
		}
		return new self($this->sequence, $this->tick, $this->timeNs, $this->mode, $this->interaction, $this->position, $yaw, $pitch);
	}

	public function usesCrosshair() : bool{
		return match($this->mode){
			InputMode::MOUSE_KEYBOARD, InputMode::GAME_PAD => $this->interaction === InteractionMode::CROSSHAIR || $this->interaction === InteractionMode::CLASSIC,
			InputMode::TOUCHSCREEN => $this->interaction === InteractionMode::CROSSHAIR,
			default => false
		};
	}

	public function follows(self $last) : bool{
		return $this->sequence === $last->sequence + 1 && $this->tick === $last->tick + 1 &&
			$this->mode === $last->mode && $this->interaction === $last->interaction &&
			$this->timeNs - $last->timeNs <= self::MAX_AGE_NS && $this->position->distanceSquared($last->position) <= 2.25;
	}

	public function turnFrom(self $last) : float{
		if($this->yaw === $last->yaw){
			return abs($this->pitch - $last->pitch);
		}
		$yaw = Angle::distance($this->yaw, $last->yaw);
		return $this->pitch === $last->pitch ? $yaw : hypot($yaw, $this->pitch - $last->pitch);
	}
}
