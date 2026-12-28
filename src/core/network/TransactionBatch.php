<?php

declare(strict_types=1);

namespace cairn\core\network;

use cairn\core\state\BlockSection;
use pocketmine\math\Vector3;
use function array_key_exists;
use function count;

/**
 * Changes sent before the same probe. Later writes replace earlier values for the same key.
 * @internal
 */
final class TransactionBatch extends ActorBatch{
	public ?Vector3 $motion = null;
	public ?Vector3 $correction = null;
	public ?int $gameMode = null;

	/** @var array<int, array{amplifier: int, expires: ?int}|null> */
	public array $effects = [];
	/** @var array<string, float> */
	public array $attributes = [];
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

	public bool $clearBlocks = false;

	public function __construct(?ActorBatch $moves = null){
		if($moves !== null){
			$this->copyActors($moves);
		}
	}

	public function isActorHistoryValid(int $id) : bool{
		return $this->correction === null && $this->gameMode === null && parent::isActorHistoryValid($id);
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
		$this->clearActorHistory();
		$this->blocks = [];
		$this->sections = $this->sectionBlocks = $this->actorSizes = [];
		$this->clearSections = false;
		$this->chunkBounds = null;
		$this->clearBlocks = false;
	}
}
