<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use cairn\core\movement\MovementTerrain;
use cairn\core\state\BlockState;
use InvalidArgumentException;
use function is_array;
use function is_bool;
use function is_int;

final readonly class BlockPalette{
	/** @param array<int, BlockState> $blocks */
	private function __construct(
		public int $protocol,
		public bool $hashed,
		private array $blocks,
		public bool $hasBreakLimits
	){}

	/** @param mixed[] $data */
	public static function fromArray(array $data) : self{
		$protocol = $data["protocol"] ?? null;
		$hashed = $data["hashed"] ?? null;
		$ids = $data["blocks"] ?? null;
		if(!is_int($protocol) || !is_bool($hashed) || !is_array($ids)){
			throw new InvalidArgumentException("Invalid block palette");
		}
		$types = [
			"air" => new BlockState(MovementTerrain::NORMAL, air: true),
			"solid" => new BlockState(MovementTerrain::NORMAL, true),
			"slippery" => new BlockState(MovementTerrain::SLIPPERY, true),
			"bounce" => new BlockState(MovementTerrain::BOUNCE, true),
			"cushion" => new BlockState(MovementTerrain::NORMAL, true, fallExempt: true),
			"liquid" => new BlockState(MovementTerrain::BOUNCE, hazard: true, liquid: true),
			"climbable" => new BlockState(MovementTerrain::CLIMBABLE)
		];
		$blocks = [];
		foreach($ids as $id => $type){
			if(!is_int($id) || !is_string($type) || !isset($types[$type]) || $id > 0xffffffff || $id < -0x80000000){
				throw new InvalidArgumentException("Invalid runtime ID or block geometry");
			}
			$blocks[$id & 0xffffffff] = $types[$type];
		}
		$limits = $data["minimum-break-ticks"] ?? [];
		if(!is_array($limits)){
			throw new InvalidArgumentException("Invalid minimum-break-ticks mapping");
		}
		foreach($limits as $id => $ticks){
			if(!is_int($id) || $id > 0xffffffff || $id < -0x80000000 || !is_int($ticks) || $ticks < 1){
				throw new InvalidArgumentException("Expected a runtime ID and a positive minimum break time in ticks");
			}
			$id &= 0xffffffff;
			$block = $blocks[$id] ?? null;
			if($block === null || !$block->solid || $block->minimumBreakTicks !== null){
				throw new InvalidArgumentException("Expected one break limit per known solid runtime ID");
			}
			$blocks[$id] = new BlockState($block->terrain, $block->solid, $block->hazard, $block->fallExempt, minimumBreakTicks: $ticks);
		}
		return new self($protocol, $hashed, $blocks, $limits !== []);
	}

	public function get(int $runtimeId) : ?BlockState{
		return $this->blocks[$runtimeId & 0xffffffff] ?? null;
	}
}
