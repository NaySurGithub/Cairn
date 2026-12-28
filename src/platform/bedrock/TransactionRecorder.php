<?php

declare(strict_types=1);

namespace cairn\platform\bedrock;

use cairn\core\network\TransactionQueue;
use cairn\core\PlayerSession;
use cairn\core\state\Attribute;
use cairn\core\state\EffectIds;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\CameraAimAssistPacket;
use pocketmine\network\mcpe\protocol\CameraInstructionPacket;
use pocketmine\network\mcpe\protocol\ChangeDimensionPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\CorrectPlayerMovePredictionPacket;
use pocketmine\network\mcpe\protocol\MobEffectPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MoveActorDeltaPacket;
use pocketmine\network\mcpe\protocol\MovementEffectPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\RespawnPacket;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\SetPlayerGameTypePacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistActionType;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\network\mcpe\protocol\UpdateAttributesPacket;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\network\mcpe\protocol\UpdatePlayerGameTypePacket;
use pocketmine\network\mcpe\protocol\UpdateSubChunkBlocksPacket;

final class TransactionRecorder{
	private const BLOCK_RADIUS = 12.0;

	/** @param \Closure(AddPlayerPacket) : int $playerUniqueId */
	public function __construct(private \Closure $playerUniqueId, private bool $sameActorIds = false){}

	public static function watches(int $id) : bool{
		/** @var array<int, true>|null $ids */
		static $ids = null;
		if($ids === null){
			$ids = [];
			foreach([
				AddActorPacket::class,
				AddPlayerPacket::class,
				CameraAimAssistPacket::class,
				CameraInstructionPacket::class,
				ChangeDimensionPacket::class,
				CorrectPlayerMovePredictionPacket::class,
				MobEffectPacket::class,
				MoveActorAbsolutePacket::class,
				MoveActorDeltaPacket::class,
				MovementEffectPacket::class,
				MovePlayerPacket::class,
				RemoveActorPacket::class,
				RespawnPacket::class,
				SetActorDataPacket::class,
				SetActorMotionPacket::class,
				SetPlayerGameTypePacket::class,
				StartGamePacket::class,
				UpdateAbilitiesPacket::class,
				UpdateAttributesPacket::class,
				UpdateBlockPacket::class,
				UpdatePlayerGameTypePacket::class,
				UpdateSubChunkBlocksPacket::class,
			] as $class){
				if(class_exists($class)){
					$ids[$class::NETWORK_ID] = true;
				}
			}
		}
		return isset($ids[$id]);
	}

	public static function classify(ClientboundPacket $packet) : Vector3|false|null{

		if($packet instanceof MoveActorAbsolutePacket || $packet instanceof MovePlayerPacket ||
			$packet instanceof AddPlayerPacket || $packet instanceof AddActorPacket){
			if($packet instanceof MovePlayerPacket && $packet->mode === MovePlayerPacket::MODE_PITCH){
				return false;
			}
			$pos = $packet->position;
			return new Vector3($pos->x, $pos->y, $pos->z);
		}elseif($packet instanceof SetActorDataPacket){
			if(!isset($packet->metadata[EntityMetadataProperties::BOUNDING_BOX_HEIGHT]) &&
				!isset($packet->metadata[EntityMetadataProperties::BOUNDING_BOX_WIDTH]) &&
				!isset($packet->metadata[EntityMetadataProperties::SCALE])){
				return false;
			}
		}elseif(!$packet instanceof MoveActorDeltaPacket && !$packet instanceof RemoveActorPacket &&
			!$packet instanceof SetActorMotionPacket && !$packet instanceof MobEffectPacket &&
			!$packet instanceof UpdateAttributesPacket && !$packet instanceof SetPlayerGameTypePacket &&
			!$packet instanceof UpdatePlayerGameTypePacket && !$packet instanceof UpdateBlockPacket &&
			!$packet instanceof UpdateSubChunkBlocksPacket && !$packet instanceof ChangeDimensionPacket &&
			!$packet instanceof MovementEffectPacket && !$packet instanceof UpdateAbilitiesPacket &&
			!$packet instanceof CameraAimAssistPacket && !$packet instanceof CameraInstructionPacket && !$packet instanceof StartGamePacket &&
			!$packet instanceof RespawnPacket && !$packet instanceof CorrectPlayerMovePredictionPacket){
			return false;
		}
		return null;
	}

	public function collect(PlayerSession $session, ClientboundPacket $packet, ?Vector3 $position, int $nowNs) : bool{
		if($position !== null){
			if($packet instanceof MoveActorAbsolutePacket || $packet instanceof MovePlayerPacket){
				return $this->recordPosition($session, $packet->actorRuntimeId, $position, $nowNs);
			}
			if($packet instanceof AddPlayerPacket || $packet instanceof AddActorPacket){
				$id = $packet->actorRuntimeId;
				if($id === $session->actorId){
					return $this->recordPosition($session, $id, $position, $nowNs);
				}
				$session->getTransactions()->registerActor(
					$packet instanceof AddActorPacket ? $packet->actorUniqueId : ($this->playerUniqueId)($packet),
					$id
				);
				return $session->recordActor($id, $position);
			}
		}
		$queue = $session->getTransactions();
		if($packet instanceof MoveActorDeltaPacket){
			$x = $packet->xPos;
			$y = $packet->yPos;
			$z = $packet->zPos;
			if($x === null && $y === null && $z === null){
				return $queue->hasChanges();
			}
			$id = $packet->actorRuntimeId;
			if($x === null || $y === null || $z === null){
				$base = $queue->getSentActor($id);
				if($base === null){
					return $queue->hasChanges();
				}
				$x ??= $base->x;
				$y ??= $base->y;
				$z ??= $base->z;
			}
			$this->recordPosition($session, $id, new Vector3($x, $y, $z), $nowNs);
		}elseif($packet instanceof RemoveActorPacket){
			$queue->removeActor($packet->actorUniqueId, $this->sameActorIds);
		}else{
			$this->record($session, $queue, $packet, $nowNs);
		}
		return $queue->hasChanges();
	}

	public function recordPosition(PlayerSession $session, int $id, Vector3 $position, int $nowNs) : bool{
		if($id !== $session->actorId){
			return $session->recordActor($id, $position);
		}
		$session->resetCombat();
		$session->getFallObservation()?->reset();
		$session->getVelocityChecks()?->discard();
		$movement = $session->getMovementChecks();
		if($movement !== null && !$movement->getSetback()->awaitsPosition()){
			$movement->synchronize($nowNs);
		}
		$session->getTransactions()->changes()->correction = $position;
		return true;
	}

	private function recordBlock(PlayerSession $session, BlockPosition $position, int $layer, int $runtimeId) : void{
		$x = $position->getX();
		$y = $position->getY();
		$z = $position->getZ();
		if($session->isNearby($x + 0.5, $y + 0.5, $z + 0.5, self::BLOCK_RADIUS)){
			$session->getTransactions()->terrainChanges()->setBlock($x, $y, $z, $layer, $runtimeId);
		}
	}

	private function record(PlayerSession $session, TransactionQueue $queue, ClientboundPacket $packet, int $nowNs) : void{
		if($packet instanceof SetActorDataPacket){
			if($packet->actorRuntimeId === $session->actorId){
				$session->getReach()?->reset();
			}elseif($queue->getSentActor($packet->actorRuntimeId) !== null){
				$queue->changes()->invalidateActor($packet->actorRuntimeId);
			}
		}elseif($packet instanceof CameraInstructionPacket){
			$clear = $packet->getClear() === true;
			$session->updateCamera(
				$packet->getSet() !== null || $packet->getSpline() !== null ? true : ($clear ? false : null),
				$packet->getAttachToEntity() !== null ? true : ($clear || $packet->getDetachFromEntity() ? false : null),
				$packet->getTarget() !== null ? true : ($clear || $packet->getRemoveTarget() ? false : null)
			);
		}elseif($packet instanceof CameraAimAssistPacket){
			$session->setCameraAssist($packet->getActionType() === CameraAimAssistActionType::SET);
		}elseif($packet instanceof MovementEffectPacket && $packet->getActorRuntimeId() === $session->actorId){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->boost($nowNs, $packet->getDuration());
			$session->getFallObservation()?->exempt($nowNs + 2_500_000_000 + max(0, min(200, $packet->getDuration())) * 50_000_000);
		}elseif($packet instanceof UpdateAbilitiesPacket && $packet->getData()->getTargetActorUniqueId() === $session->getUniqueId()){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
		}elseif($packet instanceof SetActorMotionPacket){
			if($packet->actorRuntimeId === $session->actorId){
				$session->getMovementChecks()?->recordMotion($packet->motion, $nowNs);
				if($packet->motion->lengthSquared() > 0.000001){
					$session->getFallObservation()?->exempt($nowNs + 4_000_000_000);
				}
				$motion = clone $packet->motion;
				$queue->changes()->motion = $motion;
				$session->getVelocityChecks()?->sent($motion, $session->getInputSequence(), $nowNs);
			}
		}elseif($packet instanceof MobEffectPacket){
			if($packet->actorRuntimeId === $session->actorId && $packet->effectId >= 0 && $packet->effectId <= 255){
				if($packet->effectId === EffectIds::LEVITATION || $packet->effectId === EffectIds::JUMP_BOOST ||
					$packet->effectId === EffectIds::SLOW_FALLING || $packet->effectId === EffectIds::SPEED){
					$session->getVelocityChecks()?->discard();
					$session->getMovementChecks()?->synchronize($nowNs);
				}
				$queue->changes()->effects[$packet->effectId] = $packet->eventId === MobEffectPacket::EVENT_REMOVE ? null : [
					"amplifier" => $packet->amplifier,
					"expires" => $packet->duration < 0 ? null : $nowNs + $packet->duration * 50_000_000
				];
			}
		}elseif($packet instanceof UpdateAttributesPacket){
			if($packet->actorRuntimeId === $session->actorId){
				foreach($packet->entries as $entry){
					$id = $entry->getId();
					if($id === Attribute::MOVEMENT_SPEED || $id === Attribute::UNDERWATER_MOVEMENT || $id === Attribute::LAVA_MOVEMENT){
						$queue->changes()->attributes[$id] = $entry->getCurrent();
					}
				}
			}
		}elseif($packet instanceof StartGamePacket && $packet->actorRuntimeId === $session->actorId){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$session->setUniqueId($packet->actorUniqueId);
			$queue->changes()->gameMode = PacketValues::number($packet->playerGamemode);
		}elseif($packet instanceof SetPlayerGameTypePacket){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->gameMode = PacketValues::number($packet->gamemode);
		}elseif($packet instanceof UpdatePlayerGameTypePacket && $packet->getPlayerActorUniqueId() === $session->getUniqueId()){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->gameMode = PacketValues::number($packet->getGameMode());
		}elseif($packet instanceof UpdateBlockPacket){
			$this->recordBlock($session, $packet->blockPosition, $packet->dataLayerId, $packet->blockRuntimeId);
		}elseif($packet instanceof UpdateSubChunkBlocksPacket){
			foreach([$packet->getLayer0Updates(), $packet->getLayer1Updates()] as $layer => $updates){
				foreach($updates as $update){
					$this->recordBlock($session, $update->getBlockPosition(), $layer, $update->getBlockRuntimeId());
				}
			}
		}elseif($packet instanceof ChangeDimensionPacket || ($packet instanceof RespawnPacket && $packet->respawnState === RespawnPacket::READY_TO_SPAWN)){
			$queue->reset(true);
			$session->getMovementChecks()?->reset();
			$session->resetCombat();
			$session->getFallObservation()?->reset();
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->correction = clone $packet->position;
		}elseif($packet instanceof CorrectPlayerMovePredictionPacket && $packet->getPredictionType() === CorrectPlayerMovePredictionPacket::PREDICTION_TYPE_PLAYER){
			$session->resetCombat();
			$session->getFallObservation()?->reset();
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->correction = clone $packet->getPosition();
		}
	}
}
