<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\platform\altay\AltayInput;
use cairn\platform\altay\AltayPlayer;
use cairn\player\InputProcessor;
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
	private InputProcessor $processor;

	public function __construct(
		private SessionManager $sessions,
		ViolationHandler $violations,
		private Profiler $profiler
	){
		$this->processor = new InputProcessor($violations->getPolicy(), $profiler);
	}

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

		$id = $latency->beginProbe($nowNs);
		if($id !== null && !$connection->sendDataPacket(NetworkStackLatencyPacket::request($id))){
			$latency->discardProbe($id);
		}
		$fall = $session->getFallObservation();
		$velocity = $session->getActiveVelocityChecks() !== null;
		$observeFall = $fall !== null && !$fall->isExempt($nowNs);
		$input = AltayInput::read($packet, $velocity, $observeFall);
		if($this->processor->input(new AltayPlayer($player), $session, $input, $this->sessions->getConfig(), $nowNs)){
			$event->cancel();
		}
	}
}
