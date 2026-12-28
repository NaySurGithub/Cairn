<?php

declare(strict_types=1);

namespace cairn\tests\check\world;

use cairn\check\world\NukerCheck;
use cairn\platform\bedrock\BlockActions;
use cairn\tests\fixture\SimulatedInput;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerBlockActionWithBlockInfo;

final class NukerCheckTest extends TestCase{
	public function testTimingAndMissingEvidence() : void{
		$check = new NukerCheck();
		$check->beginInput(50);
		self::assertNull($check->predict(1, 2, 3, 0));
		self::assertNull($check->predict(1, 2, 3, 0));
		self::assertSame(0, $check->predict(2, 2, 3, 0));
		$check->start(3, 2, 3, 0);
		self::assertNull($check->predict(4, 2, 3, 0));
		$check->start(5, 2, 3, 0);
		$check->abort();
		self::assertNull($check->predict(5, 2, 3, 0));
		$check->start(6, 2, 3, 0);
		$check->beginInput(49);
		self::assertNull($check->predict(6, 2, 3, 1));
		$check->start(7, 2, 3, 1);
		$check->beginInput(100);
		self::assertNull($check->predict(7, 2, 3, 1));
		self::assertFalse(NukerCheck::isTooFast(null, 1000));
		self::assertFalse(NukerCheck::isTooFast(0, 2.99));
		self::assertFalse(NukerCheck::isTooFast(3, 5));
		self::assertTrue(NukerCheck::isTooFast(0, 5));
	}

	public function testBatchedTicksAndServerStalls() : void{
		$check = new NukerCheck();
		$check->beginInput(10);
		$check->start(1, 2, 3, 0);
		for($tick = 11; $tick <= 55; ++$tick){
			$check->beginInput($tick);
		}
		$check->start(1, 2, 3, 0);
		self::assertSame(45, $check->predict(1, 2, 3, 0));
		$check->start(4, 2, 3, 0);
		$check->beginInput(56);
		self::assertSame(45, $check->predict(4, 2, 3, 2_250_000_000));
	}

	public function testPredictionsAreOrderedAndContinueIsNotAStart() : void{
		$packet = new SimulatedInput(7);
		$a = new BlockPosition(2, 3, 4);
		$b = new BlockPosition(2, 3, 5);
		$actions = new \ReflectionProperty(PlayerAuthInputPacket::class, "blockActions");
		$actions->setValue($packet, [
			new PlayerBlockActionWithBlockInfo(PlayerAction::CONTINUE_DESTROY_BLOCK, $a, 1),
			new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, $a, 1),
			new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, $a, 1)
		]);
		self::assertFalse(BlockActions::hasDistinctPredictions($packet));
		$actions->setValue($packet, [...($packet->getBlockActions() ?? []), new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, $b, 1)]);
		self::assertTrue(BlockActions::hasDistinctPredictions($packet));
		$seen = [];
		self::assertTrue(BlockActions::input(new NukerCheck(), $packet, 0, static function(int $x, int $y, int $z, ?int $ticks) use (&$seen) : bool{
			$seen[] = [$x, $y, $z, $ticks];
			return $ticks === 0;
		}));
		self::assertSame([[2, 3, 4, null], [2, 3, 4, null], [2, 3, 5, 0]], $seen);
	}
}
