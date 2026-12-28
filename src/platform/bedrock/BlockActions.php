<?php

declare(strict_types=1);

namespace cairn\platform\bedrock;

use cairn\check\world\NukerCheck;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use function count;
use function method_exists;

final class BlockActions{
	/** @param \Closure(int, int, int, ?int) : bool $onBreak */
	public static function input(NukerCheck $check, PlayerAuthInputPacket $packet, int $nowNs, \Closure $onBreak) : bool{
		$check->beginInput($packet->getTick());
		$actions = $packet->getBlockActions() ?? [];
		if(count($actions) > 100){
			$check->reset();
			return false;
		}
		$data = $packet->getItemInteractionData()?->getTransactionData();
		if($data !== null && self::transaction($check, $data, $nowNs, $onBreak)){
			return true;
		}
		foreach($actions as $action){
			$type = PacketValues::number($action->getActionType());
			if($type === PlayerAction::STOP_BREAK || $type === PlayerAction::ABORT_BREAK){
				$check->abort();
			}elseif($type !== null && method_exists($action, "getBlockPosition")){
				/** @var BlockPosition $pos */
				$pos = $action->getBlockPosition();
				if(self::action($check, $type, $pos->getX(), $pos->getY(), $pos->getZ(), $nowNs, $onBreak)){
					return true;
				}
			}
		}
		return false;
	}

	/** @param \Closure(int, int, int, ?int) : bool $onBreak */
	public static function transaction(NukerCheck $check, UseItemTransactionData $data, int $nowNs, \Closure $onBreak) : bool{
		if(PacketValues::number($data->getActionType()) !== UseItemTransactionData::ACTION_BREAK_BLOCK || $data->getFace() === 255){
			return false;
		}
		$pos = $data->getBlockPosition();
		return self::action($check, PlayerAction::PREDICT_DESTROY_BLOCK, $pos->getX(), $pos->getY(), $pos->getZ(), $nowNs, $onBreak);
	}

	/** @param \Closure(int, int, int, ?int) : bool $onBreak */
	public static function action(NukerCheck $check, int $action, int $x, int $y, int $z, int $nowNs, \Closure $onBreak) : bool{
		switch($action){
			case PlayerAction::START_BREAK:
				$check->start($x, $y, $z, $nowNs);
				break;
			case PlayerAction::ABORT_BREAK:
			case PlayerAction::STOP_BREAK:
				$check->abort();
				break;
			case PlayerAction::PREDICT_DESTROY_BLOCK:
				return $onBreak($x, $y, $z, $check->predict($x, $y, $z, $nowNs));
			//continue may also be sent immediately before the final prediction
		}
		return false;
	}

	public static function hasDistinctPredictions(PlayerAuthInputPacket $packet) : bool{
		$first = null;
		foreach($packet->getBlockActions() ?? [] as $action){
			if(PacketValues::number($action->getActionType()) === PlayerAction::PREDICT_DESTROY_BLOCK && method_exists($action, "getBlockPosition")){
				/** @var BlockPosition $pos */
				$pos = $action->getBlockPosition();
				if($first !== null && !$first->equals($pos)){
					return true;
				}
				$first = $pos;
			}
		}
		return false;
	}
}
