<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use cairn\state\Input;
use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\LE;
use pmmp\encoding\VarInt;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags as Flags;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use function ord;
use function strlen;
use function substr_compare;

final class PacketReader{
	private const TRANSITIONS = (1 << Flags::HANDLED_TELEPORT) | (1 << Flags::IN_CLIENT_PREDICTED_VEHICLE) |
		(1 << Flags::START_SWIMMING) | (1 << Flags::START_GLIDING) | (1 << Flags::START_FLYING) |
		(1 << Flags::START_CRAWLING) | (1 << Flags::START_USING_ITEM);

	//delta, five absent optionals, analogue input, camera orientation and raw movement
	private const TAIL_BYTES = 12 + 5 + 8 + 12 + 8;

	private static function payload(string $raw, int $packetId) : ?ByteBufferReader{
		$in = new ByteBufferReader($raw);
		return VarInt::readUnsignedInt($in) === $packetId ? $in : null;
	}

	/** @return array{int, Vector3}|null */
	public static function actorPosition(string $raw) : ?array{
		try{
			$in = self::payload($raw, MoveActorAbsolutePacket::NETWORK_ID);
			if($in === null){
				return null;
			}
			$id = VarInt::readUnsignedLong($in);
			//flags, position and three rotation bytes
			if($in->getUnreadLength() !== 1 + 12 + 3){
				return null;
			}
			Byte::readUnsigned($in);
			return [$id, new Vector3(LE::readFloat($in), LE::readFloat($in), LE::readFloat($in))];
		}catch(DataDecodeException){
			return null;
		}
	}

	public static function timestamp(string $raw) : ?int{
		if(strlen($raw) !== 10 || ord($raw[0]) !== NetworkStackLatencyPacket::NETWORK_ID){
			return null;
		}
		$in = new ByteBufferReader($raw);
		Byte::readUnsigned($in);
		return LE::readUnsignedLong($in);
	}

	/** Leave other layouts and state transitions to the proxy's full packet decoder. */
	public static function movement(string $raw, int $protocol, ?Vector3 $previous = null) : ?Input{
		if($protocol !== ProtocolInfo::PROTOCOL_1_26_50 && $protocol !== ProtocolInfo::PROTOCOL_1_26_60 &&
			$protocol !== ProtocolInfo::PROTOCOL_1_26_70){
			return null;
		}
		try{
			$in = self::payload($raw, PlayerAuthInputPacket::NETWORK_ID);
			if($in === null){
				return null;
			}
			$pitch = LE::readFloat($in);
			$yaw = LE::readFloat($in);
			$px = LE::readFloat($in);
			$py = LE::readFloat($in);
			$pz = LE::readFloat($in);
			$x = LE::readFloat($in);
			$z = LE::readFloat($in);
			LE::readFloat($in); //head yaw
			$flags = self::readFlags($in);
			if($flags === null || ($flags & self::TRANSITIONS) !== 0){
				return null;
			}
			$mode = VarInt::readUnsignedInt($in);
			$play = VarInt::readUnsignedInt($in);
			$interaction = VarInt::readSignedInt($in);
			if(InputMode::tryFrom($mode) === null || $play !== PlayMode::NORMAL->value || InteractionMode::tryFrom($interaction) === null){
				return null;
			}
			$interactionPitch = LE::readFloat($in);
			$interactionYaw = LE::readFloat($in);
			$tick = VarInt::readUnsignedLong($in);
			if($in->getUnreadLength() !== self::TAIL_BYTES || substr_compare($raw, "\0\0\0\0\0", $in->getOffset() + 12, 5) !== 0){
				return null;
			}
			$position = $previous !== null && $previous->x === $px && $previous->y === $py && $previous->z === $pz ?
				$previous : new Vector3($px, $py, $pz);
			return new Input($tick, $position, $yaw, $pitch, $mode, $interaction, $interactionYaw, $interactionPitch,
				$x !== 0.0 || $z !== 0.0, ($flags & (1 << Flags::START_JUMPING)) !== 0, ($flags & (1 << Flags::VERTICAL_COLLISION)) !== 0);
		}catch(DataDecodeException){
			return null;
		}
	}

	private static function readFlags(ByteBufferReader $in) : ?int{
		$count = VarInt::readUnsignedInt($in);
		if($count > Flags::NUMBER_OF_FLAGS){
			return null;
		}
		$flags = 0;
		for($i = 0; $i < $count; ++$i){
			$flag = VarInt::readSignedInt($in);
			if($flag < 0 || $flag >= 64 || ($flags & (1 << $flag)) !== 0){
				return null;
			}
			$flags |= 1 << $flag;
		}
		return $flags;
	}
}
