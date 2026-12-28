<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\check\world\NukerCheck;
use cairn\platform\altay\PendingBreaks;
use cairn\platform\bedrock\BlockActions;
use cairn\player\SessionManager;
use cairn\player\ViolationHandler;
use cairn\state\EffectIds;
use cairn\utils\Profiler;
use pocketmine\block\BlockBreakInfo;
use pocketmine\block\BlockTypeIds;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityEffectRemoveEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerGameModeChangeEvent;
use pocketmine\event\player\PlayerItemHeldEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\item\ItemTypeIds;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\player\Player;
use WeakMap;
use function hrtime;
use function is_finite;
use function sprintf;
use function str_starts_with;

final class BlockListener implements Listener{
	/** @var WeakMap<NukerCheck, PendingBreaks> */
	private WeakMap $pending;

	public function __construct(
		private SessionManager $sessions,
		private Profiler $profiler,
		private ViolationHandler $violations
	){
		$this->pending = new WeakMap();
	}

	/**
	 * @priority MONITOR
	 */
	public function onReceive(DataPacketReceiveEvent $event) : void{
		$packet = $event->getPacket();
		if(!$packet instanceof PlayerAuthInputPacket && !$packet instanceof PlayerActionPacket &&
			!($packet instanceof InventoryTransactionPacket && $packet->trData instanceof UseItemTransactionData)){
			return;
		}
		$player = $event->getOrigin()->getPlayer();
		if($player === null || ($session = $this->sessions->get($player)) === null || ($check = $session->getNuker()) === null){
			return;
		}
		unset($this->pending[$check]);
		if($session->isLoading() || $player->isCreative() || $player->isSpectator()){
			$check->reset();
			return;
		}
		if($packet instanceof PlayerAuthInputPacket && $packet->getBlockActions() === null && $packet->getItemInteractionData() === null){
			$check->beginInput($packet->getTick());
			return;
		}

		$nowNs = hrtime(true);
		$pending = $this->pending[$check] = new PendingBreaks($event);
		$record = $pending->record(...);
		if($packet instanceof PlayerAuthInputPacket){
			BlockActions::input($check, $packet, $nowNs, $record);
		}elseif($packet instanceof PlayerActionPacket){
			$pos = $packet->blockPosition;
			BlockActions::action($check, $packet->action, $pos->getX(), $pos->getY(), $pos->getZ(), $nowNs, $record);
		}else{
			BlockActions::transaction($check, $packet->trData, $nowNs, $record);
		}
	}

	/**
	 * @priority HIGHEST
	 * @handleCancelled true
	 */
	public function onCheckBreak(BlockBreakEvent $event) : void{
		$player = $event->getPlayer();
		$session = $this->sessions->get($player);
		if($session === null || ($check = $session->getNuker()) === null || !isset($this->pending[$check])){
			return;
		}
		$block = $event->getBlock();
		$pos = $block->getPosition();
		$pending = $this->pending[$check];
		$key = "$pos->x:$pos->y:$pos->z";
		$ticks = $pending->consume($key);
		if($ticks === null || $event->isCancelled() || $event->getInstaBreak() ||
			$player->isCreative() || $player->isSpectator() || $player->getWorld() !== $pos->world){
			return;
		}

		if($ticks === true){
			$event->cancel();
			return;
		}
		$info = $block->getBreakInfo();
		if(!$info->isBreakable() || $info->breaksInstantly() || $block->getTypeId() >= BlockTypeIds::FIRST_UNUSED_BLOCK_ID ||
			!str_starts_with($block::class, "pocketmine\\block\\")){
			return;
		}
		$nowNs = hrtime(true);
		$queue = $session->getTransactions();
		$confirmed = $queue->getConfirmed();
		if($queue->hasUnsettledPlayerState() ||
			$queue->hasUnsettledBlock($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $nowNs, $session->getLatency()->getReachWindowNs($nowNs) ?? 200_000_000) ||
			$confirmed->getEffectAmplifier(EffectIds::HASTE, $nowNs) !== null ||
			$confirmed->getEffectAmplifier(EffectIds::CONDUIT_POWER, $nowNs) !== null){
			return;
		}
		$effects = $player->getEffects();
		if($effects->has(VanillaEffects::HASTE()) || $effects->has(VanillaEffects::CONDUIT_POWER())){
			return;
		}
		$item = $event->getItem();
		if($item->getTypeId() >= ItemTypeIds::FIRST_UNUSED_ITEM_ID || !str_starts_with($item::class, "pocketmine\\item\\")){
			return;
		}
		//give every tool its best speed, including enchantments, with no harvest or movement penalties
		$speed = $item->getMiningEfficiency(true);
		if(!is_finite($speed) || $speed < 1){
			return;
		}
		$minimum = $info->getHardness() * BlockBreakInfo::COMPATIBLE_TOOL_MULTIPLIER * 20 / $speed;
		if(NukerCheck::isTooFast($ticks, $minimum) && $this->violations->handle(
			$player, $session, NukerCheck::NAME, $this->sessions->getConfig()->nuker, $nowNs,
			sprintf("%s, %d ticks, minimum %.1f", $block->getName(), $ticks, $minimum)
		)){
			$pending->denyDuplicates($key);
			$event->cancel();
		}
	}

	private function reset(Player $player) : void{
		$check = $this->sessions->get($player)?->getNuker();
		if($check !== null){
			$check->reset();
			unset($this->pending[$check]);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onHeldItem(PlayerItemHeldEvent $event) : void{
		//the server also fires this for durability changes after a successful break
		$player = $event->getPlayer();
		$check = $this->sessions->get($player)?->getNuker();
		if($check !== null && (!isset($this->pending[$check]) || !$this->pending[$check]->hasSameTool($event->getItem()))){
			$this->reset($player);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onGameMode(PlayerGameModeChangeEvent $event) : void{
		$this->reset($event->getPlayer());
	}

	/**
	 * @priority MONITOR
	 */
	public function onEffectRemoved(EntityEffectRemoveEvent $event) : void{
		$player = $event->getEntity();
		if($player instanceof Player){
			$this->reset($player);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onBreak(BlockBreakEvent $event) : void{
		$nowNs = hrtime(true);
		$session = $this->sessions->get($event->getPlayer());
		$session?->recordBreak($nowNs);
		$check = $session?->getNuker();
		if($check !== null && isset($this->pending[$check])){
			$this->pending[$check]->rememberTool($event->getItem());
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("break", hrtime(true) - $nowNs);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onPlace(BlockPlaceEvent $event) : void{
		$nowNs = hrtime(true);
		$this->sessions->get($event->getPlayer())?->recordPlace($nowNs);
		if($this->profiler->isEnabled()){
			$this->profiler->record("place", hrtime(true) - $nowNs);
		}
	}
}
