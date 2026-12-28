<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use WeakReference;

final class PendingBreaks{
	/** @var WeakReference<DataPacketReceiveEvent> */
	private WeakReference $packet;
	/** @var array<string, array{ticks: ?int, remaining: int, denied: bool}> */
	private array $targets = [];
	private ?Item $tool = null;

	public function __construct(DataPacketReceiveEvent $event){
		//the receive event lives until the packet handler returns. ignore later plugin breaks
		$this->packet = WeakReference::create($event);
	}

	public function rememberTool(Item $tool) : void{
		$this->tool = $tool;
	}

	public function hasSameTool(Item $item) : bool{
		return $this->tool !== null && $this->packet->get() !== null && $this->tool->getTypeId() === $item->getTypeId() &&
			$this->tool->getEnchantmentLevel(VanillaEnchantments::EFFICIENCY()) === $item->getEnchantmentLevel(VanillaEnchantments::EFFICIENCY());
	}

	public function record(int $x, int $y, int $z, ?int $ticks) : bool{
		$key = "$x:$y:$z";
		$this->targets[$key] ??= ["ticks" => $ticks, "remaining" => 0, "denied" => false];
		++$this->targets[$key]["remaining"];
		return false;
	}

	/** Returns true for a duplicate of an already denied prediction in this packet. */
	public function consume(string $key) : int|true|null{
		if(!isset($this->targets[$key]) || $this->packet->get()?->isCancelled() !== false){
			return null;
		}
		$target = &$this->targets[$key];
		$result = $target["denied"] ? true : $target["ticks"];
		$target["ticks"] = null;
		if(--$target["remaining"] === 0){
			unset($this->targets[$key]);
		}
		return $result;
	}

	public function denyDuplicates(string $key) : void{
		if(isset($this->targets[$key])){
			$this->targets[$key]["denied"] = true;
		}
	}
}
