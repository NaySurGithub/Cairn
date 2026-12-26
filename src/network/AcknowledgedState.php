<?php

declare(strict_types=1);

namespace cairn\network;

use pocketmine\math\Vector3;
use function array_key_first;
use function count;

/**
 * Last updates covered by a client reply. Coordinates use the packet's network origin.
 */
final class AcknowledgedState{
	private ?Vector3 $motion = null;
	private ?int $motionSentNs = null;
	private ?Vector3 $correction = null;
	private ?int $correctionSentNs = null;
	private ?int $gameMode = null;

	/** @var array<int, array{amplifier: int, expires: ?int}> */
	private array $effects = [];
	/** @var array<string, float> */
	private array $attributes = [];
	/** @var array<int, Vector3> */
	private array $actors = [];
	/** @var array<int, int> */
	private array $actorTimes = [];
	/** @var array<string, int> */
	private array $blocks = [];

	/** @internal */
	public function apply(TransactionBatch $batch, int $sentNs) : void{
		if($batch->motion !== null){
			$this->motion = $batch->motion;
			$this->motionSentNs = $sentNs;
		}
		if($batch->correction !== null){
			$this->correction = $batch->correction;
			$this->correctionSentNs = $sentNs;
		}
		if($batch->gameMode !== null){
			$this->gameMode = $batch->gameMode;
		}
		foreach($batch->effects as $id => $effect){
			if($effect === null){
				unset($this->effects[$id]);
			}else{
				$this->effects[$id] = $effect;
			}
		}
		foreach($batch->attributes as $name => $value){
			$this->attributes[$name] = $value;
		}
		if($batch->clearActors){
			$this->actors = $this->actorTimes = [];
		}
		foreach($batch->actors as $id => $position){
			if($position === null){
				unset($this->actors[$id], $this->actorTimes[$id]);
			}else{
				$this->actors[$id] = $position;
				$this->actorTimes[$id] = $sentNs;
			}
		}
		while(count($this->actors) > 64){
			$oldest = array_key_first($this->actors);
			unset($this->actors[$oldest], $this->actorTimes[$oldest]);
		}
		if($batch->clearBlocks){
			$this->blocks = [];
		}
		foreach($batch->blocks as $key => $runtimeId){
			unset($this->blocks[$key]);
			$this->blocks[$key] = $runtimeId;
		}
		while(count($this->blocks) > 256){
			unset($this->blocks[array_key_first($this->blocks)]);
		}
	}

	/** @internal */
	public function clear() : void{
		$this->clearSpatialChanges();
		$this->gameMode = null;
		$this->effects = $this->attributes = [];
	}

	/** @internal */
	public function clearSpatialChanges() : void{
		$this->actors = $this->actorTimes = $this->blocks = [];
		$this->motion = $this->correction = null;
		$this->motionSentNs = $this->correctionSentNs = null;
	}

	public function getMotion() : ?Vector3{
		return $this->motion !== null ? clone $this->motion : null;
	}

	/** @internal */
	public function hasMotion(Vector3 $motion) : bool{
		//two consecutive hits can have exactly the same vector
		return $motion === $this->motion;
	}

	public function getMotionSentNs() : ?int{
		return $this->motionSentNs;
	}

	public function getCorrection() : ?Vector3{
		return $this->correction !== null ? clone $this->correction : null;
	}

	public function getCorrectionSentNs() : ?int{
		return $this->correctionSentNs;
	}

	public function getGameMode() : ?int{
		return $this->gameMode;
	}

	public function getEffectAmplifier(int $effectId, int $nowNs) : ?int{
		$effect = $this->effects[$effectId] ?? null;
		if($effect === null || ($effect["expires"] !== null && $nowNs >= $effect["expires"])){
			return null;
		}
		return $effect["amplifier"];
	}

	public function getAttribute(string $name) : ?float{
		return $this->attributes[$name] ?? null;
	}

	public function getActorPosition(int $id, int $sinceNs = 0) : ?Vector3{
		return isset($this->actors[$id]) && $this->actorTimes[$id] >= $sinceNs ? clone $this->actors[$id] : null;
	}

	public function getBlockRuntimeId(int $x, int $y, int $z, int $layer = 0) : ?int{
		return $this->blocks["$x:$y:$z:$layer"] ?? null;
	}
}
