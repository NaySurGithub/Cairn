<?php

declare(strict_types=1);

namespace cairn\core\network;

use cairn\core\state\BlockSection;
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

	/** @var array<string, BlockSection> */
	private array $sections = [];
	/** @var array<string, array<string, int>> */
	private array $sectionBlocks = [];
	/** @var array<int, array{width: ?float, height: ?float}> */
	private array $actorSizes = [];
	/** @var array<string, bool|int|float> */
	private array $playerState = [];

	private int $terrainRevision = 0;
	private int $playerRevision = 0;

	public function playerRevision() : int{
		return $this->playerRevision;
	}

	public function terrainRevision() : int{
		return $this->terrainRevision;
	}

	/** @internal */
	public function apply(ActorBatch $batch, int $sentNs) : void{
		if($batch->clearActors){
			$this->actors = $this->actorTimes = $this->actorSizes = [];
		}
		foreach($batch->actors as $id => $position){
			if($position === null){
				unset($this->actors[$id], $this->actorTimes[$id], $this->actorSizes[$id]);
			}else{
				$this->actors[$id] = $position;
				$this->actorTimes[$id] = $sentNs;
			}
		}
		while(count($this->actors) > 64){
			$oldest = array_key_first($this->actors);
			unset($this->actors[$oldest], $this->actorTimes[$oldest], $this->actorSizes[$oldest]);
		}
		if(!$batch instanceof TransactionBatch){
			return;
		}
		if($batch->motion !== null){
			$this->motion = $batch->motion;
			$this->motionSentNs = $sentNs;
		}
		if($batch->correction !== null){
			$this->correction = $batch->correction;
			$this->correctionSentNs = $sentNs;
		}
		if($batch->gameMode !== null || $batch->attributes !== [] || $batch->playerState !== []){
			++$this->playerRevision;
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
		if($batch->affectsTerrain()){
			$this->applyTerrain($batch);
		}
		foreach($batch->actorSizes as $id => $size){
			if(isset($this->actors[$id])){
				$previous = $this->actorSizes[$id] ?? ["width" => null, "height" => null];
				$this->actorSizes[$id] = [
					"width" => $size["width"] ?? $previous["width"],
					"height" => $size["height"] ?? $previous["height"]
				];
			}
		}
		foreach($batch->playerState as $name => $value){
			$this->playerState[$name] = $value;
		}
	}

	private function applyTerrain(TransactionBatch $batch) : void{
		if($batch->clearBlocks || $this->blocks === []){
			$this->blocks = $batch->blocks;
		}else{
			foreach($batch->blocks as $key => $runtimeId){
				unset($this->blocks[$key]);
				$this->blocks[$key] = $runtimeId;
			}
		}
		while(count($this->blocks) > 256){
			unset($this->blocks[array_key_first($this->blocks)]);
		}
		if($batch->clearSections || $batch->clearBlocks || $batch->sections !== [] || $batch->sectionBlocks !== [] || $batch->chunkBounds !== null){
			++$this->terrainRevision;
		}
		if($batch->clearSections || $batch->clearBlocks){
			$this->sections = $this->sectionBlocks = [];
		}
		foreach($batch->sections as $key => $section){
			unset($this->sections[$key], $this->sectionBlocks[$key]);
			if($section !== null){
				$this->sections[$key] = $section;
			}
		}
		foreach($batch->sectionBlocks as $key => $updates){
			if(!isset($this->sections[$key])){
				continue;
			}
			if(!isset($this->sectionBlocks[$key])){
				$this->sectionBlocks[$key] = $updates;
			}else{
				foreach($updates as $position => $runtimeId){
					$this->sectionBlocks[$key][$position] = $runtimeId;
				}
			}
			if(count($this->sectionBlocks[$key]) > 128){
				unset($this->sections[$key], $this->sectionBlocks[$key]);
			}
		}
		if($batch->chunkBounds !== null){
			foreach($this->sections as $key => $section){
				if(TransactionBatch::excludesColumn($batch->chunkBounds, $key)){
					unset($this->sections[$key], $this->sectionBlocks[$key]);
				}
			}
		}
		while(count($this->sections) > 160){
			$key = array_key_first($this->sections);
			unset($this->sections[$key], $this->sectionBlocks[$key]);
		}
	}

	/** @internal */
	public function clear() : void{
		$this->clearSpatialChanges();
		++$this->playerRevision;
		$this->gameMode = null;
		$this->effects = $this->attributes = $this->playerState = [];
	}

	/** @internal */
	public function clearSpatialChanges() : void{
		++$this->terrainRevision;
		$this->actors = $this->actorTimes = $this->actorSizes = $this->blocks = $this->sections = $this->sectionBlocks = [];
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

	public function hasEffects() : bool{
		return $this->effects !== [];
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

	public function getSection(string $key) : ?BlockSection{
		return $this->sections[$key] ?? null;
	}

	public function getSectionBlock(string $section, int $x, int $y, int $z, int $layer) : ?int{
		return isset($this->sectionBlocks[$section]) ? ($this->sectionBlocks[$section]["$x:$y:$z:$layer"] ?? null) : null;
	}

	/** @return array{width: ?float, height: ?float}|null */
	public function getActorSize(int $id) : ?array{
		return $this->actorSizes[$id] ?? null;
	}

	public function playerState(string $name) : bool|int|float|null{
		return $this->playerState[$name] ?? null;
	}

	public function getBlockRuntimeId(int $x, int $y, int $z, int $layer = 0) : ?int{
		return $this->blocks !== [] ? ($this->blocks["$x:$y:$z:$layer"] ?? null) : null;
	}
}
