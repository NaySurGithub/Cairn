<?php

declare(strict_types=1);

namespace cairn\player;

use cairn\network\LatencyTracker;
use cairn\network\TransactionTask;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\bedrock\TransactionRecorder;
use cairn\plugin\CairnConfig;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\player\Player;
use function hrtime;

final class SessionManager{
	/** @var \WeakMap<Player, PlayerSession> */
	private \WeakMap $sessions;
	private bool $stagger = false;

	public function __construct(private CairnConfig $config){
		$this->sessions = new \WeakMap();
	}

	public function add(Player $player) : PlayerSession{
		//spread the second probe over two ticks when players join together
		$this->stagger = !$this->stagger;
		return $this->sessions[$player] = new PlayerSession(
			$this->config, AltayPlayer::position($player->getPosition()), hrtime(true), $player->isOnGround(), $player->getId(), new LatencyTracker($this->stagger)
		);
	}

	public function remove(Player $player) : void{
		unset($this->sessions[$player]);
	}

	public function get(Player $player) : ?PlayerSession{
		return $this->sessions[$player] ?? null;
	}

	/** @param NetworkSession[] $targets */
	public function recordMovement(array $targets, int $id, Vector3 $position, TransactionRecorder $recorder, TransactionTask $task, int $nowNs) : void{
		$sessions = $this->sessions;
		foreach($targets as $target){
			$player = $target->getPlayer();
			if($player === null || ($session = $sessions[$player] ?? null) === null){
				continue;
			}
			$changed = $id === $session->actorId ?
				$recorder->recordPosition($session, $id, $position, $nowNs) :
				$session->recordActor($id, $position);
			if($changed){
				$task->schedule($target, $session->getLatency());
			}
		}
	}

	public function getConfig() : CairnConfig{
		return $this->config;
	}

	public function reconfigure(CairnConfig $config) : void{
		$this->config = $config;
		foreach($this->sessions as $session){
			$session->reconfigure($config);
		}
	}

	public function broadcastAlert(string $message) : void{
		foreach($this->sessions as $player => $session){
			if($session->hasAlerts() && $player->hasPermission("cairn.command.alerts")){
				$player->sendMessage($message);
			}
		}
	}
}
