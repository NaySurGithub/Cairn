<?php

declare(strict_types=1);

namespace cairn\tests\platform\aquarelay;

use cairn\platform\aquarelay\BlockPalette;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BlockPaletteTest extends TestCase{
	private const PALETTE = [
		"protocol" => 1, "hashed" => true, "blocks" => [0 => "air", -1 => "solid", 2 => "solid"]
	];

	public function testBreakTimesApplyOnlyToTheSelectedRuntimeId() : void{
		self::assertFalse(BlockPalette::fromArray(self::PALETTE)->hasBreakLimits);
		$palette = BlockPalette::fromArray(self::PALETTE + ["minimum-break-ticks" => [0xffffffff => 12]]);
		self::assertTrue($palette->hasBreakLimits);
		self::assertSame(12, $palette->get(-1)?->minimumBreakTicks);
		self::assertNull($palette->get(2)?->minimumBreakTicks);
	}

	public function testRejectAmbiguousOrUnknownBreakTimes() : void{
		foreach([[0 => 20], [3 => 10], [2 => 0], [2 => 1.5], [-1 => 10, 0xffffffff => 11]] as $limits){
			try{
				BlockPalette::fromArray(self::PALETTE + ["minimum-break-ticks" => $limits]);
				self::fail("Invalid break time was accepted");
			}catch(InvalidArgumentException){
				$this->addToAssertionCount(1);
			}
		}
	}
}
