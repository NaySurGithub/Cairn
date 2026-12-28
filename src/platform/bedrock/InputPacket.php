<?php

declare(strict_types=1);

namespace cairn\platform\bedrock;

use cairn\core\state\Input;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;

final class InputPacket{
	public static function read(PlayerAuthInputPacket $packet, bool $hasInteractRotation = true, bool $readMovementFlags = true) : Input{
		$rotation = $hasInteractRotation ? $packet->getInteractRotation() : null;
		$flags = $readMovementFlags ? $packet->getInputFlags() : null;
		return new Input(
			$packet->getTick(), $packet->getPosition(), $packet->getYaw(), $packet->getPitch(),
			PacketValues::number($packet->getInputMode()) ?? -1, PacketValues::number($packet->getInteractionMode()) ?? -1, $rotation->y ?? 0.0, $rotation->x ?? 0.0,
			$readMovementFlags && ($packet->getMoveVecX() !== 0.0 || $packet->getMoveVecZ() !== 0.0),
			$flags?->get(PlayerAuthInputFlags::START_JUMPING) ?? false, $flags?->get(PlayerAuthInputFlags::VERTICAL_COLLISION)
		);
	}
}
