<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\player\Player;
use aquarelay\server\BackendServer;
use cairn\network\LatencyTracker;
use cairn\player\PlayerSession;
use cairn\plugin\CairnConfig;
use cairn\state\Actor;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\Vector3;
use function array_key_first;
use function count;
use function is_finite;

final class RelaySession{
	public readonly PlayerSession $core;
	public readonly RelayPlayer $view;
	public bool $ready = false;
	/** @var array<int, array{int, float}> */
	private array $actors = [];

	public function __construct(
		Player $player,
		public readonly BackendServer $backend,
		CairnConfig $config,
		int $runtimeId,
		int $uniqueId,
		Vector3 $spawn,
		public int $dimension,
		public readonly ?BlockPalette $palette,
		int $nowNs,
		bool $stagger
	){
		$this->core = new PlayerSession($config, Position::at($spawn, null), $nowNs, false, $runtimeId, new LatencyTracker($stagger));
		$this->core->setUniqueId($uniqueId);
		$queue = $this->core->getTransactions();
		$this->view = new RelayPlayer($player, $runtimeId, new ClientWorld($queue, $palette), $queue->getConfirmed(), $spawn);
		$this->core->reset($this->view->getPosition(), $nowNs);
	}

	public function resetSpace(Vector3 $point, int $dimension, int $nowNs, bool $resetPersistentState = false) : void{
		$queue = $this->core->getTransactions();
		$this->dimension = $dimension;
		$this->actors = [];
		$this->view->reset(new ClientWorld($queue, $this->palette), $point);
		$this->core->reset($this->view->getPosition(), $nowNs, respawn: $resetPersistentState);
	}

	public function addActor(int $id, int $uniqueId, float $offset) : void{
		if(count($this->actors) >= 64 && !isset($this->actors[$id])){
			unset($this->actors[array_key_first($this->actors)]);
		}
		$this->actors[$id] = [$uniqueId, $offset];
	}

	public function removeActor(int $uniqueId) : void{
		foreach($this->actors as $id => [$unique, $offset]){
			if($unique === $uniqueId){
				unset($this->actors[$id]);
				return;
			}
		}
	}

	public function getActor(int $id) : ?Actor{
		$entry = $this->actors[$id] ?? null;
		if($entry === null){
			return null;
		}
		$size = $this->core->getTransactions()->getConfirmed()->getActorSize($id);
		$width = $size["width"] ?? null;
		$height = $size["height"] ?? null;
		if($width === null || $height === null || !is_finite($width) || !is_finite($height) || $width <= 0 || $height <= 0 ||
			$width > 4 || $height > 6){
			return null;
		}
		return new Actor($id, new Size($height, $width), $entry[1]);
	}
}
