<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use cairn\network\TransactionQueue;
use cairn\state\BlockSection;
use cairn\state\BlockState;
use cairn\state\Position;
use cairn\state\WorldView;
use pocketmine\math\AxisAlignedBB;
use function abs;
use function count;
use function floor;
use function round;

final class ClientWorld implements WorldView{
	private bool $active = true;
	private int $nowNs = 0;
	private int $wireRevision = -1;
	private int $confirmedRevision = -1;
	/** @var array<string, BlockSection> */
	private array $sections = [];
	/** @var array<string, BlockState> */
	private array $blocks = [];

	/** @var array{float|int, float|int, float|int, float, bool}|null */
	private ?array $lastSupport = null;

	public function __construct(private TransactionQueue $queue, private ?BlockPalette $palette){}

	public function beginInput(int $nowNs) : void{
		$this->nowNs = $nowNs;
		$wire = $this->queue->terrainRevision();
		$confirmed = $this->queue->getConfirmed()->terrainRevision();
		if($wire !== $this->wireRevision || $confirmed !== $this->confirmedRevision){
			$this->wireRevision = $wire;
			$this->confirmedRevision = $confirmed;
			$this->clearCache();
		}
	}

	private function clearCache() : void{
		$this->sections = $this->blocks = [];
		$this->lastSupport = null;
	}

	public function close() : void{
		$this->active = false;
		$this->clearCache();
	}

	public function isLoaded() : bool{
		return $this->active;
	}

	public function isInLoadedTerrain(Position $position) : bool{
		return $this->section((int) floor($position->x) >> 4, (int) floor($position->y) >> 4, (int) floor($position->z) >> 4) !== null;
	}

	public function isChunkLoaded(int $x, int $z) : bool{
		//the actual coverage is checked per subchunk by getBlockAt()
		return $this->active && $this->palette !== null;
	}

	private function section(int $x, int $y, int $z) : ?BlockSection{
		$key = "$x:$y:$z";
		if(isset($this->sections[$key])){
			return $this->sections[$key];
		}
		//an unsettled section may become usable as the reply ages, without another packet
		if(!$this->active || $this->palette === null || $this->queue->hasUnsettledSection($key, $this->nowNs)){
			return null;
		}
		$section = $this->queue->getConfirmed()->getSection($key);
		if($section !== null){
			if(count($this->sections) >= 16){
				$this->sections = [];
			}
			$this->sections[$key] = $section;
		}
		return $section;
	}

	public function getBlockAt(int $x, int $y, int $z) : ?BlockState{
		$key = "$x:$y:$z";
		if(isset($this->blocks[$key])){
			return $this->blocks[$key];
		}
		$block = $this->resolveBlock($x, $y, $z);
		if($block !== null){
			if(count($this->blocks) >= 64){
				$this->blocks = [];
			}
			$this->blocks[$key] = $block;
		}
		return $block;
	}

	private function resolveBlock(int $x, int $y, int $z) : ?BlockState{
		$sx = $x >> 4;
		$sy = $y >> 4;
		$sz = $z >> 4;
		$section = $this->section($sx, $sy, $sz);
		if($section === null || $this->palette === null){
			return null;
		}
		$confirmed = $this->queue->getConfirmed();
		$key = "$sx:$sy:$sz";
		$extra = $confirmed->getSectionBlock($key, $x, $y, $z, 1) ?? $section->runtimeId($x, $y, $z, 1);
		if($extra !== null){
			$block = $this->palette->get($extra);
			if($block === null || $block->hazard || $block->solid || $block->terrain !== 0){
				return null;
			}
		}elseif($section->hasLayer(1)){
			return null;
		}
		$id = $confirmed->getSectionBlock($key, $x, $y, $z, 0) ?? $section->runtimeId($x, $y, $z, 0);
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
		$previous = $this->lastSupport;
		if($previous !== null && $previous[0] === $position->x && $previous[1] === $position->y &&
			$previous[2] === $position->z && $previous[3] === $width){
			return $previous[4];
		}
		if(!$this->isInLoadedTerrain($position)){
			return null;
		}
		$nearest = (int) round($position->y);
		$aligned = abs($position->y - $nearest) <= 0.035;
		$base = $aligned ? $nearest : (int) floor($position->y);
		$top = (int) floor($position->y + 1.8);
		$radius = $width * 0.5;
		$xMax = (int) floor($position->x + $radius - 0.000001);
		$zMax = (int) floor($position->z + $radius - 0.000001);
		$support = false;
		$liquid = null;
		for($x = (int) floor($position->x - $radius); $x <= $xMax; ++$x){
			for($z = (int) floor($position->z - $radius); $z <= $zMax; ++$z){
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
		$this->lastSupport = [$position->x, $position->y, $position->z, $width, $support];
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
