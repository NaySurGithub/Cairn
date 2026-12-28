<?php

declare(strict_types=1);

namespace cairn\tests\check\world;

use cairn\check\world\NukerCheck;
use cairn\platform\bedrock\BlockActions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\ItemInteractionData;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerBlockAction;
use pocketmine\network\mcpe\protocol\types\PlayerBlockActionStopBreak;
use pocketmine\network\mcpe\protocol\types\PlayerBlockActionWithBlockInfo;

final class BlockActionsTest extends TestCase{
	private function transaction(int $face = 1, int $type = UseItemTransactionData::ACTION_BREAK_BLOCK) : UseItemTransactionData{
		$data = $this->createStub(UseItemTransactionData::class);
		$data->method("getActionType")->willReturn($type);
		$data->method("getFace")->willReturn($face);
		$data->method("getBlockPosition")->willReturn(new BlockPosition(-3, 64, 5));
		return $data;
	}

	private function input(?UseItemTransactionData $data, PlayerBlockAction ...$actions) : PlayerAuthInputPacket{
		$packet = $this->createStub(PlayerAuthInputPacket::class);
		$packet->method("getTick")->willReturn(11);
		$packet->method("getItemInteractionData")->willReturn($data !== null ? new ItemInteractionData(0, [], $data) : null);
		$packet->method("getBlockActions")->willReturn($actions);
		return $packet;
	}

	public function testStandaloneBreakKeepsStartAcrossIgnoredTransactions() : void{
		$check = new NukerCheck();
		$check->beginInput(10);
		$seen = [];
		$record = static function(int $x, int $y, int $z, ?int $ticks) use (&$seen) : bool{
			$seen[] = [$x, $y, $z, $ticks];
			return true;
		};
		self::assertFalse(BlockActions::action($check, PlayerAction::START_BREAK, -3, 64, 5, 0, $record));
		self::assertFalse(BlockActions::transaction($check, $this->transaction(255), 50_000_000, $record));
		self::assertFalse(BlockActions::transaction($check, $this->transaction(type: UseItemTransactionData::ACTION_CLICK_BLOCK), 50_000_000, $record));
		self::assertTrue(BlockActions::transaction($check, $this->transaction(), 150_000_000, $record));
		self::assertSame([[-3, 64, 5, 3]], $seen);
	}

	/** @param list<array{int, int, int, ?int}> $expected */
	#[TestWith([1, [[-3, 64, 5, 1], [-2, 64, 5, 0]]])]
	#[TestWith([255, [[-2, 64, 5, null]]])]
	public function testEmbeddedTransactionPrecedesBlockActions(int $face, array $expected) : void{
		$check = new NukerCheck();
		$check->beginInput(10);
		$check->start(-3, 64, 5, 0);
		$packet = $this->input($this->transaction($face),
			new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, new BlockPosition(-2, 64, 5), 1)
		);
		$seen = [];
		self::assertFalse(BlockActions::input($check, $packet, 0, static function(int $x, int $y, int $z, ?int $ticks) use (&$seen) : bool{
			$seen[] = [$x, $y, $z, $ticks];
			return false;
		}));
		self::assertSame($expected, $seen);
	}

	#[TestWith([PlayerAction::STOP_BREAK])]
	#[TestWith([PlayerAction::ABORT_BREAK])]
	public function testCancellationDiscardsStart(int $type) : void{
		$pos = new BlockPosition(-3, 64, 5);
		$cancel = $type === PlayerAction::STOP_BREAK ? new PlayerBlockActionStopBreak() : new PlayerBlockActionWithBlockInfo($type, $pos, 1);
		foreach([true, false] as $embedded){
			$check = new NukerCheck();
			$check->beginInput(10);
			$check->start(-3, 64, 5, 0);
			$seen = [];
			$record = static function(int $x, int $y, int $z, ?int $ticks) use (&$seen) : bool{
				$seen[] = $ticks;
				return false;
			};
			if($embedded){
				self::assertFalse(BlockActions::input($check, $this->input(null, $cancel), 0, $record));
			}else{
				self::assertFalse(BlockActions::action($check, $type, -3, 64, 5, 0, $record));
			}
			self::assertFalse(BlockActions::transaction($check, $this->transaction(), 50_000_000, $record));
			self::assertSame([null], $seen);
		}
	}
}
