<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\platform\altay\AltayPlayer;
use PHPUnit\Framework\TestCase;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\Apple;
use pocketmine\item\Bow;
use pocketmine\item\DriedKelp;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\Potion;
use pocketmine\player\Player;

final class SlowingItemTest extends TestCase{
	private function slowingItem(Item $item, int $duration) : ?int{
		$inventory = $this->createStub(PlayerInventory::class);
		$inventory->method("getItemInHand")->willReturn($item);
		$player = new class($inventory, $duration) extends Player{
			public function __construct(PlayerInventory $inventory, private int $duration){
				$this->inventory = $inventory;
				$this->startAction = $duration >= 0 ? 0 : -1;
			}

			public function getItemUseDuration() : int{
				return $this->duration;
			}

			public function __destruct(){
				//NOOP
			}
		};
		return (new AltayPlayer($player))->getSlowingItemId();
	}

	public function testBowMustBeInUseAndMayStayDrawn() : void{
		$bow = new Bow(new ItemIdentifier(ItemTypeIds::BOW));
		self::assertNull($this->slowingItem($bow, -1));
		self::assertNull($this->slowingItem($bow, 0));
		self::assertSame(ItemTypeIds::BOW, $this->slowingItem($bow, 60));
	}

	public function testConsumableExpiresAtItsOwnDuration() : void{
		foreach([
			new Apple(new ItemIdentifier(ItemTypeIds::APPLE)),
			new DriedKelp(new ItemIdentifier(ItemTypeIds::DRIED_KELP)),
			new Potion(new ItemIdentifier(ItemTypeIds::POTION))
		] as $item){
			self::assertSame($item->getTypeId(), $this->slowingItem($item, $item->getMinUseDuration() - 1));
			self::assertNull($this->slowingItem($item, $item->getMinUseDuration()));
		}
	}

	public function testUnknownAndCustomItemsAreIgnored() : void{
		self::assertNull($this->slowingItem(new Item(new ItemIdentifier(ItemTypeIds::BOW)), 5));
		self::assertNull($this->slowingItem(new Apple(new ItemIdentifier(ItemTypeIds::FIRST_UNUSED_ITEM_ID)), 5));
		self::assertNull($this->slowingItem(new class(new ItemIdentifier(ItemTypeIds::APPLE)) extends Apple{}, 5));
	}
}
