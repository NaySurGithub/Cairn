<?php

declare(strict_types=1);

namespace cairn\player;

use cairn\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\plugin\CairnConfig;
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
