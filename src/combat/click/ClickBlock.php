<?php

declare(strict_types=1);

namespace cairn\combat\click;

use function array_count_values;
use function array_search;
use function implode;
use function max;

/** @internal */
final readonly class ClickBlock{
	public const SIZE = 20;

	public int $mode;
	public int $matches;
	public int $duplicates;

	/** @param list<int> $intervals */
	public function __construct(private array $intervals){
		if(count($intervals) !== self::SIZE){
			throw new \InvalidArgumentException("Expected " . self::SIZE . " click intervals");
		}
		$counts = array_count_values($intervals);
		$this->matches = max($counts);
		$this->mode = (int) array_search($this->matches, $counts, true);
		$this->duplicates = $counts[0] ?? 0;
	}

	public function getTrace() : string{
		return implode(" ", $this->intervals);
	}
}
