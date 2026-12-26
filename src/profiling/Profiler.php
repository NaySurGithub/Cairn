<?php

declare(strict_types=1);

namespace cairn\profiling;

use function max;
use function sprintf;

final class Profiler{
	/** @var array<string, array{calls: int, total: int, max: int}> */
	private array $samples = [];

	public function __construct(private bool $enabled){}

	public function isEnabled() : bool{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled) : void{
		$this->enabled = $enabled;
	}

	public function reset() : void{
		$this->samples = [];
	}

	public function record(string $name, int $durationNs) : void{
		if(!$this->enabled){
			return;
		}
		$this->samples[$name] ??= ["calls" => 0, "total" => 0, "max" => 0];
		$sample = &$this->samples[$name];
		++$sample["calls"];
		$sample["total"] += $durationNs;
		$sample["max"] = max($sample["max"], $durationNs);
	}

	/** @return array<string, string> */
	public function getReport() : array{
		$lines = [];
		foreach($this->samples as $name => $sample){
			$lines[$name] = sprintf("%d %s, %.2f us avg, %.2f us max, %.2f ms total",
				$sample["calls"], $sample["calls"] === 1 ? "call" : "calls", $sample["total"] / $sample["calls"] / 1000, $sample["max"] / 1000, $sample["total"] / 1_000_000);
		}
		return $lines;
	}
}
