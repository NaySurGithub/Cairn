<?php

declare(strict_types=1);

final class TickCpu{
	/** @var list<float> */
	private array $samples = [];
	private int $startUs;

	private static function now() : int{
		/** @var array<string, int>|false $usage */
		$usage = getrusage();
		if($usage === false || !isset($usage["ru_utime.tv_sec"], $usage["ru_stime.tv_sec"], $usage["ru_utime.tv_usec"], $usage["ru_stime.tv_usec"])){
			throw new RuntimeException("Process CPU time is unavailable on this platform");
		}
		return ($usage["ru_utime.tv_sec"] + $usage["ru_stime.tv_sec"]) * 1_000_000 + $usage["ru_utime.tv_usec"] + $usage["ru_stime.tv_usec"];
	}

	public function start() : void{
		$this->startUs = self::now();
	}

	public function stop() : void{
		$this->samples[] = (self::now() - $this->startUs) / 1000;
	}

	public function report() : void{
		sort($this->samples, SORT_NUMERIC);
		$count = count($this->samples);
		printf("Full tick CPU   mean %.3f ms   p99 %.3f ms\n", array_sum($this->samples) / $count, $this->samples[(int) ceil($count * 0.99) - 1]);
	}
}
