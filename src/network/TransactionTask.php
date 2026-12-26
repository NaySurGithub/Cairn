<?php

declare(strict_types=1);

namespace cairn\network;

use cairn\platform\altay\AltayPlayer;
use cairn\player\SessionManager;
use cairn\utils\Profiler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\scheduler\Task;
use function count;
use function hrtime;

final class TransactionTask extends Task{
	/** @var \WeakMap<NetworkSession, LatencyTracker> */
	private \WeakMap $waiting;

	public function __construct(
		private SessionManager $sessions,
		private Profiler $profiler
	){
		$this->waiting = new \WeakMap();
	}

	public function schedule(NetworkSession $connection, LatencyTracker $latency) : void{
		$this->waiting[$connection] = $latency;
	}

	public function onRun() : void{
		if(count($this->waiting) === 0){
			return;
		}
		$startNs = hrtime(true);
		foreach($this->waiting as $connection => $latency){
			$player = $connection->getPlayer();
			if($player === null || !$player->isConnected() || ($session = $this->sessions->get($player)) === null || $session->getLatency() !== $latency){
				unset($this->waiting[$connection]);
				continue;
			}
			if($session->isLoading()){
				continue;
			}
			$setback = $session->getMovementChecks()?->getSetback();
			if($setback !== null && $setback->awaitsPosition()){
				$setback->resync(new AltayPlayer($player, $connection), $latency, $startNs);
			}
			$queue = $latency->getTransactions();
			//beginProbe expires the queue when it seals a new batch
			if(!$queue->hasChanges()){
				$queue->expire($startNs);
				if($queue->getPendingCount() === 0){
					//the probe can return before the player moves back
					if(!$setback?->awaitsPosition()){
						unset($this->waiting[$connection]);
					}
					continue;
				}
			}
			//sending from the packet event itself would put the probe before the change
			$id = $latency->beginProbe(hrtime(true), scheduled: true);
			if($id !== null && !$connection->sendDataPacket(NetworkStackLatencyPacket::request($id))){
				$latency->discardProbe($id);
			}
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("transaction-send", hrtime(true) - $startNs);
		}
	}
}
