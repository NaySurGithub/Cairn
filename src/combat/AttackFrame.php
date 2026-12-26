<?php

declare(strict_types=1);

namespace cairn\combat;

use cairn\utils\Angle;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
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

	public static function fromPacket(int $sequence, PlayerAuthInputPacket $packet, int $nowNs) : ?self{
		$position = $packet->getPosition();
		$yaw = $packet->getYaw();
		$pitch = $packet->getPitch();
		if(!is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z) ||
			!is_finite($yaw) || !is_finite($pitch) || abs($pitch) > 90.0){
			return null;
		}
		return new self($sequence, $packet->getTick(), $nowNs, $packet->getInputMode(), $packet->getInteractionMode(), clone $position, $yaw, $pitch);
	}

	public function forHitbox(PlayerAuthInputPacket $packet) : ?self{
		if($this->mode !== InputMode::TOUCHSCREEN || $this->interaction === InteractionMode::CROSSHAIR){
			return $this;
		}
		//a direct tap can land anywhere on screen. a missing interaction ray tells us nothing
		$rotation = $packet->getInteractRotation();
		if(!is_finite($rotation->x) || !is_finite($rotation->y) || abs($rotation->x) > 90.0 ||
			($rotation->x === 0.0 && $rotation->y === 0.0) ||
			(Angle::distance($rotation->y, $this->yaw) < 0.001 && abs($rotation->x - $this->pitch) < 0.001)){
			return null;
		}
		return new self($this->sequence, $this->tick, $this->timeNs, $this->mode, $this->interaction, $this->position, $rotation->y, $rotation->x);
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
		return $this->yaw === $last->yaw && $this->pitch === $last->pitch ? 0.0 :
			hypot(Angle::distance($this->yaw, $last->yaw), $this->pitch - $last->pitch);
	}
}
