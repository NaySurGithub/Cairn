<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\platform\altay\AltayPlayer;
use cairn\platform\altay\AltayWorld;
use cairn\player\SessionManager;
use cairn\utils\Profiler;
use pocketmine\event\entity\EntityTeleportEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerLoginEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\player\PlayerRespawnEvent;
use pocketmine\player\Player;
use function hrtime;

final class PlayerListener implements Listener{
	public function __construct(
		private SessionManager $sessions,
		private Profiler $profiler
	){}

	/**
	 * @priority MONITOR
	 */
	public function onLogin(PlayerLoginEvent $event) : void{
		//the initial attributes and effects are sent before the player joins
		$this->sessions->add($event->getPlayer())->setLoading(true);
	}

	public function onJoin(PlayerJoinEvent $event) : void{
		$player = $event->getPlayer();
		$session = $this->sessions->get($player) ?? $this->sessions->add($player);
		$session->setLoading(false);
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$this->sessions->remove($event->getPlayer());
	}

	/**
	 * @priority MONITOR
	 */
	public function onMove(PlayerMoveEvent $event) : void{
		$nowNs = hrtime(true);
		$player = $event->getPlayer();
		$session = $this->sessions->get($player);
		if($session === null){
			return;
		}
		$from = $event->getFrom();
		$to = $event->getTo();
		$world = $to->world;
		if($from->world !== $world){
			$session->reset(AltayPlayer::position($to), $nowNs, $player->isOnGround() && !$player->isRiding());
		}elseif($from->x != $to->x || $from->y != $to->y || $from->z != $to->z){
			$session->recordDisplacement($from, $to, $world !== null && $world->isLoaded() ? AltayWorld::from($world) : null,
				$nowNs, $player->isOnGround() && !$player->isRiding());
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("movement", hrtime(true) - $nowNs);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onTeleport(EntityTeleportEvent $event) : void{
		$entity = $event->getEntity();
		if($entity instanceof Player){
			$this->sessions->get($entity)?->reset(AltayPlayer::position($event->getTo()), hrtime(true));
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onRespawn(PlayerRespawnEvent $event) : void{
		$this->sessions->get($event->getPlayer())?->reset(AltayPlayer::position($event->getRespawnPosition()), hrtime(true), respawn: true);
	}
}
