<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use cairn\movement\MovementTerrain;
use cairn\state\BlockState;
use InvalidArgumentException;
use function is_array;
use function is_bool;
use function is_int;

final readonly class BlockPalette{
	/** @param array<int, BlockState> $blocks */
	private function __construct(
		public int $protocol,
		public bool $hashed,
		private array $blocks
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
		return new self($protocol, $hashed, $blocks);
	}

	public function get(int $runtimeId) : ?BlockState{
		return $this->blocks[$runtimeId & 0xffffffff] ?? null;
	}
}
