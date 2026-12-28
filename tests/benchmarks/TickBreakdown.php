<?php

declare(strict_types=1);

final class TickBreakdown{
	/** @var array<string, int> */
	private array $current = [];
	/** @var array<string, list<int>> */
	private array $samples = [];
	private int $ticks = 0;

	public function record(string $name, int $ns) : void{
		$this->current[$name] = ($this->current[$name] ?? 0) + $ns;
	}

	public function finish(bool $measured) : void{
		if($measured){
			foreach($this->current as $name => $ns){
				$this->samples[$name][] = $ns;
			}
			++$this->ticks;
		}
		$this->current = [];
	}

	public function report() : void{
		$totals = array_map(array_sum(...), $this->samples);
		arsort($totals);
		$total = array_sum($totals);
		foreach($totals as $name => $ns){
			//include ticks where this event never fired
			$times = array_pad($this->samples[$name], $this->ticks, 0);
			sort($times, SORT_NUMERIC);
			printf("%-24s mean %6.3f ms   median %6.3f ms   p99 %6.3f ms   %5.1f%% of handler time\n",
				$name, $ns / $this->ticks / 1e6, $times[intdiv($this->ticks - 1, 2)] / 1e6,
				$times[(int) ceil($this->ticks * 0.99) - 1] / 1e6, $ns * 100 / max(1, $total));
		}
	}
}
