<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use cairn\core\network\AcknowledgedState;
use cairn\core\network\TransactionQueue;
use cairn\core\state\BlockSection;
use cairn\core\state\BlockState;
use cairn\core\state\Position;
use cairn\core\state\WorldView;
use pocketmine\math\AxisAlignedBB;
use function abs;
use function count;
use function floor;
use function round;

final class ClientWorld implements WorldView{
	private readonly AcknowledgedState $confirmed;
	private bool $active = true;
	private int $nowNs = 0;
	private int $wireRevision = -1;
	private int $confirmedRevision = -1;
	/** @var array<string, BlockSection> */
	private array $sections = [];
	/** @var array<int, array<int, array<int, BlockState>>> */
	private array $blocks = [];
	private int $blockCount = 0;
	private ?int $loadedX = null;
	private int $loadedY;
	private int $loadedZ;

	private bool $lastSupport;
	private int|float|null $supportY = null;
	private int|float $supportX;
	private int|float $supportZ;
	private float $supportWidth;
	private int $supportMinX;
	private int $supportMaxX;
	private int $supportMinZ;
	private int $supportMaxZ;

	public function __construct(private TransactionQueue $queue, private ?BlockPalette $palette){
		$this->confirmed = $queue->getConfirmed();
	}

	public function beginInput(int $nowNs) : void{
		$this->nowNs = $nowNs;
		$wire = $this->queue->terrainRevision();
		$confirmed = $this->confirmed->terrainRevision();
		if($wire !== $this->wireRevision || $confirmed !== $this->confirmedRevision){
			$this->wireRevision = $wire;
			$this->confirmedRevision = $confirmed;
			$this->clearCache();
		}
	}

	private function clearCache() : void{
		$this->sections = $this->blocks = [];
		$this->blockCount = 0;
		$this->loadedX = null;
		$this->supportY = null;
	}

	public function close() : void{
		$this->active = false;
		$this->clearCache();
	}

	public function isLoaded() : bool{
		return $this->active;
	}

	public function isInLoadedTerrain(Position $position) : bool{
		$x = (int) floor($position->x) >> 4;
		$y = (int) floor($position->y) >> 4;
		$z = (int) floor($position->z) >> 4;
		if($this->loadedX === $x && $this->loadedY === $y && $this->loadedZ === $z){
			return true;
		}
		if($this->section("$x:$y:$z") === null){
			return false;
		}
		$this->loadedX = $x;
		$this->loadedY = $y;
		$this->loadedZ = $z;
		return true;
	}

	public function isChunkLoaded(int $x, int $z) : bool{
		//the actual coverage is checked per subchunk by getBlockAt()
		return $this->active && $this->palette !== null;
	}

	private function section(string $key) : ?BlockSection{
		if(isset($this->sections[$key])){
			return $this->sections[$key];
		}
		//an unsettled section may become usable as the reply ages, without another packet
		if(!$this->active || $this->palette === null || $this->queue->hasUnsettledSection($key, $this->nowNs)){
			return null;
		}
		$section = $this->confirmed->getSection($key);
		if($section !== null){
			if(count($this->sections) >= 16){
				$this->sections = [];
			}
			$this->sections[$key] = $section;
		}
		return $section;
	}

	public function getBlockAt(int $x, int $y, int $z) : ?BlockState{
		$block = $this->blocks[$x][$z][$y] ?? null;
		if($block !== null){
			return $block;
		}
		$block = $this->resolveBlock($x, $y, $z);
		if($block !== null){
			if($this->blockCount >= 64){
				$this->blocks = [];
				$this->blockCount = 0;
			}
			$this->blocks[$x][$z][$y] = $block;
			++$this->blockCount;
		}
		return $block;
	}

	private function resolveBlock(int $x, int $y, int $z) : ?BlockState{
		$sx = $x >> 4;
		$sy = $y >> 4;
		$sz = $z >> 4;
		$key = "$sx:$sy:$sz";
		$section = $this->section($key);
		if($section === null || $this->palette === null){
			return null;
		}
		$extra = $this->confirmed->getSectionBlock($key, $x, $y, $z, 1) ?? $section->runtimeId($x, $y, $z, 1);
		if($extra !== null){
			$block = $this->palette->get($extra);
			if($block === null || $block->hazard || $block->solid || $block->terrain !== 0){
				return null;
			}
		}elseif($section->hasLayer(1)){
			return null;
		}
		$id = $this->confirmed->getSectionBlock($key, $x, $y, $z, 0) ?? $section->runtimeId($x, $y, $z, 0);
		if($id === null){
			if($section->hasLayer(0)){
				return null;
			}
			/** @var BlockState|null $air */
			static $air = null;
			return $air ??= new BlockState(0, air: true);
		}
		return $this->palette->get($id);
	}

	public function standingSupport(Position $position, float $width) : ?bool{
		//stationary inputs can reuse a known result without rounding the footprint again
		if($this->supportY === $position->y && $this->supportX === $position->x &&
			$this->supportZ === $position->z && $this->supportWidth === $width && $width >= 0.000002){
			return $this->lastSupport;
		}
		//moving within the same footprint doesn't change any of the blocks being tested
		$radius = $width * 0.5;
		$xMin = (int) floor($position->x - $radius);
		$xMax = (int) floor($position->x + $radius - 0.000001);
		$zMin = (int) floor($position->z - $radius);
		$zMax = (int) floor($position->z + $radius - 0.000001);
		if($this->supportY === $position->y && $radius >= 0.000001 &&
			$this->supportMinX === $xMin && $this->supportMaxX === $xMax &&
			$this->supportMinZ === $zMin && $this->supportMaxZ === $zMax){
			$this->supportX = $position->x;
			$this->supportZ = $position->z;
			$this->supportWidth = $width;
			return $this->lastSupport;
		}
		if(!$this->isInLoadedTerrain($position)){
			return null;
		}
		$nearest = (int) round($position->y);
		$aligned = abs($position->y - $nearest) <= 0.035;
		$base = $aligned ? $nearest : (int) floor($position->y);
		$top = (int) floor($position->y + 1.8);
		$support = false;
		$liquid = null;
		for($x = $xMin; $x <= $xMax; ++$x){
			for($z = $zMin; $z <= $zMax; ++$z){
				//the surface of a liquid can be slightly below the block boundary
				$bottom = $base;
				if($base < $nearest && $position->y >= $nearest - 0.12 && $this->getBlockAt($x, $base, $z)?->liquid){
					$bottom = $nearest;
				}
				$block = $this->getBlockAt($x, $bottom - 1, $z);
				if($block === null || (!$block->liquid && ($block->hazard || $block->terrain >= 2))){
					return null;
				}
				if($liquid !== null && $liquid !== $block->liquid){
					return null;
				}
				$liquid = $block->liquid;
				for($y = $bottom; $y <= $top; ++$y){
					$body = $this->getBlockAt($x, $y, $z);
					if($body === null || ($liquid && !$body->air) || $body->solid || $body->hazard || $body->terrain >= 2){
						return null;
					}
				}
				$support = $support || ($aligned && $block->solid);
			}
		}
		$this->supportY = $position->y;
		$this->supportX = $position->x;
		$this->supportZ = $position->z;
		$this->supportWidth = $width;
		$this->supportMinX = $xMin;
		$this->supportMaxX = $xMax;
		$this->supportMinZ = $zMin;
		$this->supportMaxZ = $zMax;
		$this->lastSupport = $support;
		return $support;
	}

	public function getBlockCollisionBoxes(AxisAlignedBB $box) : ?array{
		if($box->maxX - $box->minX > 8 || $box->maxY - $box->minY > 8 || $box->maxZ - $box->minZ > 8){
			return null;
		}
		$hits = [];
		$maxX = (int) floor($box->maxX - 0.000001);
		$maxY = (int) floor($box->maxY - 0.000001);
		$maxZ = (int) floor($box->maxZ - 0.000001);
		for($x = (int) floor($box->minX); $x <= $maxX; ++$x){
			for($z = (int) floor($box->minZ); $z <= $maxZ; ++$z){
				for($y = (int) floor($box->minY); $y <= $maxY; ++$y){
					$block = $this->getBlockAt($x, $y, $z);
					if($block === null || $block->hazard || $block->terrain >= 2){
						return null;
					}
					if($block->solid){
						$hits[] = new AxisAlignedBB($x, $y, $z, $x + 1, $y + 1, $z + 1);
					}
				}
			}
		}
		return $hits;
	}

	public function hasSupport(AxisAlignedBB $box) : ?bool{
		$collision = $this->getBlockCollisionBoxes($box);
		return $collision !== null ? $collision !== [] : null;
	}
}
