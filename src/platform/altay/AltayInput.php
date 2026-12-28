<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\state\Input;
use cairn\state\InputMode;
use cairn\state\InteractionMode;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;

final class AltayInput{
	public static function read(PlayerAuthInputPacket $packet, bool $velocity, bool $observeFall) : Input{
		$flags = $velocity || $observeFall ? $packet->getInputFlags() : null;
		$mode = $packet->getInputMode();
		$interaction = $packet->getInteractionMode();
		//only a direct tap can have a separate interaction ray
		$ray = $mode === InputMode::TOUCHSCREEN && $interaction !== InteractionMode::CROSSHAIR ? $packet->getInteractRotation() : null;
		return new Input(
			$packet->getTick(), $packet->getPosition(), $packet->getYaw(), $packet->getPitch(),
			$mode, $interaction, $ray->y ?? 0.0, $ray->x ?? 0.0,
			$velocity && ($packet->getMoveVecX() !== 0.0 || $packet->getMoveVecZ() !== 0.0),
			$velocity && $flags->get(PlayerAuthInputFlags::START_JUMPING),
			$flags?->get(PlayerAuthInputFlags::VERTICAL_COLLISION)
		);
	}
}
