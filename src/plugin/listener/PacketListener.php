<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\check\combat\AimAssistCheck;
use cairn\check\combat\HitboxCheck;
use cairn\check\combat\KillAuraCheck;
use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\SpeedCheck;
use cairn\check\movement\VelocityAxisCheck;
use cairn\check\network\InputRateCheck;
use cairn\combat\AttackFrame;
use cairn\player\SessionManager;
use cairn\player\ViolationHandler;
use cairn\utils\Profiler;
use pocketmine\event\Listener;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use function hrtime;

final class PacketListener implements Listener{
	public function __construct(
		private SessionManager $sessions,
		private ViolationHandler $violations,
		private Profiler $profiler
	){}

	/**
	 * @priority LOWEST
	 * @handleCancelled true
	 */
	public function onDecode(DataPacketDecodeEvent $event) : void{
		//Altay discards latency packets before decoding them by default
		if($event->getPacketId() !== NetworkStackLatencyPacket::NETWORK_ID || !$event->isCancelled()){
			return;
		}
		$player = $event->getOrigin()->getPlayer();
		if($player !== null && $this->sessions->get($player)?->getLatency()->hasPending()){
			$event->uncancel();
		}
	}

	/**
	 * @priority HIGHEST
	 */
	public function onReceive(DataPacketReceiveEvent $event) : void{
		$packet = $event->getPacket();
		if(!$packet instanceof PlayerAuthInputPacket && !$packet instanceof NetworkStackLatencyPacket && !$packet instanceof InventoryTransactionPacket){
			return;
		}
		$connection = $event->getOrigin();
		$player = $connection->getPlayer();
		if($player === null || ($session = $this->sessions->get($player)) === null || $session->isLoading()){
			return;
		}

		$nowNs = hrtime(true);
		if($packet instanceof InventoryTransactionPacket){
			$data = $packet->trData;
			if($data instanceof UseItemOnEntityTransactionData && ($data->getActionType() === UseItemOnEntityTransactionData::ACTION_ATTACK ||
				$data->getActionType() === UseItemOnEntityTransactionData::ACTION_ITEM_INTERACT)){
				if($session->getMovementChecks()?->getSetback()->awaitsPosition()){
					$event->cancel();
					return;
				}
				$session->expectAttack($data->getActorRuntimeId(), $nowNs);
				$session->getReach()?->recordAttack($data->getActorRuntimeId(), $data->getPlayerPosition(), $nowNs);
			}
			return;
		}
		$latency = $session->getLatency();
		if($packet instanceof NetworkStackLatencyPacket){
			//NOTE: some clients echo the request flag too, so we have to match the timestamp
			if($latency->acknowledge($packet->timestamp, $nowNs)){
				$session->getVelocityChecks()?->acknowledge($latency, $session->getInputSequence());
				$event->cancel();
			}
			if($this->profiler->isEnabled()){
				$this->profiler->record("transaction-ack", hrtime(true) - $nowNs);
			}
			return;
		}

		$latency->probe($connection, $nowNs);
		$failed = $session->recordInput($packet->getTick(), $nowNs);
		$sequence = $session->getInputSequence();
		$movement = $session->getMovementChecks();
		if($movement !== null && !$movement->getSetback()->acceptsPosition($packet->getPosition())){
			$session->resetCombat();
			$event->cancel();
			return;
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record(InputRateCheck::NAME, hrtime(true) - $nowNs);
		}
		if($failed && $this->violations->handle($player, $session, InputRateCheck::NAME, $this->sessions->getConfig()->inputRate, $nowNs)){
			$event->cancel();
		}elseif($session->shouldCancelInput($nowNs)){
			$event->cancel();
		}

		if($movement !== null){
			if($event->isCancelled()){
				$movement->discardInput();
			}else{
				$startNs = $this->profiler->isEnabled() ? hrtime(true) : null;
				$check = $movement->recordInput($player, $latency, $sequence, $nowNs);
				if($check !== null){
					$config = $this->sessions->getConfig();
					$rules = match($check){
						SpeedCheck::NAME => $config->speed,
						AirJumpCheck::NAME => $config->airJump,
						FlyCheck::NAME => $config->fly
					};
					if($this->violations->handle($player, $session, $check, $rules, $nowNs, $movement->getMeasurement($check))){
						$event->cancel();
					}
				}
				if($startNs !== null){
					$this->profiler->record("movement-checks", hrtime(true) - $startNs);
				}
			}
		}

		$velocity = $session->getVelocityChecks();
		if($velocity !== null && $velocity->isTracking()){
			if($event->isCancelled()){
				$velocity->discard();
			}else{
				$startNs = $this->profiler->isEnabled() ? hrtime(true) : null;
				foreach($velocity->recordInput($player, $packet, $latency, $sequence, $nowNs) as $name => $detail){
					$config = $this->sessions->getConfig();
					$rules = $name === VelocityAxisCheck::HORIZONTAL ? $config->velocityA : $config->velocityB;
					if($this->violations->handle($player, $session, $name, $rules, $nowNs, $detail)){
						$event->cancel();
					}
				}
				if($startNs !== null){
					$this->profiler->record("velocity-checks", hrtime(true) - $startNs);
				}
			}
		}

		if($event->isCancelled() || $player->isRiding()){
			$session->resetCombat();
			return;
		}
		$session->getAutoClicker()?->recordInput($sequence, $packet->getInputMode(), $nowNs);
		$aura = $session->getKillAura();
		$hitbox = $session->getHitbox();
		$frame = $aura !== null || $hitbox !== null ? AttackFrame::fromPacket($sequence, $packet, $nowNs) : null;
		if($aura !== null && $aura->recordInput($frame)){
			//the attack was on the previous frame. never cancel the movement confirming it
			$this->violations->handle($player, $session, KillAuraCheck::NAME, $this->sessions->getConfig()->killAura, $nowNs, $aura->getMeasurement());
		}
		if($hitbox !== null && $hitbox->recordInput($frame?->forHitbox($packet))){
			$this->violations->handle($player, $session, HitboxCheck::NAME, $this->sessions->getConfig()->hitbox, $nowNs, $hitbox->getMeasurement());
		}
		$session->getReach()?->recordInput($sequence, $packet->getInputMode(), $packet->getYaw(), $packet->getPitch(), $packet->getPosition(), $nowNs, $packet->getInteractionMode());
		$aim = $session->getAimAssist();
		if($aim !== null){
			if($player->isUsingItem()){
				$aim->reset();
				return;
			}
			$startNs = $this->profiler->isEnabled() ? hrtime(true) : null;
			$aim->recordInput($sequence, $packet->getInputMode(), $packet->getYaw(), $packet->getPitch(), $packet->getPosition(), $nowNs);
			if($startNs !== null){
				$this->profiler->record(AimAssistCheck::NAME, hrtime(true) - $startNs);
			}
		}
	}
}
