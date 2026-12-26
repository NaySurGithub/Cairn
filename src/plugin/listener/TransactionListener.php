<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\network\TransactionTask;
use cairn\player\PlayerSession;
use cairn\player\SessionManager;
use cairn\utils\Profiler;
use pocketmine\data\bedrock\EffectIds;
use pocketmine\entity\Attribute;
use pocketmine\event\Listener;
use pocketmine\event\server\DataPacketSendEvent;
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
use function hrtime;

final class TransactionListener implements Listener{
	private const BLOCK_RADIUS = 12.0;
	private const ACTOR_RADIUS = 24.0;

	public function __construct(
		private SessionManager $sessions,
		private TransactionTask $task,
		private Profiler $profiler
	){}

	/**
	 * @priority MONITOR
	 */
	public function onSend(DataPacketSendEvent $event) : void{
		$nowNs = hrtime(true);
		foreach($event->getPackets() as $packet){
			$position = null;
			if($packet instanceof MoveActorAbsolutePacket || $packet instanceof MovePlayerPacket ||
				$packet instanceof AddPlayerPacket || $packet instanceof AddActorPacket){
				if($packet instanceof MovePlayerPacket && $packet->mode === MovePlayerPacket::MODE_PITCH){
					continue;
				}
				//share a coordinate snapshot across recipients without retaining an entity's world
				$pos = $packet->position;
				$position = new Vector3($pos->x, $pos->y, $pos->z);
			}elseif($packet instanceof SetActorDataPacket){
				if(!isset($packet->metadata[EntityMetadataProperties::BOUNDING_BOX_HEIGHT]) &&
					!isset($packet->metadata[EntityMetadataProperties::BOUNDING_BOX_WIDTH]) &&
					!isset($packet->metadata[EntityMetadataProperties::SCALE])){
					continue;
				}
			}elseif(!$packet instanceof MoveActorDeltaPacket && !$packet instanceof RemoveActorPacket &&
				!$packet instanceof SetActorMotionPacket && !$packet instanceof MobEffectPacket &&
				!$packet instanceof UpdateAttributesPacket && !$packet instanceof SetPlayerGameTypePacket &&
				!$packet instanceof UpdatePlayerGameTypePacket && !$packet instanceof UpdateBlockPacket &&
				!$packet instanceof UpdateSubChunkBlocksPacket && !$packet instanceof ChangeDimensionPacket &&
				!$packet instanceof MovementEffectPacket && !$packet instanceof UpdateAbilitiesPacket &&
				!$packet instanceof CameraAimAssistPacket && !$packet instanceof CameraInstructionPacket && !$packet instanceof StartGamePacket &&
				!$packet instanceof RespawnPacket && !$packet instanceof CorrectPlayerMovePredictionPacket){
				continue;
			}

			foreach($event->getTargets() as $target){
				$player = $target->getPlayer();
				if($player === null || ($session = $this->sessions->get($player)) === null){
					continue;
				}
				if($position !== null && $packet->actorRuntimeId !== $player->getId()){
					$nearby = $session->isNearby($position->x, $position->y, $position->z, self::ACTOR_RADIUS);
					if($session->getTransactions()->recordActor($packet->actorRuntimeId, $nearby ? $position : null)){
						$this->task->schedule($target, $session->getLatency());
					}
					continue;
				}

				if($position !== null){
					$session->resetCombat();
					$session->getVelocityChecks()?->discard();
					$movement = $session->getMovementChecks();
					if($movement !== null && !$movement->getSetback()->awaitsPosition()){
						$movement->synchronize($nowNs);
					}
					$session->getTransactions()->changes()->correction = $position;
				}else{
					$this->record($session, $player->getId(), $packet, $nowNs);
				}
				if($session->getTransactions()->hasChanges()){
					$this->task->schedule($target, $session->getLatency());
				}
			}
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("transaction-collect", hrtime(true) - $nowNs);
		}
	}

	private function recordPosition(PlayerSession $session, int $selfId, int $id, Vector3 $position, int $nowNs) : void{
		$queue = $session->getTransactions();
		if($id === $selfId){
			$session->resetCombat();
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->correction = $position;
		}else{
			$nearby = $session->isNearby($position->x, $position->y, $position->z, self::ACTOR_RADIUS);
			$queue->recordActor($id, $nearby ? $position : null);
		}
	}

	private function recordBlock(PlayerSession $session, BlockPosition $position, int $layer, int $runtimeId) : void{
		$x = $position->getX();
		$y = $position->getY();
		$z = $position->getZ();
		if($session->isNearby($x + 0.5, $y + 0.5, $z + 0.5, self::BLOCK_RADIUS)){
			$session->getTransactions()->changes()->setBlock($x, $y, $z, $layer, $runtimeId);
		}
	}

	private function record(PlayerSession $session, int $selfId, ClientboundPacket $packet, int $nowNs) : void{
		$queue = $session->getTransactions();
		if($packet instanceof SetActorDataPacket){
			if($packet->actorRuntimeId === $selfId){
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
		}elseif($packet instanceof MovementEffectPacket && $packet->getActorRuntimeId() === $selfId){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->boost($nowNs, $packet->getDuration());
		}elseif($packet instanceof UpdateAbilitiesPacket && $packet->getData()->getTargetActorUniqueId() === $selfId){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
		}elseif($packet instanceof SetActorMotionPacket){
			if($packet->actorRuntimeId === $selfId){
				$session->getMovementChecks()?->recordMotion($packet->motion, $nowNs);
				$motion = clone $packet->motion;
				$queue->changes()->motion = $motion;
				$session->getVelocityChecks()?->sent($motion, $session->getInputSequence(), $nowNs);
			}
		}elseif($packet instanceof MobEffectPacket){
			if($packet->actorRuntimeId === $selfId && $packet->effectId >= 0 && $packet->effectId <= 255){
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
			if($packet->actorRuntimeId === $selfId){
				foreach($packet->entries as $entry){
					$id = $entry->getId();
					if($id === Attribute::MOVEMENT_SPEED || $id === Attribute::UNDERWATER_MOVEMENT || $id === Attribute::LAVA_MOVEMENT){
						$queue->changes()->attributes[$id] = $entry->getCurrent();
					}
				}
			}
		}elseif($packet instanceof StartGamePacket && $packet->actorRuntimeId === $selfId){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->gameMode = $packet->playerGamemode;
		}elseif($packet instanceof SetPlayerGameTypePacket){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->gameMode = $packet->gamemode;
		}elseif($packet instanceof UpdatePlayerGameTypePacket && $packet->getPlayerActorUniqueId() === $selfId){
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->gameMode = $packet->getGameMode();
		}elseif($packet instanceof MoveActorDeltaPacket){
			if($packet->xPos === null && $packet->yPos === null && $packet->zPos === null){
				return;
			}
			$base = $queue->getSentActor($packet->actorRuntimeId);
			$x = $packet->xPos ?? $base?->x;
			$y = $packet->yPos ?? $base?->y;
			$z = $packet->zPos ?? $base?->z;
			if($x !== null && $y !== null && $z !== null){
				$this->recordPosition($session, $selfId, $packet->actorRuntimeId, new Vector3($x, $y, $z), $nowNs);
			}
		}elseif($packet instanceof RemoveActorPacket){
			$queue->recordActor($packet->actorUniqueId, null);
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
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->correction = clone $packet->position;
		}elseif($packet instanceof CorrectPlayerMovePredictionPacket && $packet->getPredictionType() === CorrectPlayerMovePredictionPacket::PREDICTION_TYPE_PLAYER){
			$session->resetCombat();
			$session->getVelocityChecks()?->discard();
			$session->getMovementChecks()?->synchronize($nowNs);
			$queue->changes()->correction = clone $packet->getPosition();
		}
	}
}
