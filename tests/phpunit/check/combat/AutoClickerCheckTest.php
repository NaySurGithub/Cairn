<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\AutoClickerCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\types\InputMode;
use Random\Engine\Mt19937;
use Random\Randomizer;
use function exp;
use function intdiv;
use function round;

final class AutoClickerCheckTest extends TestCase{
	private AutoClickerCheck $check;
	private int $tick = 0;
	private int $mode = InputMode::MOUSE_KEYBOARD;
	private int $now = 2_000_000_000;

	protected function setUp() : void{
		$this->check = new AutoClickerCheck();
	}

	private function click(int $interval, int $batch = 1, int $target = 1) : bool{
		for($i = 0; $i < $interval; ++$i){
			++$this->tick;
			$this->now = 2_000_000_000 + intdiv($this->tick, $batch) * $batch * 50_000_000;
			$this->check->recordInput($this->tick, $this->mode, $this->now);
		}
		return $this->check->recordAttack($target, $this->now);
	}

	/** @return iterable<string, array{int, float, int}> */
	public static function clocks() : iterable{
		foreach([InputMode::MOUSE_KEYBOARD, InputMode::GAME_PAD, InputMode::TOUCHSCREEN] as $mode){
			yield "slow $mode" => [$mode, 3.0, 1];
			yield "fractional $mode" => [$mode, 1.65, 1];
			yield "two clicks in some ticks $mode" => [$mode, 0.8, 1];
			yield "batched $mode" => [$mode, 2.0, 4];
		}
	}

	#[DataProvider("clocks")]
	public function testClockedAttacks(int $mode, float $period, int $batch) : void{
		$this->mode = $mode;
		$alerts = 0;
		$this->click(1, $batch);
		for($i = 1; $i <= 160; ++$i){
			$delta = (int) round($period * $i) - (int) round($period * ($i - 1));
			$flag = $this->click($delta, $batch);
			if($i < 80){
				self::assertFalse($flag);
			}
			$alerts += (int) $flag;
		}
		self::assertGreaterThan(0, $alerts, $this->check->getReport());
	}

	public function testPatternWithSameHistogramAsUnorderedSample() : void{
		$pattern = [1, 3, 1, 2, 1, 4, 2, 3];
		$random = new Randomizer(new Mt19937(717));
		foreach([false, true] as $shuffle){
			$this->check->reset();
			$this->click(1);
			$flags = 0;
			for($i = 0; $i < 30; ++$i){
				foreach($shuffle ? $random->shuffleArray($pattern) : $pattern as $gap){
					$flags += (int) $this->click($gap);
				}
			}
			self::assertSame($shuffle ? 0 : 2, $flags);
			if(!$shuffle){
				self::assertStringContainsString("repeated intervals", $this->check->getMeasurement());
			}
		}
	}

	public function testGradualSlowdownWithQuantizedClock() : void{
		$time = 0.0;
		$flags = 0;
		$this->click(1);
		for($i = 0; $i < 200; ++$i){
			$previous = $time;
			$time += 1.5 + 0.65 * (1.0 - exp(-$i / 35.0));
			$flags += (int) $this->click((int) round($time) - (int) round($previous));
		}
		self::assertGreaterThan(0, $flags, $this->check->getReport());
	}

	public function testVariableTempoWithEffortAndRecovery() : void{
		$random = new Randomizer(new Mt19937(4225));
		foreach([1.2, 1.6, 2.0, 2.8, 3.4] as $period){
			$time = 0.0;
			$drift = 0.0;
			for($bout = 0; $bout < 30; ++$bout){
				self::assertFalse($this->click(25));
				for($i = 0; $i < 180; ++$i){
					$previous = $time;
					$drift = 0.75 * $drift + $random->getInt(-120, 120) / 1000;
					$work = 0.2 * (1 - exp(-$i / 80));
					$time += $period * (1.0 + $work + $drift + $random->getInt(-170, 170) / 1000);
					self::assertFalse($this->click((int) round($time) - (int) round($previous)), $this->check->getReport());
				}
			}
		}
	}

	public function testShortTargetLossPreservesCompleteBlocksOnly() : void{
		$flags = 0;
		foreach([5, 14, 8, 17] as $miss){
			self::assertFalse($this->click(18));
			for($i = 0; $i < 25; ++$i){
				$flags += (int) $this->click($i === $miss ? 2 : 1);
			}
		}
		self::assertSame(1, $flags);
		self::assertStringContainsString("76/80 intervals", $this->check->getMeasurement());
	}

	public function testHighRateAloneAndDuplicateAttacksAreInsufficient() : void{
		$random = new Randomizer(new Mt19937(43));
		for($i = 0; $i < 80; ++$i){
			self::assertFalse($this->click(15));
			$block = $random->shuffleArray([0, 2, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1]);
			foreach($block as $gap){
				self::assertFalse($this->click($gap));
			}
		}
	}

	public function testInterruptionsAndStalledDeliveryCannotBuildEvidence() : void{
		foreach([1, 2, 3, 4] as $case){
			$this->check->reset();
			for($run = 0; $run < 5; ++$run){
				for($i = 0; $i < 60; ++$i){
					self::assertFalse($this->click(2));
				}
				match($case){
					1 => $this->click(55),
					2 => ++$this->tick,
					3 => $this->mode = $this->mode === InputMode::GAME_PAD ? InputMode::MOUSE_KEYBOARD : InputMode::GAME_PAD,
					4 => $this->click(0, target: 2)
				};
			}
		}
		$this->check->reset();
		for($i = 0; $i < 600; ++$i){
			$this->check->recordInput(++$this->tick, $this->mode, $this->now);
			self::assertFalse($this->check->recordAttack(1, $this->now));
		}
	}
}
