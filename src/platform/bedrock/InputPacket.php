<?php

declare(strict_types=1);

namespace cairn\platform\bedrock;

use cairn\state\Input;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;

final class InputPacket{
	public static function read(PlayerAuthInputPacket $packet) : Input{
		$rotation = $packet->getInteractRotation();
		$flags = $packet->getInputFlags();
		return new Input(
			$packet->getTick(), $packet->getPosition(), $packet->getYaw(), $packet->getPitch(),
			PacketValues::number($packet->getInputMode()) ?? -1, PacketValues::number($packet->getInteractionMode()) ?? -1, $rotation->y, $rotation->x,
			$packet->getMoveVecX() !== 0.0 || $packet->getMoveVecZ() !== 0.0,
			$flags->get(PlayerAuthInputFlags::START_JUMPING), $flags->get(PlayerAuthInputFlags::VERTICAL_COLLISION)
		);
	}
}
