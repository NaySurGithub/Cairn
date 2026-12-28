<?php

declare(strict_types=1);

namespace cairn\network;

use cairn\state\BlockSection;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use function array_key_exists;
use function count;

/**
 * Changes sent before the same probe. Later writes replace earlier values for the same key.
 * @internal
 */
final class TransactionBatch{
	public int $acknowledgedNs;
	public ?Vector3 $motion = null;
	public ?Vector3 $correction = null;
	public ?int $gameMode = null;

	/** @var array<int, array{amplifier: int, expires: ?int}|null> */
	public array $effects = [];
	/** @var array<string, float> */
	public array $attributes = [];
	/** @var array<int, Vector3|null> */
	public array $actors = [];
	/** @var array<string, int> */
	public array $blocks = [];
	/** @var array<string, BlockSection|null> */
	public array $sections = [];
	/** @var array<string, array<string, int>> */
	public array $sectionBlocks = [];
	/** @var array<int, array{width: ?float, height: ?float}> */
	public array $actorSizes = [];
	/** @var array<string, bool|int|float> */
	public array $playerState = [];
	public bool $clearSections = false;
	/** @var array{int, int, int, int}|null */
	public ?array $chunkBounds = null;

	//at 20 TPS a 100 ms batch normally covers two moves. avoid a separate list for every actor
	/** @var array<int, Vector3> */
	private array $first = [];
	/** @var array<int, Vector3> */
	private array $second = [];
	/** @var array<int, list<Vector3>> */
	private array $extra = [];
	/** @var array<int, true> */
	private array $invalid = [];
	private int $samples = 0;
	public bool $clearActors = false;
	public bool $clearBlocks = false;

	public function invalidateActor(int $id) : void{
		if(count($this->invalid) < 64){
			$this->invalid[$id] = true;
		}else{
			$this->clearActors = true;
		}
	}

	public function setActor(int $id, ?Vector3 $position, ?Vector3 $previous = null) : void{
		if(count($this->actors) >= 64 && !array_key_exists($id, $this->actors)){
			//discard unknown positions instead of retaining an older, incorrect one
			$this->clearActors = true;
			$this->actors = [];
		}
		$this->actors[$id] = $position;
		if($position === null){
			$this->invalidateActor($id);
		}elseif($previous !== null && ($previous->x != $position->x || $previous->y != $position->y || $previous->z != $position->z)){
			if(++$this->samples > 192){
				$this->invalidateActor($id);
			}elseif(!isset($this->first[$id])){
				$this->first[$id] = $previous;
			}elseif(!isset($this->second[$id])){
				$this->second[$id] = $previous;
			}else{
				$this->extra[$id][] = $previous;
			}
		}
	}

	public function shareFirstActorPositions(self $previous) : void{
		//moving actors often start this batch exactly where the last one ended
		if($this->first === $previous->actors){
			$this->first = $previous->actors;
		}
	}

	public function isActorHistoryValid(int $id) : bool{
		return !$this->clearActors && !isset($this->invalid[$id]) && $this->correction === null && $this->gameMode === null;
	}

	/** @return list<Vector3> */
	public function getPreviousPositions(int $id) : array{
		if(!isset($this->first[$id])){
			return [];
		}
		if(!isset($this->second[$id])){
			return [$this->first[$id]];
		}
		return [$this->first[$id], $this->second[$id], ...($this->extra[$id] ?? [])];
	}

	public function includeActor(int $id, AxisAlignedBB $bounds) : bool{
		if(!$this->isActorHistoryValid($id)){
			return false;
		}
		if(isset($this->actors[$id])){
			self::includePosition($bounds, $this->actors[$id]);
			if(isset($this->first[$id])){
				self::includePosition($bounds, $this->first[$id]);
			}
			if(isset($this->second[$id])){
				self::includePosition($bounds, $this->second[$id]);
			}
			foreach($this->extra[$id] ?? [] as $position){
				self::includePosition($bounds, $position);
			}
		}
		return true;
	}

	private static function includePosition(AxisAlignedBB $bounds, Vector3 $position) : void{
		if($position->x < $bounds->minX){
			$bounds->minX = $position->x;
		}elseif($position->x > $bounds->maxX){
			$bounds->maxX = $position->x;
		}
		if($position->y < $bounds->minY){
			$bounds->minY = $position->y;
		}elseif($position->y > $bounds->maxY){
			$bounds->maxY = $position->y;
		}
		if($position->z < $bounds->minZ){
			$bounds->minZ = $position->z;
		}elseif($position->z > $bounds->maxZ){
			$bounds->maxZ = $position->z;
		}
	}

	public function restrictChunks(int $x, int $z, int $radius) : void{
		$range = [$x - $radius, $x + $radius, $z - $radius, $z + $radius];
		if($this->chunkBounds !== null){
			[$minX, $maxX, $minZ, $maxZ] = $this->chunkBounds;
			$range = [max($minX, $range[0]), min($maxX, $range[1]), max($minZ, $range[2]), min($maxZ, $range[3])];
		}
		$this->chunkBounds = $range;
	}

	/** @param array{int, int, int, int} $bounds */
	public static function excludesColumn(array $bounds, string $section) : bool{
		[$x, , $z] = explode(":", $section, 3);
		return (int) $x < $bounds[0] || (int) $x > $bounds[1] || (int) $z < $bounds[2] || (int) $z > $bounds[3];
	}

	public function setSection(int $x, int $y, int $z, ?BlockSection $section) : void{
		$key = "$x:$y:$z";
		if(count($this->sections) >= 128 && !array_key_exists($key, $this->sections)){
			$this->clearSections = true;
			$this->sections = $this->sectionBlocks = [];
		}
		$this->sections[$key] = $section;
		unset($this->sectionBlocks[$key]);
	}

	public function setBlock(int $x, int $y, int $z, int $layer, int $runtimeId) : void{
		$key = "$x:$y:$z:$layer";
		if(count($this->blocks) >= 128 && !isset($this->blocks[$key])){
			$this->clearBlocks = true;
			$this->blocks = $this->sectionBlocks = [];
		}
		$this->blocks[$key] = $runtimeId;
		$section = ($x >> 4) . ":" . ($y >> 4) . ":" . ($z >> 4);
		$this->sectionBlocks[$section][$key] = $runtimeId;
	}

	public function affectsTerrain() : bool{
		return $this->blocks !== [] || $this->sections !== [] || $this->sectionBlocks !== [] ||
			$this->clearBlocks || $this->clearSections || $this->chunkBounds !== null;
	}

	public function affectsPlayerState() : bool{
		return $this->motion !== null || $this->correction !== null || $this->hasPersistentChanges();
	}

	public function hasPersistentChanges() : bool{
		return $this->gameMode !== null || $this->effects !== [] || $this->attributes !== [] || $this->playerState !== [];
	}

	public function clearSpatialChanges() : void{
		$this->motion = $this->correction = null;
		$this->actors = $this->blocks = $this->first = $this->second = $this->extra = $this->invalid = [];
		$this->sections = $this->sectionBlocks = $this->actorSizes = [];
		$this->clearSections = false;
		$this->chunkBounds = null;
		$this->samples = 0;
		$this->clearActors = $this->clearBlocks = false;
	}
}
