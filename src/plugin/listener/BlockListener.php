<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\player\SessionManager;
use cairn\utils\Profiler;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\Listener;
use function hrtime;

final class BlockListener implements Listener{
	public function __construct(
		private SessionManager $sessions,
		private Profiler $profiler
	){}

	/**
	 * @priority MONITOR
	 */
	public function onBreak(BlockBreakEvent $event) : void{
		$nowNs = hrtime(true);
		$this->sessions->get($event->getPlayer())?->recordBreak($nowNs);
		if($this->profiler->isEnabled()){
			$this->profiler->record("break", hrtime(true) - $nowNs);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onPlace(BlockPlaceEvent $event) : void{
		$nowNs = hrtime(true);
		$this->sessions->get($event->getPlayer())?->recordPlace($nowNs);
		if($this->profiler->isEnabled()){
			$this->profiler->record("place", hrtime(true) - $nowNs);
		}
	}
}
