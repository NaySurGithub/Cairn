<?php

declare(strict_types=1);

namespace cairn\check\combat;

use cairn\combat\click\ClickBlock;
use cairn\combat\click\ClickRhythm;
use pocketmine\network\mcpe\protocol\types\InputMode;
use function abs;
use function count;
use function exp;
use function max;
use function sprintf;

final class AutoClickerCheck{
	public const NAME = "auto-clicker-a";

	private const TICK_NS = 50_000_000;
	private const REST_TICKS = 12;
	private const RECOVERY_TICKS = 160.0;
	private const EFFORT_PER_CLICK = 0.025;

	private ?int $mode = null;
	private int $sequence = 0;
	private int $inputNs = 0;
	private ?int $lastClick = null;
	private int $lastTarget = 0;
	private int $sameTick = 0;
	private float $load = 0.0;
	private int $blockNs = 0;
	private int $lastBlockNs = 0;
	private int $lastWindowNs = 0;
	private ?ClickBlock $block = null;
	private int $steadyBlocks = 0;
	private int $matches = 0;
	private int $duplicates = 0;
	/** @var list<int> */
	private array $intervals = [];
	/** @var list<int> */
	private array $times = [0];
	/** @var list<float> */
	private array $work = [0.0];
	private ?ClickRhythm $previous = null;
	private int $locked = 0;
	private int $repeating = 0;
	private int $windows = 0;
	private int $discarded = 0;
	private int $alerts = 0;
	private string $reason = "";

	public function reset() : void{
		$this->mode = $this->lastClick = null;
		$this->load = 0.0;
		$this->clearSeries();
		$this->clearEvidence();
	}

	private function clearEvidence() : void{
		$this->previous = $this->block = null;
		$this->steadyBlocks = $this->matches = $this->duplicates = 0;
		$this->repeating = $this->locked = 0;
	}

	private function clearSeries() : void{
		if(count($this->times) > 1){
			++$this->discarded;
		}
		$this->times = [0];
		$this->work = [0.0];
		$this->intervals = [];
	}

	public function recordInput(int $sequence, int $mode, int $nowNs) : void{
		if($this->mode !== null && ($this->mode !== $mode || $sequence !== $this->sequence + 1 ||
			$nowNs - $this->inputNs > 250_000_000 || $nowNs < $this->inputNs)){
			$this->reset();
		}
		$this->mode = $mode;
		$this->sequence = $sequence;
		$this->inputNs = $nowNs;
	}

	public function recordAttack(int $target, int $nowNs) : bool{
		if(($this->mode !== InputMode::MOUSE_KEYBOARD && $this->mode !== InputMode::TOUCHSCREEN && $this->mode !== InputMode::GAME_PAD) ||
			$nowNs - $this->inputNs > 150_000_000 || $nowNs < $this->inputNs){
			$this->reset();
			return false;
		}

		//the transaction carries no hardware timestamp. a network burst isn't a burst of clicks
		$gap = $this->lastClick === null ? null : $this->sequence - $this->lastClick;
		if($gap === 0 && ($target !== $this->lastTarget || ++$this->sameTick > 3)){
			$this->reset();
			return false;
		}
		if($gap !== 0){
			$this->sameTick = 1;
		}
		$this->lastClick = $this->sequence;
		$this->lastTarget = $target;

		//predict the next interval from effort already spent. recovery continues during pauses
		$effort = $this->load;
		$this->load *= exp(-($gap ?? 0) / self::RECOVERY_TICKS);
		$this->load += (1.0 - $this->load) * self::EFFORT_PER_CLICK;
		if($gap === null || $gap > self::REST_TICKS){
			$this->clearSeries();
			if($gap === null || $gap > 50){
				$this->clearEvidence();
			}
			$this->blockNs = $nowNs;
			return false;
		}

		$i = count($this->times) - 1;
		$this->times[] = $ticks = $this->times[$i] + $gap;
		$this->work[] = $this->work[$i] + $effort;
		$this->intervals[] = $gap;
		if(count($this->intervals) < ClickBlock::SIZE){
			return false;
		}

		$elapsed = $nowNs - $this->blockNs;
		$expected = ($ticks - $this->times[$i + 1 - ClickBlock::SIZE]) * self::TICK_NS;
		if($expected <= 0 || abs($elapsed - $expected) > max(150_000_000, $expected * 0.15)){
			$this->reset();
			return false;
		}

		$block = new ClickBlock($this->intervals);
		$this->intervals = [];
		$this->blockNs = $nowNs;
		$previousMode = $this->block?->mode;
		$this->block = $block;
		if($previousMode !== $block->mode || $nowNs - $this->lastBlockNs > 6_000_000_000 || $block->matches < 18){
			$this->steadyBlocks = $this->matches = $this->duplicates = 0;
		}
		$this->lastBlockNs = $nowNs;
		if($block->mode > 0 && $block->matches >= 18){
			++$this->steadyBlocks;
			$this->matches += $block->matches;
			$this->duplicates += $block->duplicates;
		}

		//an occasional missed target breaks phase, but needn't erase a completed block
		$reason = $i + 1 === ClickRhythm::INTERVALS ? $this->analyseWindow() : null;
		if($this->steadyBlocks >= 4){
			if($this->matches >= 74 && $this->duplicates <= 1){
				$reason ??= sprintf("%d/80 intervals at %d t", $this->matches, $block->mode);
			}
			$this->steadyBlocks = $this->matches = $this->duplicates = 0;
		}
		if($reason === null){
			return false;
		}
		$this->reason = $reason;
		++$this->alerts;
		$this->repeating = $this->locked = 0;
		$this->steadyBlocks = $this->matches = $this->duplicates = 0;
		return true;
	}

	public function getLastBlock() : ?ClickBlock{
		return $this->block;
	}

	private function analyseWindow() : ?string{
		$window = ClickRhythm::measure($this->times, $this->work);
		$this->times = [0];
		$this->work = [0.0];
		++$this->windows;
		$previous = $this->previous;
		$this->previous = $window;

		$consistent = $previous !== null && $this->blockNs - $this->lastWindowNs <= 12_000_000_000 &&
			abs($previous->period - $window->period) <= $previous->period * 0.2;
		$this->lastWindowNs = $this->blockNs;
		$this->locked = self::isClocked($window) ? ($consistent ? $this->locked + 1 : 1) : 0;
		$this->repeating = $window->repeat > 1 && $window->agreement >= 0.9 ?
			($consistent && $previous->repeat === $window->repeat ? $this->repeating + 1 : 1) : 0;

		//one transaction per frame can be a saturated input stream
		$required = $window->repeat === 1 && $window->period === 1.0 ? 4 : ($window->repeat === 1 ? 2 : 3);
		return match(true){
			$this->repeating >= 3 => "repeated intervals",
			$this->locked >= $required => "clocked intervals",
			default => null
		};
	}

	private static function isClocked(ClickRhythm $window) : bool{
		//a uniformly rounded clock has phase variance 1/12 tick squared
		return $window->spread <= 1.17 && $window->rms <= 0.315 && $window->drift <= 0.71;
	}

	public function getMeasurement() : string{
		return $this->reason . ($this->previous !== null ? " | " . $this->previous->getReport() : "");
	}

	public function getReport() : string{
		return sprintf("%d/%d intervals, %d windows, %d discarded, %d flags, %d steady blocks, %s", count($this->times) - 1,
			ClickRhythm::INTERVALS, $this->windows, $this->discarded, $this->alerts, $this->steadyBlocks, $this->previous?->getReport() ?? "learning");
	}
}
