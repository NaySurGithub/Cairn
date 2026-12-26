<?php

declare(strict_types=1);

namespace cairn\network;

use cairn\state\EffectIds;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use function array_intersect_key;
use function array_key_first;
use function array_key_last;
use function array_reverse;
use function count;

final class TransactionQueue{
	public const INTERPOLATION_NS = 250_000_000;
	public const HISTORY_NS = 1_000_000_000;

	/** @var array<int, TransactionBatch> */
	private array $recent = [];
	private ?TransactionBatch $staged = null;
	/** @var array<int, TransactionBatch> server send time of the following probe => changes */
	private array $pending = [];
	/** @var array<int, TransactionBatch> pending and recent terrain changes, indexed by send time */
	private array $terrain = [];
	private ?int $fallStateNs = null;
	private ?int $playerStateNs = null;
	private readonly AcknowledgedState $confirmed;
	/** @var array<int, Vector3> */
	private array $sentActors = [];
	/** @var array<int, int> */
	private array $actorIds = [];
	private int $expired = 0;
	private int $terrainRevision = 0;

	private ?AxisAlignedBB $pendingBounds = null;
	private int $boundsActor = 0;
	private int $boundsStart = 0;
	private int $boundsEnd = 0;

	public function __construct(){
		$this->confirmed = new AcknowledgedState();
	}

	public function changes() : TransactionBatch{
		return $this->staged ??= new TransactionBatch();
	}

	public function terrainChanges() : TransactionBatch{
		++$this->terrainRevision;
		return $this->changes();
	}

	public function terrainRevision() : int{
		return $this->terrainRevision;
	}

	public function hasChanges() : bool{
		return $this->staged !== null;
	}

	public function getPendingCount() : int{
		return count($this->pending) + (int) ($this->staged !== null);
	}

	public function getExpiredCount() : int{
		return $this->expired;
	}

	public function getConfirmed() : AcknowledgedState{
		return $this->confirmed;
	}

	public function hasUnsettledBlock(int $x, int $y, int $z, int $nowNs, int $historyNs = 200_000_000) : bool{
		if($this->terrain === [] && ($this->staged === null || (!$this->staged->clearBlocks && $this->staged->blocks === []))){
			return false;
		}
		$key = "$x:$y:$z:0";
		$liquid = "$x:$y:$z:1";
		if(isset($this->staged->blocks[$key]) || isset($this->staged->blocks[$liquid]) || $this->staged?->clearBlocks){
			return true;
		}
		foreach($this->terrain as $batch){
			if((!isset($batch->acknowledgedNs) || $nowNs - $batch->acknowledgedNs <= $historyNs) &&
				($batch->clearBlocks || isset($batch->blocks[$key]) || isset($batch->blocks[$liquid]))){
				return true;
			}
		}
		return false;
	}

	public function recordPlayerState(string $name, bool|int|float $value) : void{
		$last = $this->staged?->playerState[$name] ?? null;
		if($last === null){
			foreach(array_reverse($this->pending) as $batch){
				if(isset($batch->playerState[$name])){
					$last = $batch->playerState[$name];
					break;
				}
			}
		}
		if($value !== ($last ?? $this->confirmed->playerState($name))){
			$this->changes()->playerState[$name] = $value;
		}
	}

	public function hasUnsettledSection(string $key, int $nowNs) : bool{
		if($this->staged !== null && self::affectsSection($this->staged, $key)){
			return true;
		}
		foreach($this->terrain as $batch){
			if((!isset($batch->acknowledgedNs) || $nowNs - $batch->acknowledgedNs <= 200_000_000) &&
				self::affectsSection($batch, $key)){
				return true;
			}
		}
		return false;
	}

	private static function affectsSection(TransactionBatch $batch, string $key) : bool{
		return $batch->clearSections || $batch->clearBlocks || isset($batch->sectionBlocks[$key]) || array_key_exists($key, $batch->sections) ||
			($batch->chunkBounds !== null && TransactionBatch::excludesColumn($batch->chunkBounds, $key));
	}

	public function hasUnsettledFallState() : bool{
		return ($this->staged !== null && self::affectsFall($this->staged)) ||
			($this->fallStateNs !== null && isset($this->pending[$this->fallStateNs]));
	}

	private static function affectsFall(TransactionBatch $batch) : bool{
		return $batch->correction !== null || $batch->motion !== null || $batch->gameMode !== null || $batch->playerState !== [] ||
			array_key_exists(EffectIds::JUMP_BOOST, $batch->effects) || array_key_exists(EffectIds::LEVITATION, $batch->effects) ||
			array_key_exists(EffectIds::SLOW_FALLING, $batch->effects) || array_key_exists(EffectIds::RESISTANCE, $batch->effects);
	}

	public function hasUnsettledPlayerState() : bool{
		return ($this->staged !== null && $this->staged->affectsPlayerState()) ||
			($this->playerStateNs !== null && isset($this->pending[$this->playerStateNs]));
	}

	private function indexPlayerState(TransactionBatch $batch, int $sentNs) : void{
		if($batch->affectsPlayerState()){
			$this->playerStateNs = $sentNs;
			if(self::affectsFall($batch)){
				$this->fallStateNs = $sentNs;
			}
		}
	}

	public function getSentActor(int $id) : ?Vector3{
		return $this->sentActors[$id] ?? null;
	}

	public function registerActor(int $uniqueId, int $runtimeId) : void{
		if(count($this->actorIds) >= 128 && !isset($this->actorIds[$uniqueId])){
			unset($this->actorIds[array_key_first($this->actorIds)]);
		}
		$this->actorIds[$uniqueId] = $runtimeId;
	}

	public function removeActor(int $uniqueId, bool $sameActorIds) : void{
		$id = $this->actorIds[$uniqueId] ?? ($sameActorIds ? $uniqueId : null);
		if($id !== null){
			unset($this->actorIds[$uniqueId]);
			$this->recordActor($id, null);
		}
	}

	/** Returns whether this started a new batch. */
	public function recordActor(int $id, ?Vector3 $position) : bool{
		$previous = $this->sentActors[$id] ?? null;
		if($previous !== null && $position !== null && $this->staged !== null){
			$this->sentActors[$id] = $position;
			$this->staged->setActor($id, $position, $previous);
			return false;
		}
		if($position === null && $previous === null){
			return false;
		}
		$first = $this->staged === null;
		$batch = $this->staged ??= new TransactionBatch();
		if($position === null){
			unset($this->sentActors[$id]);
		}else{
			if($previous === null && count($this->sentActors) >= 64){
				$oldest = array_key_first($this->sentActors);
				unset($this->sentActors[$oldest]);
				$batch->setActor($oldest, null);
			}
			$this->sentActors[$id] = $position;
		}
		$batch->setActor($id, $position, $previous);
		return $first;
	}

	/** Includes interpolation and updates the client may have received since its last reply. */
	public function getActorBounds(int $id, int $nowNs, int $windowNs = self::INTERPOLATION_NS) : ?AxisAlignedBB{
		$position = $this->confirmed->getActorPosition($id);
		if($position === null || !isset($this->sentActors[$id])){
			return null;
		}
		//reuse the last target's pending updates only while the whole interval is still visible
		$reuse = $this->boundsActor === $id && (isset($this->pending[$this->boundsStart]) ||
			(isset($this->recent[$this->boundsStart]) && $nowNs - $this->recent[$this->boundsStart]->acknowledgedNs <= $windowNs &&
				array_key_last($this->recent) <= $this->boundsEnd));
		if($reuse && $this->pendingBounds !== null){
			$bounds = clone $this->pendingBounds;
			$start = $this->boundsStart;
			$end = $this->boundsEnd;
		}else{
			$bounds = new AxisAlignedBB($position->x, $position->y, $position->z, $position->x, $position->y, $position->z);
			$start = array_key_first($this->pending);
			$end = -1;
		}
		foreach($this->pending as $time => $batch){
			if($time > $end){
				if(!$batch->includeActor($id, $bounds)){
					return null;
				}
				$end = $time;
			}
		}
		if($start !== null && count($this->pending) >= 4){
			$this->boundsStart = $start;
			$this->boundsEnd = $end;
			$this->boundsActor = $id;
			$this->pendingBounds = clone $bounds;
		}
		foreach($this->recent as $time => $batch){
			if(($start === null || $time < $start || $time > $end) && $nowNs - $batch->acknowledgedNs <= $windowNs && !$batch->includeActor($id, $bounds)){
				return null;
			}
		}
		return $this->staged?->includeActor($id, $bounds) === false ? null : $bounds;
	}

	/**
	 * A reply covers delivery, but the client may still display an earlier position.
	 * @return \Generator<int, Vector3>
	 */
	public function getPreviousPositions(int $id, int $nowNs, int $windowNs, int $maxAgeNs) : \Generator{
		foreach(array_reverse($this->recent) as $batch){
			$age = $nowNs - $batch->acknowledgedNs;
			if($age > $maxAgeNs || !$batch->isActorHistoryValid($id)){
				break;
			}
			if($age > $windowNs){
				yield from $batch->getPreviousPositions($id);
			}
		}
	}

	public function seal(int $sentNs) : void{
		if($this->staged !== null){
			$this->pending[$sentNs] = $this->staged;
			if($this->staged->affectsTerrain()){
				$this->terrain[$sentNs] = $this->staged;
			}
			$this->indexPlayerState($this->staged, $sentNs);
			$this->staged = null;
		}
	}

	public function expire(int $nowNs) : void{
		while(($key = array_key_first($this->recent)) !== null && $nowNs - $this->recent[$key]->acknowledgedNs > self::HISTORY_NS){
			unset($this->recent[$key], $this->terrain[$key]);
		}
		$lost = false;
		while(($time = array_key_first($this->pending)) !== null && $nowNs - $time >= LatencyTracker::TIMEOUT_NS){
			unset($this->pending[$time], $this->terrain[$time]);
			++$this->expired;
			$lost = true;
		}
		if($lost){
			//the previous state is no longer reliable after a gap
			$this->recent = [];
			$this->terrain = array_intersect_key($this->terrain, $this->pending);
			$this->pendingBounds = null;
			$this->confirmed->clear();
		}
	}

	public function acknowledge(int $sentNs, int $nowNs) : void{
		$this->expire($nowNs);
		//the game channel is ordered. a later reply also covers earlier batches
		//unsetting during foreach would copy the entire queue on each reply
		while(($time = array_key_first($this->pending)) !== null && $time <= $sentNs){
			$batch = $this->pending[$time];
			$this->confirmed->apply($batch, $time);
			$batch->acknowledgedNs = $nowNs;
			$this->recent[$time] = $batch;
			unset($this->pending[$time]);
		}
	}

	public function reset(bool $full) : void{
		$this->sentActors = $this->recent = $this->actorIds = $this->terrain = [];
		$this->pendingBounds = null;
		$this->fallStateNs = $this->playerStateNs = null;
		if($full){
			$this->pending = [];
			$this->staged = null;
			$this->confirmed->clear();
		}else{
			$this->confirmed->clearSpatialChanges();
			if($this->staged?->hasPersistentChanges()){
				$this->staged->clearSpatialChanges();
			}else{
				$this->staged = null;
			}
			foreach($this->pending as $time => $batch){
				if($batch->hasPersistentChanges()){
					$batch->clearSpatialChanges();
					$this->indexPlayerState($batch, $time);
				}else{
					unset($this->pending[$time]);
				}
			}
		}
	}
}
