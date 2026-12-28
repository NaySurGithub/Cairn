<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\check\NukerCheck;
use cairn\core\CairnConfig;
use cairn\core\PlayerSession;
use cairn\core\Profiler;
use cairn\platform\altay\BlockListener;
use cairn\platform\altay\SessionManager;
use cairn\platform\altay\ViolationHandler;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\tests\fixture\SimulatedWorld;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\BlockBreakInfo;
use pocketmine\block\BlockIdentifier;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BlockTypeInfo;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\player\PlayerItemHeldEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\Pickaxe;
use pocketmine\item\ToolTier;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerBlockActionWithBlockInfo;
use function hrtime;

final class BlockListenerTest extends TestCase{
	private SimulatedPlayer $player;
	private SimulatedConnection $connection;
	private PlayerSession $session;
	private BlockListener $listener;
	private SessionManager $sessions;

	protected function setUp() : void{
		$this->player = new SimulatedPlayer("Tester", new SimulatedWorld());
		$this->connection = new SimulatedConnection($this->player);
		$this->sessions = new SessionManager(CairnConfig::fromArray(Environment::settings()));
		$this->session = $this->sessions->add($this->player);
		$this->listener = new BlockListener($this->sessions, new Profiler(false), new ViolationHandler($this->sessions, new \SimpleLogger()));
	}

	private function attempt(int $tick, bool $start = true, bool $duplicate = false) : DataPacketReceiveEvent{
		$input = new SimulatedInput($tick);
		$pos = new BlockPosition(-3, 64, 5);
		$actions = $start ? [new PlayerBlockActionWithBlockInfo(PlayerAction::START_BREAK, $pos, 1)] : [];
		$actions[] = new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, $pos, 1);
		if($duplicate){
			$actions[] = new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, $pos, 2);
		}
		$actions[] = new PlayerBlockActionWithBlockInfo(PlayerAction::PREDICT_DESTROY_BLOCK, new BlockPosition(-2, 64, 5), 1);
		(new \ReflectionProperty(PlayerAuthInputPacket::class, "blockActions"))->setValue($input, $actions);
		$event = new DataPacketReceiveEvent($this->connection, $input);
		$this->listener->onReceive($event);
		return $event;
	}

	private function check(int $x = -3, float $hardness = 1.5, ?Item $tool = null, bool $instant = false) : bool{
		$block = (new \ReflectionClass(Block::class))->newInstanceWithoutConstructor();
		$block->position($this->player->getWorld(), $x, 64, 5);
		(new \ReflectionProperty(Block::class, "idInfo"))->setValue($block, new BlockIdentifier(BlockTypeIds::STONE));
		(new \ReflectionProperty(Block::class, "typeInfo"))->setValue($block, new BlockTypeInfo(BlockBreakInfo::pickaxe($hardness)));
		(new \ReflectionProperty(Block::class, "fallbackName"))->setValue($block, "Stone");
		$event = new BlockBreakEvent($this->player, $block, $tool ?? new Item(new ItemIdentifier(123)), $instant);
		$this->listener->onCheckBreak($event);
		if(!$event->isCancelled()){
			$this->listener->onBreak($event);
		}
		return $event->isCancelled();
	}

	public function testFirstImpossibleBreakAndFurtherTargetsAreCancelledIndividually() : void{
		$packet = $this->attempt(1);
		self::assertFalse($this->check(0));
		self::assertTrue($this->check());
		self::assertTrue($this->check(-2));
		self::assertFalse($this->check());
		self::assertFalse($packet->isCancelled());
		self::assertSame([NukerCheck::NAME => 2], $this->session->getLevels(hrtime(true)));
	}

	public function testDuplicateOfDeniedPredictionStaysDeniedWithoutAnotherViolation() : void{
		$packet = $this->attempt(1, duplicate: true);
		self::assertTrue($this->check());
		self::assertTrue($this->check());
		self::assertFalse($this->check());
		self::assertSame([NukerCheck::NAME => 1], $this->session->getLevels(hrtime(true)));
	}

	public function testNoStartNoEvidenceForFirstAndNoLeakedPluginBreak() : void{
		$packet = $this->attempt(1, false);
		self::assertFalse($this->check());
		self::assertTrue($this->check(-2));
		unset($packet);
		$this->attempt(2);
		self::assertFalse($this->check());
	}

	public function testExemptions() : void{
		$packet = $this->attempt(1);
		self::assertFalse($this->check(instant: true));
		self::assertFalse($this->check(-2, 0));
		$tool = new Pickaxe(new ItemIdentifier(124), "Pickaxe", ToolTier::DIAMOND);
		$packet = $this->attempt(2);
		self::assertFalse($this->check(hardness: 0.2, tool: $tool));
		$tool->addEnchantment(new EnchantmentInstance(VanillaEnchantments::EFFICIENCY(), 5));
		self::assertFalse($this->check(-2, tool: $tool));
		$this->player->creative = true;
		$packet = $this->attempt(3);
		self::assertFalse($this->check());
		$this->player->creative = false;
		$this->player->getEffects()->add(new EffectInstance(VanillaEffects::HASTE(), 100, 4));
		$packet = $this->attempt(4);
		self::assertFalse($this->check());
		self::assertSame([], $this->session->getLevels(hrtime(true)));
	}

	public function testStandaloneBreakAndUseInAir() : void{
		$this->listener->onReceive(new DataPacketReceiveEvent($this->connection, new SimulatedInput(1)));
		$pos = new BlockPosition(-3, 64, 5);
		$start = PlayerActionPacket::create(1, PlayerAction::START_BREAK, $pos, $pos, 1);
		$this->listener->onReceive(new DataPacketReceiveEvent($this->connection, $start));
		$data = new class($pos) extends UseItemTransactionData{
			public int $testFace = 255;
			public function __construct(private BlockPosition $pos){}
			public function getActionType() : int{ return self::ACTION_BREAK_BLOCK; }
			public function getFace() : int{ return $this->testFace; }
			public function getBlockPosition() : BlockPosition{ return $this->pos; }
		};
		$packet = new DataPacketReceiveEvent($this->connection, InventoryTransactionPacket::create(0, [], $data));
		$this->listener->onReceive($packet);
		self::assertFalse($this->check());
		$data->testFace = 1;
		$this->listener->onReceive($packet);
		self::assertTrue($this->check());
	}

	public function testDurabilityUpdatesKeepOtherTargetsButToolSwitchesDiscardThem() : void{
		$tool = new Pickaxe(new ItemIdentifier(124), "Pickaxe", ToolTier::DIAMOND);
		$packet = $this->attempt(1, false);
		self::assertFalse($this->check(tool: $tool));
		$tool->setDamage(1);
		$this->listener->onHeldItem(new PlayerItemHeldEvent($this->player, $tool, 0));
		self::assertTrue($this->check(-2, tool: $tool));
		$packet = $this->attempt(2);
		self::assertFalse($this->check(tool: $tool, instant: true));
		$this->listener->onHeldItem(new PlayerItemHeldEvent($this->player, new Item(new ItemIdentifier(125)), 1));
		self::assertFalse($this->check(-2));
	}

	public function testChangingBlockAndPlayerStateSuppressEnforcement() : void{
		$packet = $this->attempt(1);
		$this->session->getTransactions()->terrainChanges()->setBlock(-3, 64, 5, 0, 123);
		self::assertFalse($this->check());
		$this->session->getTransactions()->changes()->gameMode = 1;
		self::assertFalse($this->check(-2));
		self::assertSame([], $this->session->getLevels(hrtime(true)));
	}

	public function testUpgradeAndObservationMode() : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$settings = $checks["nuker-a"];
		unset($checks["nuker-a"]);
		$data["checks"] = $checks;
		self::assertEquals($this->sessions->getConfig(), CairnConfig::fromArray($data));
		$settings["cancel"] = 0;
		$checks["nuker-a"] = $settings;
		$data["checks"] = $checks;
		$this->sessions->reconfigure(CairnConfig::fromArray($data));
		$packet = $this->attempt(1);
		self::assertFalse($this->check());
		self::assertSame([NukerCheck::NAME => 1], $this->session->getLevels(hrtime(true)));
		$checks["nuker-a"]["enabled"] = false;
		$data["checks"] = $checks;
		$this->sessions->reconfigure(CairnConfig::fromArray($data));
		self::assertNull($this->session->getNuker());
		self::assertFalse($this->check(-2));
	}
}
