<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\network\TransactionTask;
use cairn\platform\bedrock\TransactionRecorder;
use cairn\player\SessionManager;
use cairn\utils\Profiler;
use pocketmine\event\Listener;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use function hrtime;

final class TransactionListener implements Listener{
	private TransactionRecorder $recorder;

	public function __construct(
		private SessionManager $sessions,
		private TransactionTask $task,
		private Profiler $profiler
	){
		$this->recorder = new TransactionRecorder(
			static fn(AddPlayerPacket $packet) : int => $packet->abilitiesPacket->getData()->getTargetActorUniqueId(),
			sameActorIds: true
		);
	}

	/**
	 * @priority MONITOR
	 */
	public function onSend(DataPacketSendEvent $event) : void{
		$nowNs = hrtime(true);
		foreach($event->getPackets() as $packet){
			$position = TransactionRecorder::classify($packet);
			if($position === false){
				continue;
			}
			if($position !== null && ($packet instanceof MoveActorAbsolutePacket || $packet instanceof MovePlayerPacket)){
				$this->sessions->recordMovement($event->getTargets(), $packet->actorRuntimeId, $position, $this->recorder, $this->task, $nowNs);
				continue;
			}
			foreach($event->getTargets() as $target){
				$player = $target->getPlayer();
				if($player === null || ($session = $this->sessions->get($player)) === null){
					continue;
				}
				if($this->recorder->collect($session, $packet, $position, $nowNs)){
					$this->task->schedule($target, $session->getLatency());
				}
			}
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("transaction-collect", hrtime(true) - $nowNs);
		}
	}
}
