<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\player\Player;
use aquarelay\server\BackendServer;
use cairn\core\CairnConfig;
use cairn\core\network\AcknowledgedState;
use cairn\core\network\LatencyTracker;
use cairn\core\PlayerSession;
use cairn\core\state\Actor;
use cairn\core\state\Input;
use cairn\core\state\Position;
use cairn\core\state\Size;
use pocketmine\math\Vector3;
use function array_key_first;
use function count;
use function is_finite;

final class RelaySession{
	public readonly PlayerSession $core;
	public readonly RelayPlayer $view;
	public bool $ready = false;
	private readonly AcknowledgedState $confirmed;
	private ?Vector3 $rawPosition = null;
	private ?Vector3 $expected = null;
	private ?int $correctionNs = null;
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
		$this->confirmed = $queue->getConfirmed();
		$this->view = new RelayPlayer($player, $runtimeId, new ClientWorld($queue, $palette), $this->confirmed, $spawn);
		$this->core->reset($this->view->getPosition(), $nowNs);
	}

	public function readInput(string $raw, int $protocol) : ?Input{
		//only reuse positions we decoded ourselves. the proxy may still modify a decoded packet
		$input = PacketReader::movement($raw, $protocol, $this->rawPosition);
		$this->rawPosition = $input?->position;
		return $input;
	}

	public function acceptsPosition(Vector3 $position) : bool{
		$sent = $this->confirmed->getCorrectionSentNs();
		if($sent !== $this->correctionNs){
			$this->correctionNs = $sent;
			$this->expected = $this->confirmed->getCorrection();
		}
		if($this->expected === null){
			return true;
		}
		if($position->distanceSquared($this->expected) <= 6.25){
			$this->expected = null;
			return true;
		}
		return false;
	}

	public function resetSpace(Vector3 $point, int $dimension, int $nowNs, bool $resetPersistentState = false) : void{
		$queue = $this->core->getTransactions();
		$this->dimension = $dimension;
		$this->rawPosition = null;
		$this->correctionNs = null;
		$this->expected = null;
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
		$size = $this->confirmed->getActorSize($id);
		$width = $size["width"] ?? null;
		$height = $size["height"] ?? null;
		if($width === null || $height === null || !is_finite($width) || !is_finite($height) || $width <= 0 || $height <= 0 ||
			$width > 4 || $height > 6){
			return null;
		}
		return new Actor($id, new Size($height, $width), $entry[1]);
	}
}
