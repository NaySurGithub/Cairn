<?php

declare(strict_types=1);

namespace cairn\tests\check\network;

use cairn\check\network\InputRateCheck;
use PHPUnit\Framework\TestCase;
use function intdiv;
use function max;

final class InputRateCheckTest extends TestCase{

	public function testRegularInputsAtConfiguredLimit() : void{
		foreach([20, 22, 30] as $rate){
			$check = new InputRateCheck($rate);
			for($i = 0; $i <= 2000; ++$i){
				self::assertFalse($check->recordInput(intdiv($i * 1_000_000_000, $rate)));
			}
		}
	}

	public function testSustainedExcessAndRecovery() : void{
		$check = new InputRateCheck();
		$reports = [];
		for($i = 0; $i <= 600; ++$i){
			$nowNs = $i * 40_000_000;
			if($check->recordInput($nowNs)){
				$reports[] = $nowNs;
			}
		}
		self::assertGreaterThan(1, count($reports));
		self::assertGreaterThanOrEqual(2_000_000_000, $reports[1] - $reports[0]);
		for($i = 0; $i < 300; ++$i){
			self::assertFalse($check->recordInput(25_000_000_000 + $i * 50_000_000));
			self::assertFalse($check->isExcess());
		}
	}

	public function testDelayedBatchDrainsAtNormalSpeed() : void{
		$check = new InputRateCheck();
		for($i = 0; $i < 60; ++$i){
			self::assertFalse($check->recordInput(0));
		}
		for($i = 1; $i <= 200; ++$i){
			self::assertFalse($check->recordInput($i * 50_000_000));
		}
	}

	public function testTwoSecondDelayAndCatchUp() : void{
		$check = new InputRateCheck();
		$last = 0;
		for($i = 0; $i < 2400; ++$i){
			$delay = match($i % 120){
				0 => 2_000_000_000,
				1, 2 => 1_000_000_000,
				default => ($i * 7919 % 100) * 1_000_000
			};
			$last = max($last, $i * 50_000_000 + $delay);
			self::assertFalse($check->recordInput($last));
			self::assertFalse($check->isExcess());
		}
	}

	public function testRepeatedTwoSecondBatches() : void{
		foreach([40, 60] as $batchSize){
			$check = new InputRateCheck();
			$reports = 0;
			for($batch = 0; $batch < 30; ++$batch){
				for($input = 0; $input < $batchSize; ++$input){
					if($check->recordInput($batch * 2_000_000_000, 250_000_000)){
						++$reports;
					}
				}
			}
			self::assertSame($batchSize === 60, $reports > 0);
		}
	}

	public function testExcessIsLimitedWithoutBlockingNormalRate() : void{
		$check = new InputRateCheck();
		$admitted = 0;
		for($i = 0; $i < 1000; ++$i){
			$check->recordInput($i * 20_000_000);
			if(!$check->isExcess() && $i >= 500){
				++$admitted;
			}
		}
		self::assertSame(220, $admitted);
	}
}
