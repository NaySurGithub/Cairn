<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\event\default\network\BackendPacketEvent;
use aquarelay\event\default\network\ClientPacketEvent;
use aquarelay\event\default\player\PlayerBackendDisconnectEvent;
use aquarelay\event\default\player\PlayerQuitEvent;
use aquarelay\event\default\player\PlayerTransferredEvent;
use aquarelay\event\EventHandler;
use aquarelay\event\EventPriority;
use aquarelay\event\Listener;
use aquarelay\player\Player;
use cairn\check\NukerCheck;
use cairn\core\CairnConfig;
use cairn\core\CombatProcessor;
use cairn\core\InputProcessor;
use cairn\core\network\LatencyTracker;
use cairn\core\Profiler;
use cairn\core\ViolationPolicy;
use cairn\platform\bedrock\BlockActions;
use cairn\platform\bedrock\InputPacket;
use cairn\platform\bedrock\TransactionRecorder;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\CameraAimAssistPacket;
use pocketmine\network\mcpe\protocol\CameraInstructionPacket;
use pocketmine\network\mcpe\protocol\ChangeDimensionPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\InventoryContentPacket;
use pocketmine\network\mcpe\protocol\InventorySlotPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\RespawnPacket;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\SubChunkPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties as Metadata;
use pocketmine\network\mcpe\protocol\types\entity\FloatMetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\LongMetadataProperty;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\network\mcpe\protocol\UpdateAttributesPacket;
use WeakMap;
use function abs;
use function count;
use function hrtime;
use function is_finite;
use function strlen;

final class RelayListener implements Listener{
	/** @var WeakMap<Player, RelaySession> */
	private WeakMap $sessions;
	/** @var WeakMap<Player, array<int, int>> */
	private WeakMap $retiredProbes;
	private ViolationPolicy $violations;
	private InputProcessor $inputs;
	private CombatProcessor $combat;
	private TransactionRecorder $transactions;
	private TerrainPackets $terrain;
	private bool $stagger = false;
	/** @var array<string, array{int, Vector3}> */
	private array $actorMoves = [];
	/** @var array<int, array<string, array{int, Vector3}|false>> */
	private array $decodedMoves = [];

	/** @param array<string, BlockPalette> $palettes */
	public function __construct(
		private CairnConfig $config,
		private Profiler $profiler,
		private \Logger $logger,
		private array $palettes
	){
		$this->sessions = new WeakMap();
		$this->retiredProbes = new WeakMap();
		$this->violations = new ViolationPolicy(
			fn() : CairnConfig => $this->config,
			function(string $player, string $check, int $level, string $detail) : void{
				$message = $level === 0 ? "$player preliminary $check" : "$player failed $check (VL $level)";
				if($detail !== ""){
					$message .= " " . $detail;
				}
				$this->logger->info($message);
				foreach($this->sessions as $viewer => $session){
					if($session->core->hasAlerts() && $viewer->hasPermission("cairn.command.alerts")){
						$viewer->sendMessage($message);
					}
				}
			},
			$logger->debug(...)
		);
		$this->inputs = new InputProcessor($this->violations, $profiler);
		$this->combat = new CombatProcessor($this->violations, $profiler, $logger->debug(...));
		$this->transactions = new TransactionRecorder(self::playerUniqueId(...));
		$this->terrain = new TerrainPackets();
	}

	public function reconfigure(CairnConfig $config) : void{
		$this->config = $config;
		foreach($this->sessions as $session){
			$session->core->reconfigure($config);
		}
	}

	public function getSession(Player $player) : ?RelaySession{
		return $this->sessions[$player] ?? null;
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$player = $event->getPlayer();
		unset($this->sessions[$player], $this->retiredProbes[$player]);
	}

	private function retire(Player $player, RelaySession $context, int $nowNs) : void{
		$ids = $context->core->getLatency()->detachPending() + ($this->retiredProbes[$player] ?? []);
		foreach($ids as $id => $sent){
			if($nowNs - $sent >= LatencyTracker::TIMEOUT_NS){
				unset($ids[$id]);
			}
		}
		$this->retiredProbes[$player] = array_slice($ids, 0, 160, true);
	}

	public function onBackendDisconnect(PlayerBackendDisconnectEvent $event) : void{
		$player = $event->getPlayer();
		$context = $this->sessions[$player] ?? null;
		if($context !== null && $context->backend === $event->getServer()){
			$this->retire($player, $context, hrtime(true));
			unset($this->sessions[$player]);
		}
	}

	public function onTransferred(PlayerTransferredEvent $event) : void{
		$player = $event->getPlayer();
		$context = $this->sessions[$player] ?? null;
		if($context !== null && $context->backend !== $event->getToServer()){
			$this->retire($player, $context, hrtime(true));
			unset($this->sessions[$player]);
		}
	}

	public function tick(?int $nowNs = null) : void{
		$nowNs ??= hrtime(true);
		$this->decodedMoves = [];
		$profile = $this->profiler->isEnabled();
		foreach($this->sessions as $player => $context){
			$connection = $player->getNetworkSession();
			if(!$connection->isConnected()){
				unset($this->sessions[$player]);
				continue;
			}
			if(!self::isActive($player, $context)){
				continue;
			}
			$context->ready = true;
			$core = $context->core;
			$latency = $core->getLatency();
			$start = $profile ? hrtime(true) : null;
			$id = $latency->beginProbe($nowNs, scheduled: true);
			if($id !== null){
				$connection->sendDataPacket(NetworkStackLatencyPacket::request($id));
				if(!$connection->isConnected()){
					$latency->discardProbe($id);
				}
			}
			if($start !== null){
				$this->profiler->record("transaction-send", hrtime(true) - $start);
			}
		}
	}

	private static function isActive(Player $player, RelaySession $context) : bool{
		return $player->hasJoined() && $player->getBackendServer() === $context->backend &&
			$player->getBackendRuntimeId() === $context->core->actorId && $player->getDownstream()?->isConnected() === true &&
			$player->getRewriteData()->transferCallback === null;
	}

	#[EventHandler(EventPriority::MONITOR)]
	public function onBackend(BackendPacketEvent $event) : void{
		$id = $event->getPacketId();
		if(($id === MoveActorAbsolutePacket::NETWORK_ID || $id === MovePlayerPacket::NETWORK_ID) &&
			!$event->isDecoded() && !$event->isRawBufferModified()){
			$context = $this->sessions[$event->getPlayer()] ?? null;
			if($context === null || $context->backend !== $event->getServer()){
				return;
			}
			$raw = $event->getRawBuffer();
			$move = $this->actorMoves[$raw] ?? $this->readMove($event, $id, $raw);
			if($move === false){
				return;
			}
			$core = $context->core;
			$profile = $this->profiler->isEnabled();
			if(!$profile && $move[0] !== $core->actorId){
				$core->recordActor($move[0], $move[1]);
				return;
			}
			$time = hrtime(true);
			$this->transactions->recordPosition($core, $move[0], $move[1], $time);
			if($profile){
				$this->profiler->record("transaction-collect", hrtime(true) - $time);
			}
			return;
		}
		if(!TransactionRecorder::watches($id) && $id !== SetActorLinkPacket::NETWORK_ID &&
			$id !== LevelChunkPacket::NETWORK_ID && $id !== SubChunkPacket::NETWORK_ID && $id !== MobArmorEquipmentPacket::NETWORK_ID &&
			$id !== InventoryContentPacket::NETWORK_ID && $id !== InventorySlotPacket::NETWORK_ID &&
			$id !== NetworkChunkPublisherUpdatePacket::NETWORK_ID){
			return;
		}
		$player = $event->getPlayer();
		$context = $this->sessions[$player] ?? null;
		if($id !== StartGamePacket::NETWORK_ID && ($context === null || $context->backend !== $event->getServer())){
			return;
		}
		if(($id === LevelChunkPacket::NETWORK_ID || $id === SubChunkPacket::NETWORK_ID || $id === NetworkChunkPublisherUpdatePacket::NETWORK_ID) &&
			$context->palette === null){
			return;
		}
		$packet = $event->getPacket();
		if(!$packet instanceof ClientboundPacket){
			return;
		}
		$nowNs = hrtime(true);
		if($packet instanceof StartGamePacket){
			if($context !== null){
				$this->retire($player, $context, $nowNs);
			}
			$palette = $this->palettes[$event->getServer()->getName()] ?? null;
			if($palette !== null && ($palette->protocol !== $player->getProtocol() || $palette->hashed !== $packet->blockNetworkIdsAreHashes)){
				$palette = null;
			}
			$this->stagger = !$this->stagger;
			$context = $this->sessions[$player] = new RelaySession(
				$player, $event->getServer(), $this->config, $packet->actorRuntimeId, $packet->actorUniqueId, $packet->playerPosition,
				$packet->levelSettings->spawnSettings->getDimension(), $palette, $nowNs, $this->stagger
			);
		}
		if($context === null){
			return;
		}
		$this->observe($context, $packet, $nowNs);
		if($this->profiler->isEnabled()){
			$this->profiler->record("transaction-collect", hrtime(true) - $nowNs);
		}
	}

	/** @return array{int, Vector3}|false */
	private function readMove(BackendPacketEvent $event, int $id, string $raw) : array|false{
		//the absolute move layout is the same for every protocol. broadcasts can straddle two ticks
		if($id === MoveActorAbsolutePacket::NETWORK_ID && ($move = PacketReader::actorPosition($raw)) !== null){
			if(count($this->actorMoves) >= 256){
				$this->actorMoves = [];
			}
			return $this->actorMoves[$raw] = $move;
		}
		$protocol = $event->getSession()->getProtocolId();
		if(isset($this->decodedMoves[$protocol][$raw])){
			return $this->decodedMoves[$protocol][$raw];
		}
		$packet = $event->getPacket();
		$move = false;
		if($packet instanceof MoveActorAbsolutePacket || ($packet instanceof MovePlayerPacket && $packet->mode !== MovePlayerPacket::MODE_PITCH)){
			$point = $packet->position;
			$move = [$packet->actorRuntimeId, new Vector3($point->x, $point->y, $point->z)];
		}
		if(strlen($raw) < 64 && count($this->decodedMoves[$protocol] ?? []) < 256){
			$this->decodedMoves[$protocol][$raw] = $move;
		}
		return $move;
	}

	private static function playerUniqueId(AddPlayerPacket $packet) : int{
		return $packet->abilities->getTargetActorUniqueId();
	}

	private function observe(RelaySession $context, ClientboundPacket $packet, int $nowNs) : void{
		$core = $context->core;
		$queue = $core->getTransactions();
		if($packet instanceof LevelChunkPacket || $packet instanceof SubChunkPacket){
			$this->terrain->record($queue, $packet, $context->dimension, $context->view->getPosition());
			return;
		}
		if($packet instanceof NetworkChunkPublisherUpdatePacket){
			$point = $packet->blockPosition;
			$queue->terrainChanges()->restrictChunks($point->getX() >> 4, $point->getZ() >> 4, intdiv($packet->radius + 15, 16));
			return;
		}
		if($packet instanceof ChangeDimensionPacket || ($packet instanceof RespawnPacket && $packet->respawnState === RespawnPacket::READY_TO_SPAWN)){
			$dimension = $packet instanceof ChangeDimensionPacket ? $packet->dimension : $context->dimension;
			$context->resetSpace($packet->position, $dimension, $nowNs, resetPersistentState: true);
		}

		$position = TransactionRecorder::classify($packet);
		if($position !== false){
			$this->transactions->collect($core, $packet, $position, $nowNs);
		}
		if($packet instanceof AddPlayerPacket){
			$context->addActor($packet->actorRuntimeId, self::playerUniqueId($packet), RelayPlayer::STANDING_OFFSET);
			$this->actorSize($context, $packet->actorRuntimeId, $packet->metadata);
		}elseif($packet instanceof AddActorPacket && isset(self::LIVING[$packet->type])){
			$context->addActor($packet->actorRuntimeId, $packet->actorUniqueId, 0.0);
			$this->actorSize($context, $packet->actorRuntimeId, $packet->metadata);
		}elseif($packet instanceof CameraInstructionPacket || $packet instanceof CameraAimAssistPacket){
			$core->resetCombat();
			$queue->recordPlayerState("cameraChangedNs", $nowNs);
		}elseif($packet instanceof RemoveActorPacket){
			$context->removeActor($packet->actorUniqueId);
		}elseif($packet instanceof SetActorDataPacket){
			$this->actorSize($context, $packet->actorRuntimeId, $packet->metadata);
			if($packet->actorRuntimeId === $core->actorId){
				foreach([Metadata::FLAGS => "flags", Metadata::FLAGS2 => "flags2"] as $key => $name){
					$value = $packet->metadata[$key] ?? null;
					if($value instanceof LongMetadataProperty){
						$queue->recordPlayerState($name, $value->getValue());
					}
				}
			}
		}elseif($packet instanceof MobArmorEquipmentPacket && $packet->actorRuntimeId === $core->actorId){
			$queue->recordPlayerState("emptyBoots", $packet->feet->getItemStack()->isNull());
		}elseif($packet instanceof InventoryContentPacket && $packet->windowId === ContainerIds::ARMOR){
			$queue->recordPlayerState("emptyBoots", isset($packet->items[3]) && $packet->items[3]->getItemStack()->isNull());
		}elseif($packet instanceof InventorySlotPacket && $packet->windowId === ContainerIds::ARMOR && $packet->inventorySlot === 3){
			$queue->recordPlayerState("emptyBoots", $packet->item->getItemStack()->isNull());
		}elseif($packet instanceof SetActorLinkPacket && $packet->link->toActorUniqueId === $core->getUniqueId()){
			$queue->recordPlayerState("riding", $packet->link->type !== EntityLink::TYPE_REMOVE);
			$core->resetCombat();
		}elseif($packet instanceof UpdateAttributesPacket && $packet->actorRuntimeId === $core->actorId){
			foreach($packet->entries as $entry){
				if($entry->getId() === "minecraft:health"){
					$queue->recordPlayerState("health", $entry->getCurrent());
				}
			}
		}elseif($packet instanceof UpdateAbilitiesPacket && $packet->getData()->getTargetActorUniqueId() === $core->getUniqueId()){
			$abilities = [];
			foreach($packet->getData()->getAbilityLayers() as $layer){
				$abilities = $layer->getBoolAbilities() + $abilities;
			}
			foreach([
				AbilitiesLayer::ABILITY_ALLOW_FLIGHT => "flight", AbilitiesLayer::ABILITY_FLYING => "flying",
				AbilitiesLayer::ABILITY_NO_CLIP => "noclip", AbilitiesLayer::ABILITY_INVULNERABLE => "invulnerable"
			] as $ability => $name){
				if(isset($abilities[$ability])){
					$queue->recordPlayerState($name, $abilities[$ability]);
				}
			}
		}
	}

	/** @param array<int, mixed> $metadata */
	private function actorSize(RelaySession $context, int $id, array $metadata) : void{
		$core = $context->core;
		$queue = $core->getTransactions();
		$width = $metadata[Metadata::BOUNDING_BOX_WIDTH] ?? null;
		$height = $metadata[Metadata::BOUNDING_BOX_HEIGHT] ?? null;
		$scaled = isset($metadata[Metadata::SCALE]);
		if(!$width instanceof FloatMetadataProperty && !$height instanceof FloatMetadataProperty && !$scaled){
			return;
		}
		$width = $width instanceof FloatMetadataProperty ? $width->getValue() : ($scaled ? 0.0 : null);
		$height = $height instanceof FloatMetadataProperty ? $height->getValue() : ($scaled ? 0.0 : null);
		if($id === $core->actorId){
			if($width !== null){
				$queue->recordPlayerState("width", $width);
			}
			if($height !== null){
				$queue->recordPlayerState("height", $height);
			}
		}elseif($queue->getSentActor($id) !== null){
			$changes = $queue->changes();
			$last = $changes->actorSizes[$id] ?? ["width" => null, "height" => null];
			$changes->actorSizes[$id] = ["width" => $width ?? $last["width"], "height" => $height ?? $last["height"]];
		}
	}

	#[EventHandler(EventPriority::HIGHEST)]
	public function onClient(ClientPacketEvent $event) : void{
		$id = $event->getPacketId();
		if($id !== PlayerAuthInputPacket::NETWORK_ID && $id !== InventoryTransactionPacket::NETWORK_ID &&
			$id !== NetworkStackLatencyPacket::NETWORK_ID && $id !== PlayerActionPacket::NETWORK_ID){
			return;
		}
		$player = $event->getPlayer();
		if($player === null){
			return;
		}
		$context = $this->sessions[$player] ?? null;
		$nowNs = hrtime(true);
		if($id === NetworkStackLatencyPacket::NETWORK_ID){
			$this->latencyReply($player, $context, $event, $nowNs);
			return;
		}
		if($context === null || !$context->ready || !self::isActive($player, $context)){
			return;
		}
		$core = $context->core;
		$nuker = $context->palette?->hasBreakLimits ? $core->getNuker() : null;
		if($id === PlayerActionPacket::NETWORK_ID && $nuker === null){
			return;
		}
		$latency = $core->getLatency();
		$input = $id === PlayerAuthInputPacket::NETWORK_ID && !$event->isDecoded() && !$event->isRawBufferModified() ?
			$context->readInput($event->getRawBuffer(), $player->getProtocol()) : null;
		$packet = $input === null ? $event->getPacket() : null;

		$view = $context->view;
		$queue = $core->getTransactions();
		$settled = $latency->getLastConfirmedSendNs($nowNs) !== null && !$queue->hasUnsettledPlayerState();
		if($nuker !== null){
			if(!$settled || !$view->canMeasureMining($latency, $nowNs)){
				$nuker->reset();
			}elseif($input !== null){
				$nuker->beginInput($input->tick);
			}elseif($this->checkMining($context, $nuker, $packet, $nowNs)){
				$event->setCancelled();
				return;
			}
		}
		if($packet instanceof PlayerActionPacket){
			return;
		}
		$pose = $settled && $view->hasPose();
		$combat = $pose && !$core->hasCustomCamera();
		if($packet instanceof InventoryTransactionPacket){
			$data = $packet->trData;
			if($combat && $data instanceof UseItemOnEntityTransactionData &&
				$data->getActionType() === UseItemOnEntityTransactionData::ACTION_ATTACK &&
				($target = $context->getActor($data->getActorRuntimeId())) !== null){
				$core->expectAttack($target->id, $nowNs);
				$core->getReach()?->recordAttack($target->id, $data->getPlayerPosition(), $nowNs);
				if($this->combat->attack($view, $core, $target, null, $this->config, $nowNs)){
					$event->setCancelled();
				}
			}
			return;
		}
		$normal = $usingItemKnown = true;
		if($input === null){
			if(!$packet instanceof PlayerAuthInputPacket){
				return;
			}
			$input = InputPacket::read($packet, $player->getProtocol() >= ProtocolInfo::PROTOCOL_1_21_40);
			$flags = $packet->getInputFlags();
			$normal = !$flags->get(PlayerAuthInputFlags::HANDLED_TELEPORT) && !$flags->get(PlayerAuthInputFlags::IN_CLIENT_PREDICTED_VEHICLE) &&
				!$flags->get(PlayerAuthInputFlags::START_SWIMMING) && !$flags->get(PlayerAuthInputFlags::START_GLIDING) &&
				!$flags->get(PlayerAuthInputFlags::START_FLYING) && !$flags->get(PlayerAuthInputFlags::START_CRAWLING);
			$usingItemKnown = !$flags->get(PlayerAuthInputFlags::START_USING_ITEM);
		}
		$position = $input->position;
		if(!is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z) ||
			abs($position->x) > 31_000_000 || abs($position->y) > 31_000_000 || abs($position->z) > 31_000_000){
			$core->resetCombat();
			$core->getMovementChecks()?->discardInput();
			$core->getFallObservation()?->reset();
			return;
		}
		$normal = $normal && $context->acceptsPosition($position);
		$grounded = $view->beginInput($nowNs, $pose && $normal);
		if($this->inputs->input(
			$view, $core, $input, $this->config, $nowNs, movementKnown: $grounded !== null, velocityKnown: false,
			combat: $combat && $normal, cancelMovement: false,
			usingItemKnown: $usingItemKnown, fallKnown: $grounded !== null && $context->palette !== null,
			phaseOnly: $grounded === null && $pose && $normal && $this->config->phaseEnabled && $view->allowsMovementChecks()
		)){
			$event->setCancelled();
			return;
		}
		$previous = $view->getPosition();
		$view->recordInput($input);
		$current = $view->getPosition();
		if($current !== $previous){
			$core->recordMovement($previous, $current, $nowNs, false);
		}
	}

	private function checkMining(RelaySession $context, NukerCheck $check, ?DataPacket $packet, int $nowNs) : bool{
		$onBreak = function(int $x, int $y, int $z, ?int $ticks) use ($context, $nowNs) : bool{
			$core = $context->core;
			$window = $core->getLatency()->getReachWindowNs($nowNs);
			if($ticks === null || $window === null || $core->getTransactions()->hasUnsettledBlock($x, $y, $z, $nowNs, $window)){
				return false;
			}
			//the proxy cannot infer tool speed from a block's collision shape
			$minimum = $context->view->minimumBreakTicks($x, $y, $z, $nowNs);
			if($minimum === null || !NukerCheck::isTooFast($ticks, $minimum)){
				return false;
			}
			return $this->violations->handle($context->view, $core, NukerCheck::NAME, $this->config->nuker, $nowNs,
				"$ticks ticks, minimum $minimum at $x $y $z");
		};
		if($packet instanceof PlayerAuthInputPacket){
			return BlockActions::input($check, $packet, $nowNs, $onBreak);
		}
		if($packet instanceof PlayerActionPacket){
			$pos = $packet->blockPosition;
			return BlockActions::action($check, $packet->action, $pos->getX(), $pos->getY(), $pos->getZ(), $nowNs, $onBreak);
		}
		return $packet instanceof InventoryTransactionPacket && $packet->trData instanceof UseItemTransactionData &&
			BlockActions::transaction($check, $packet->trData, $nowNs, $onBreak);
	}

	private function latencyReply(Player $player, ?RelaySession $context, ClientPacketEvent $event, int $nowNs) : void{
		$timestamp = !$event->isDecoded() && !$event->isRawBufferModified() ? PacketReader::timestamp($event->getRawBuffer()) : null;
		if($timestamp === null){
			$packet = $event->getPacket();
			if(!$packet instanceof NetworkStackLatencyPacket){
				return;
			}
			$timestamp = $packet->timestamp;
		}
		if(isset($this->retiredProbes[$player]) && ($id = LatencyTracker::probeId($timestamp)) !== null && isset($this->retiredProbes[$player][$id])){
			$ids = $this->retiredProbes[$player];
			$sent = $ids[$id];
			unset($ids[$id]);
			$this->retiredProbes[$player] = $ids;
			if($nowNs - $sent < LatencyTracker::TIMEOUT_NS){
				$event->setCancelled();
				return;
			}
		}
		if($context !== null && $context->ready && self::isActive($player, $context) &&
			$context->core->getLatency()->acknowledge($timestamp, $nowNs)){
			$event->setCancelled();
		}
	}

	/** @var array<string, true> */
	private const LIVING = [
		"minecraft:zombie" => true,
		"minecraft:husk" => true,
		"minecraft:drowned" => true,
		"minecraft:skeleton" => true,
		"minecraft:stray" => true,
		"minecraft:creeper" => true,
		"minecraft:pig" => true,
		"minecraft:cow" => true,
		"minecraft:sheep" => true,
		"minecraft:chicken" => true,
		"minecraft:spider" => true,
		"minecraft:cave_spider" => true,
		"minecraft:villager_v2" => true,
		"minecraft:iron_golem" => true
	];
}
