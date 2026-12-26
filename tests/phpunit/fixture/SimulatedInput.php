<?php

declare(strict_types=1);

namespace cairn\tests\fixture;

use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;

final class SimulatedInput extends PlayerAuthInputPacket{
	public function __construct(
		private int $clientTick,
		private int $mode = InputMode::MOUSE_KEYBOARD,
		private float $testYaw = 0.0,
		private float $testPitch = 0.0,
		private Vector3 $testPosition = new Vector3(0, 65.62, 0),
		private float $moveX = 0.0,
		private bool $jump = false,
		private ?Vector2 $interactionRotation = null,
		private ?int $interaction = null,
		private bool $verticalCollision = false
	){}

	public function getMoveVecX() : float{
		return $this->moveX;
	}

	public function getMoveVecZ() : float{
		return 0.0;
	}

	public function getInputFlags() : BitSet{
		$flags = new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS);
		$flags->set(PlayerAuthInputFlags::START_JUMPING, $this->jump);
		$flags->set(PlayerAuthInputFlags::VERTICAL_COLLISION, $this->verticalCollision);
		return $flags;
	}

	public function getTick() : int{
		return $this->clientTick;
	}

	public function getYaw() : float{
		return $this->testYaw;
	}

	public function getPitch() : float{
		return $this->testPitch;
	}

	public function getInputMode() : int{
		return $this->mode;
	}

	public function getInteractRotation() : Vector2{
		return $this->interactionRotation ?? new Vector2($this->testPitch, $this->testYaw);
	}

	public function getInteractionMode() : int{
		return $this->interaction ?? ($this->mode === InputMode::TOUCHSCREEN ? InteractionMode::TOUCH : InteractionMode::CROSSHAIR);
	}

	public function getPosition() : Vector3{
		return $this->testPosition;
	}
}
