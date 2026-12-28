<?php

declare(strict_types=1);

namespace cairn\core\state;

use function intdiv;
use function ord;

final readonly class BlockSection{
	/** @param list<array{int, string, list<int>}> $layers */
	public function __construct(private array $layers){}

	public function runtimeId(int $x, int $y, int $z, int $layer) : ?int{
		if(!isset($this->layers[$layer])){
			return null;
		}
		[$bits, $words, $palette] = $this->layers[$layer];
		if($bits === 0){
			return $palette[0];
		}
		$index = (($x & 15) << 8) | (($z & 15) << 4) | ($y & 15);
		$perWord = intdiv(32, $bits);
		$offset = intdiv($index, $perWord) << 2;
		$word = ord($words[$offset]) | (ord($words[$offset + 1]) << 8) |
			(ord($words[$offset + 2]) << 16) | (ord($words[$offset + 3]) << 24);
		return $palette[($word >> (($index % $perWord) * $bits)) & ((1 << $bits) - 1)] ?? null;
	}

	public function hasLayer(int $layer) : bool{
		return isset($this->layers[$layer]);
	}
}
