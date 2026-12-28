<?php

declare(strict_types=1);

use aquarelay\command\SimpleCommandMap;
use aquarelay\event\default\network\BackendPacketEvent;
use aquarelay\event\default\network\ClientPacketEvent;
use aquarelay\event\default\player\PlayerQuitEvent;
use aquarelay\event\default\player\PlayerTransferredEvent;
use aquarelay\event\HandlerList;
use aquarelay\event\Listener;
use aquarelay\network\BackendClient;
use aquarelay\network\NetworkSession;
use aquarelay\network\PacketRelay;
use aquarelay\network\protocol\RewriteData;
use aquarelay\player\Player;
use aquarelay\plugin\loader\PharPluginLoader;
use aquarelay\plugin\PluginLoader;
use aquarelay\plugin\PluginManager;
use aquarelay\ProxyServer;
use aquarelay\server\BackendServer;
use aquarelay\task\TaskScheduler;
use aquarelay\utils\MainLogger;
use cairn\core\state\EffectIds;
use cairn\platform\aquarelay\PacketReader;
use cairn\platform\aquarelay\RelayListener;
use cairn\platform\bedrock\InputPacket;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEffectPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\ChunkPosition;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags as Flags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties as Metadata;
use pocketmine\network\mcpe\protocol\types\entity\FloatMetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\LongMetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\network\mcpe\protocol\types\entity\UpdateAttribute;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\LevelSettings;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayerBlockAction;
use pocketmine\network\mcpe\protocol\types\PlayerPermissions;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use pocketmine\network\mcpe\protocol\types\SpawnSettings;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\network\mcpe\protocol\UpdateAttributesPacket;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;

$vendor = $argv[1] ?? throw new InvalidArgumentException("Pass the path to the AquaRelay vendor/autoload.php");
require $vendor;

// The fixture runs the host's dispatcher and plugin loader without starting its logger thread.
if(!class_exists(\pmmp\thread\ThreadSafe::class)){
	class_alias(stdClass::class, \pmmp\thread\ThreadSafe::class);
}

final class FixtureLogger extends MainLogger{
	public function __construct(){}

	public function debug($message) : void{}

	public function info($message) : void{}

	public function error($message) : void{
		fwrite(STDERR, (string) $message . PHP_EOL);
	}

	public function logException(Throwable $e, $trace = null) : void{
		throw $e;
	}
}

final class FixtureSession extends NetworkSession{
	public ?Player $client = null;
	public ?int $probeId = null;

	public function __construct(){}

	public function getPlayer() : ?Player{
		return $this->client;
	}

	public function sendDataPacket(ClientboundPacket $packet, bool $immediate = true) : void{
		if($packet instanceof NetworkStackLatencyPacket){
			$this->probeId = $packet->timestamp;
		}
	}
}

final class FixturePlayer extends Player{
	public FixtureSession $connection;
	public RewriteData $ids;
	private BackendClient $active;
	public int $runtimeId;
	public BackendServer $backend;

	public function __construct(public string $name, BackendServer $backend, int $runtimeId){
		$this->connection = new FixtureSession();
		$this->connection->client = $this;
		$this->ids = new RewriteData();
		$this->switchBackend($backend, $runtimeId);
		$this->markJoined();
	}

	public function switchBackend(BackendServer $backend, int $runtimeId) : void{
		$this->backend = $backend;
		$this->runtimeId = $runtimeId;
		$this->active = new class($backend) implements BackendClient{
			public function __construct(private BackendServer $server){}
			public function getServer() : BackendServer{ return $this->server; }
			public function connect() : void{}
			public function isConnected() : bool{ return true; }
			public function sendGamePacket(DataPacket $packet) : void{}
			public function close() : void{}
		};
	}

	public function getName() : string{ return $this->name; }
	public function getProtocol() : int{ return $this->connection->getProtocolId(); }
	public function getNetworkSession() : NetworkSession{ return $this->connection; }
	public function getRewriteData() : RewriteData{ return $this->ids; }
	public function getBackendRuntimeId() : ?int{ return $this->runtimeId; }
	public function getBackendServer() : ?BackendServer{ return $this->backend; }
	public function getDownstream() : ?BackendClient{ return $this->active; }
	public function disconnect(?string $reason = null, ?string $logReason = null) : void{ throw new RuntimeException($reason ?? "Unexpected kick"); }
}

function ensure(bool $condition, string $message) : void{
	if(!$condition){
		throw new RuntimeException($message);
	}
}

function start(FixturePlayer $player, ?BackendServer $backend = null) : void{
	$packet = new StartGamePacket();
	$packet->actorRuntimeId = $player->runtimeId;
	$packet->actorUniqueId = -$player->runtimeId;
	$packet->playerGamemode = GameMode::SURVIVAL;
	$packet->playerPosition = new Vector3(3.5, 65.62, 3.5);
	$packet->levelSettings = new LevelSettings();
	$packet->levelSettings->spawnSettings = new SpawnSettings(0, "", 0);
	$event = new BackendPacketEvent($player, $backend ?? $player->backend, $packet::NETWORK_ID, "", $player->getProtocol());
	$event->setPacket($packet);
	$event->call();
}

function upstream(FixturePlayer $player, DataPacket $packet) : bool{
	$bytes = PacketRelay::encode($packet, $player->getProtocol());
	$event = new ClientPacketEvent($player->connection, $packet::NETWORK_ID, $bytes, $player->getProtocol());
	$event->call();
	return $event->isCancelled();
}

function downstream(FixturePlayer $player, DataPacket $packet, ?BackendServer $backend = null) : void{
	$event = new BackendPacketEvent($player, $backend ?? $player->backend, $packet::NETWORK_ID, PacketRelay::encode($packet, $player->getProtocol()), $player->getProtocol());
	$event->call();
}

/** @param list<PlayerBlockAction>|null $actions */
function input(int $tick, float $y, bool $collision = false, float $x = 3.5, ?array $actions = null) : PlayerAuthInputPacket{
	$flags = new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS);
	$flags->set(PlayerAuthInputFlags::VERTICAL_COLLISION, $collision);
	return PlayerAuthInputPacket::create(
		new Vector3($x, $y + 1.62, 3.5), 0.0, $tick * 0.1, 0.0, 0.0, 0.0,
		$flags, InputMode::MOUSE_KEYBOARD, PlayMode::NORMAL, InteractionMode::CROSSHAIR, null,
		new Vector2(0, 0), $tick, new Vector3(0, 0, 0), null, null, $actions, null, 0.0, 0.0,
		new Vector3(0, 0, 1), new Vector2(0, 0)
	);
}

function terrain(FixturePlayer $player, bool $cache = false, int $floor = 1) : void{
	$sections = "";
	for($y = -4; $y <= 5; ++$y){
		// one packed runtime ID in each version 9 section, floor through block Y 63
		$sections .= pack("CCCC", 9, 1, $y & 255, 1) . chr($y < 4 ? $floor * 2 : 0);
	}
	downstream($player, LevelChunkPacket::create(new ChunkPosition(0, 0), 0, 10, null, $cache, $cache ? [45] : [], $sections, false));
}

function metadata(FixturePlayer $player) : void{
	$actor = $player->runtimeId;
	downstream($player, SetActorDataPacket::create($actor, [
		Metadata::FLAGS => new LongMetadataProperty((1 << Flags::HAS_COLLISION) | (1 << Flags::AFFECTED_BY_GRAVITY)),
		Metadata::FLAGS2 => new LongMetadataProperty(0),
		Metadata::BOUNDING_BOX_HEIGHT => new FloatMetadataProperty(1.8),
		Metadata::BOUNDING_BOX_WIDTH => new FloatMetadataProperty(0.6)
	], new PropertySyncData([], []), 0));
	downstream($player, UpdateAbilitiesPacket::create(new AbilitiesData(CommandPermissions::NORMAL, PlayerPermissions::MEMBER, -$actor, [
		new AbilitiesLayer(AbilitiesLayer::LAYER_BASE, [
			AbilitiesLayer::ABILITY_ALLOW_FLIGHT => false, AbilitiesLayer::ABILITY_FLYING => false,
			AbilitiesLayer::ABILITY_NO_CLIP => false, AbilitiesLayer::ABILITY_INVULNERABLE => false
		], null, null, null)
	])));
	downstream($player, UpdateAttributesPacket::create($actor, [
		new UpdateAttribute("minecraft:health", 0.0, 20.0, 20.0, 0.0, 20.0, 20.0, []),
		new UpdateAttribute("minecraft:movement", 0.0, 1.0, 0.1, 0.0, 1.0, 0.1, [])
	], 0));
	$empty = ItemStackWrapper::legacy(ItemStack::null());
	downstream($player, MobArmorEquipmentPacket::create($actor, $empty, $empty, $empty, $empty, $empty));
}

function integration(RelayListener $listener, BackendServer $backend) : void{
	$player = new FixturePlayer("integration", $backend, 41);
	start($player);
	terrain($player);
	metadata($player);
	$core = $listener->getSession($player)?->core ?? throw new RuntimeException("No session");
	$listener->tick(hrtime(true) - 2_250_000_000);
	$id = $player->connection->probeId ?? throw new RuntimeException("No probe sent");
	ensure($core->getTransactions()->getConfirmed()->getGameMode() === null, "State committed before ACK");
	ensure(upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Own ACK forwarded");
	ensure(!upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Duplicate ACK consumed");
	ensure($core->getTransactions()->getConfirmed()->getGameMode() === 0, "Survival enum did not normalize");
	ensure($core->getTransactions()->getConfirmed()->getSection("0:4:0") !== null, "Column failed to decode");
	ensure(!upstream($player, input(1, 70.0)), "First input blocked");
	ensure($core->getLastInputTick() === 1, "Real auth input not dispatched");

	usleep(210_000);
	foreach([69.7, 69.25, 68.7, 68.0, 67.2, 66.3, 65.3, 64.2, 64.0, 64.0, 64.0] as $i => $y){
		ensure(!upstream($player, input($i + 2, $y, true)), "NoFall confirmation blocked valid movement");
	}
	ensure(($core->getLevels(hrtime(true))["no-fall-a"] ?? 0) === 1, "NoFall A did not report from confirmed proxy terrain");

	$tick = 13;
	$steps = [0.0, 0.0784, 0.1552, 0.2305, 0.3043, 0.3766, 0.4475, 0.5169, 0.5850, 0.6517, 0.7171,
		0.0, 0.0784, 0.1552, 0.2305, 0.3043];
	$height = 64.81 + array_sum($steps);
	foreach([64.0, 67.0, $height] as $y){
		upstream($player, input($tick++, $y));
	}
	foreach($steps as $drop){
		upstream($player, input($tick++, $height -= $drop));
	}
	foreach([64.11, 64.0, 64.0, 64.0] as $y){
		upstream($player, input($tick++, $y));
	}
	ensure(($core->getLevels(hrtime(true))["no-fall-b"] ?? 0) === 1, "NoFall B did not report from confirmed proxy terrain");

	$view = $listener->getSession($player)->view;
	downstream($player, SetActorDataPacket::create($player->runtimeId, [
		Metadata::FLAGS => new LongMetadataProperty((1 << Flags::RIDING) | (1 << Flags::ACTION)),
		Metadata::BOUNDING_BOX_HEIGHT => new FloatMetadataProperty(1.5)
	], new PropertySyncData([], []), 0));
	ensure(!$view->isRiding() && !$view->isUsingItem() && $view->getSize()->getHeight() > 1.7, "Pose changed before ACK");
	downstream($player, AddActorPacket::create(900, 91, "minecraft:zombie", new Vector3(3.5, 64.0, 5.0), null, 0, 0, 0, 0, [], [
		Metadata::BOUNDING_BOX_HEIGHT => new FloatMetadataProperty(1.95),
		Metadata::BOUNDING_BOX_WIDTH => new FloatMetadataProperty(0.6)
	], new PropertySyncData([], []), [], null));
	$listener->tick(hrtime(true) - 2_000_000_000);
	$actorProbe = $player->connection->probeId ?? throw new RuntimeException("No actor probe");
	ensure(upstream($player, NetworkStackLatencyPacket::response($actorProbe * 1000)), "Actor ACK forwarded");
	ensure($view->isRiding() && $view->isUsingItem() && !$view->hasPose() && $view->getSize()->getHeight() === 1.5, "Pose stale after ACK");
	ensure($listener->getSession($player)?->getActor(91)?->id === 91, "Acknowledged actor shape missing");
	downstream($player, RemoveActorPacket::create(900));
	ensure($core->getTransactions()->getSentActor(91) === null, "Unique ID failed to remove runtime position");
	ensure($listener->getSession($player)?->getActor(91) === null, "Unique ID failed to remove target");
	downstream($player, NetworkChunkPublisherUpdatePacket::create(new BlockPosition(500, 70, 0), 16, []));
	ensure($core->getTransactions()->hasUnsettledSection("0:4:0", hrtime(true)), "Publisher unload retained trusted terrain");
	terrain($player, true);
	$listener->tick(hrtime(true) - 1_500_000_000);
	$retired = $player->connection->probeId ?? throw new RuntimeException("No retired probe");
	ensure($core->getTransactions()->hasUnsettledSection("0:4:0", hrtime(true)), "Cache-backed replacement retained trusted terrain");

	$second = BackendServer::create("second", "127.0.0.1", 19134, 0);
	$player->switchBackend($second, 52);
	start($player);
	(new PlayerTransferredEvent($player, $backend, $second))->call();
	$current = $listener->getSession($player)?->core ?? throw new RuntimeException("Backend transfer lost the new session");
	ensure($current !== $core && $current->getTransactions()->getConfirmed()->getSection("0:4:0") === null, "Backend transfer carried old terrain");
	downstream($player, MoveActorAbsolutePacket::create(91, new Vector3(3.5, 64.0, 4.5), 0, 0, 0, 0), $backend);
	ensure($current->getTransactions()->getSentActor(91) === null, "Old backend rewrote active state");
	$listener->tick(hrtime(true) - 2_000_000_000);
	ensure(upstream($player, NetworkStackLatencyPacket::response($retired * 1000)), "Old backend ACK forwarded");
	ensure($current->getTransactions()->getConfirmed()->getGameMode() === null, "Old backend ACK committed new state");
	(new PlayerQuitEvent($player))->call();
	ensure($listener->getSession($player) === null, "Quit retained session");
	echo "AquaRelay load, wire dispatch, 2 s acknowledgements, NoFall A/B, actor identity and transfer isolation passed.\n";
}

function verifyPacketReader() : void{
	foreach([ProtocolInfo::PROTOCOL_1_26_50, ProtocolInfo::PROTOCOL_1_26_60, ProtocolInfo::PROTOCOL_1_26_70] as $protocol){
		foreach([1, 150, 10000000000] as $actorId){
			$move = MoveActorAbsolutePacket::create($actorId, new Vector3(-3.52, 65.62, 1.27), 10.0, 4.0, 3.0, 1);
			$raw = PacketRelay::encode($move, $protocol);
			$expected = PacketRelay::decode($raw, $protocol);
			ensure(PacketReader::actorPosition($raw) == [$expected->actorRuntimeId, $expected->position], "Actor position differs from BedrockProtocol");
			$move->senderSubId = 1;
			ensure(PacketReader::actorPosition(PacketRelay::encode($move, $protocol)) === null, "Subclient move needs full decoding");
		}
		foreach([123456789, 123456789000, 123456789000000] as $timestamp){
			$reply = NetworkStackLatencyPacket::response($timestamp);
			ensure(PacketReader::timestamp(PacketRelay::encode($reply, $protocol)) === $timestamp, "Incorrect latency timestamp");
			$reply->senderSubId = 1;
			ensure(PacketReader::timestamp(PacketRelay::encode($reply, $protocol)) === null, "Subclient ACK needs full decoding");
		}
		foreach(InputMode::cases() as $mode){
			foreach(InteractionMode::cases() as $interaction){
				$flags = new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS);
				$flags->set(PlayerAuthInputFlags::START_JUMPING, true);
				$flags->set(PlayerAuthInputFlags::VERTICAL_COLLISION, true);
				$packet = PlayerAuthInputPacket::create(
					new Vector3(-123.3, 98.42, 4.7), 12.5, 147.1, 150.0, -0.5, 0.2,
					$flags, $mode, PlayMode::NORMAL, $interaction, null,
					new Vector2(32.4, -12.1), 1234567, new Vector3(0, -0.1, 0.2), null, null, null, null, 0.1, 0.2,
					new Vector3(0, 0, 1), new Vector2(0, 0)
				);
				$raw = PacketRelay::encode($packet, $protocol);
				$expected = InputPacket::read(PacketRelay::decode($raw, $protocol));
				ensure(PacketReader::movement($raw, $protocol) == $expected, "Movement reader differs from BedrockProtocol");
			}
		}
		foreach([PlayerAuthInputFlags::HANDLED_TELEPORT, PlayerAuthInputFlags::IN_CLIENT_PREDICTED_VEHICLE,
			PlayerAuthInputFlags::START_SWIMMING, PlayerAuthInputFlags::START_GLIDING, PlayerAuthInputFlags::START_FLYING,
			PlayerAuthInputFlags::START_CRAWLING, PlayerAuthInputFlags::START_USING_ITEM, 64, 65] as $flag){
			$packet = input(1, 64.0);
			$packet->getInputFlags()->set($flag, true);
			ensure(PacketReader::movement(PacketRelay::encode($packet, $protocol), $protocol) === null, "Expected full decoding for flag $flag");
		}
		$raw = PacketRelay::encode(input(3, 64.0), $protocol);
		$first = PacketReader::movement($raw, $protocol) ?? throw new RuntimeException("First input failed");
		$next = PacketReader::movement(PacketRelay::encode(input(4, 64.0), $protocol), $protocol, $first->position);
		ensure($next?->position === $first->position && $next->tick === 4 && $next->yaw !== $first->yaw, "Stationary input lost rotation or tick");
		$moved = PacketReader::movement(PacketRelay::encode(input(5, 64.5), $protocol), $protocol, $first->position);
		ensure($moved !== null && $moved->position->y > $first->position->y, "Movement reused the previous position");
		ensure(PacketReader::movement(substr($raw, 0, -1), $protocol) === null, "Incomplete movement accepted");
		ensure(PacketReader::movement($raw, ProtocolInfo::PROTOCOL_1_26_45) === null, "Older layout accepted");
	}
	echo "Packet reader agrees with BedrockProtocol for 26.50, 26.60 and 26.70.\n";
}

function verifyMoveBroadcast(RelayListener $listener, BackendServer $backend) : void{
	$actor = new FixturePlayer("actor", $backend, 73);
	$viewer = new FixturePlayer("viewer", $backend, 74);
	start($actor);
	start($viewer);
	$self = $listener->getSession($actor) ?? throw new RuntimeException("Missing actor");
	$other = $listener->getSession($viewer) ?? throw new RuntimeException("Missing viewer");
	$move = MoveActorAbsolutePacket::create(73, new Vector3(7.5, 65.5, 3.5), 0, 0, 0, 0);
	downstream($viewer, $move);
	$listener->tick(hrtime(true) - 2_500_000_000);
	$profiler = (new ReflectionProperty($listener, "profiler"))->getValue($listener);
	$profiler->reset();
	$profiler->setEnabled(true);
	downstream($actor, $move);
	downstream($viewer, $move);
	ensure(str_starts_with($profiler->getReport()["transaction-collect"] ?? "", "2 calls,"), "Profiling missed cached moves");
	$profiler->setEnabled(false);
	ensure($other->core->getTransactions()->getSentActor(73) == $move->position, "Observer lost a broadcast");
	ensure($self->core->getTransactions()->getSentActor(73) === null, "Own correction tracked as another actor");
	ensure($self->core->getTransactions()->getConfirmed()->getCorrection() === null, "Correction applied before ACK");
	$listener->tick(hrtime(true) - 2_000_000_000);
	$id = $actor->connection->probeId ?? throw new RuntimeException("No correction probe");
	ensure(upstream($actor, NetworkStackLatencyPacket::response($id * 1000)), "Correction ACK forwarded");
	ensure(!$self->acceptsPosition(new Vector3(3.5, 65.5, 3.5)), "Cached correction ignored");
	ensure($self->acceptsPosition($move->position), "Corrected position rejected");

	$protocol = $viewer->getProtocol();
	$event = new BackendPacketEvent($viewer, $backend, $move::NETWORK_ID, PacketRelay::encode($move, $protocol), $protocol);
	$replacement = clone $move;
	$replacement->position = new Vector3(5.5, 65.5, 3.5);
	$event->setPacket($replacement);
	$event->call();
	ensure($other->core->getTransactions()->getSentActor(73) == $replacement->position, "Cached move overrode a modified packet");
	(new PlayerQuitEvent($actor))->call();
	(new PlayerQuitEvent($viewer))->call();
}

function verifyMining(RelayListener $listener, BackendServer $backend) : void{
	$player = new FixturePlayer("mining", $backend, 81);
	start($player);
	terrain($player, floor: 3);
	metadata($player);
	downstream($player, MobEffectPacket::add(81, false, EffectIds::SPEED, 0, true, 600, 0, false));
	$listener->tick(hrtime(true) - 2_000_000_000);
	$id = $player->connection->probeId ?? throw new RuntimeException("Missing mining probe");
	$session = $listener->getSession($player) ?? throw new RuntimeException("No mining session");
	$pos = new BlockPosition(3, 63, 3);
	$start = new PlayerBlockAction(PlayerAction::START_BREAK, $pos, 1);
	$finish = new PlayerBlockAction(PlayerAction::PREDICT_DESTROY_BLOCK, $pos, 1);
	$next = new PlayerBlockAction(PlayerAction::PREDICT_DESTROY_BLOCK, new BlockPosition(4, 63, 3), 1);
	ensure(!upstream($player, input(1, 64, actions: [$start, $finish])), "Unconfirmed terrain counted");
	ensure(upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Mining ACK forwarded");
	usleep(210_000);
	ensure(upstream($player, input(2, 64, actions: [$start, $finish])), "Immediate hard block prediction forwarded");
	ensure(!upstream($player, input(3, 64, actions: [$start])), "Mining start blocked");
	for($tick = 4; $tick <= 13; ++$tick){
		ensure(!upstream($player, input($tick, 64)), "Normal input blocked during mining");
	}
	ensure(!upstream($player, input(14, 64, actions: [$finish])), "Batched legal mining blocked");
	ensure(upstream($player, input(15, 64, actions: [$finish, $next])), "Impossible multi-block input forwarded");
	ensure(!upstream($player, PlayerActionPacket::create(81, PlayerAction::START_BREAK, $pos, $pos, 1)), "Standalone start blocked");
	ensure(upstream($player, PlayerActionPacket::create(81, PlayerAction::PREDICT_DESTROY_BLOCK, $pos, $pos, 1)), "Standalone hard block prediction forwarded");
	terrain($player);
	ensure(!upstream($player, input(16, 64, actions: [$start, $finish])), "Changing terrain counted");
	$listener->tick();
	$id = $player->connection->probeId ?? throw new RuntimeException("Missing replacement terrain probe");
	ensure(upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Replacement terrain ACK forwarded");
	usleep(210_000);
	ensure(!upstream($player, input(17, 64, actions: [$start, $finish])), "Unconfigured solid block counted");
	terrain($player, floor: 3);
	downstream($player, MobEffectPacket::add(81, false, EffectIds::HASTE, 2, true, 600, 0, false));
	$listener->tick();
	$id = $player->connection->probeId ?? throw new RuntimeException("Missing haste probe");
	ensure(upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Haste ACK forwarded");
	usleep(210_000);
	ensure(!upstream($player, input(18, 64, actions: [$start, $finish])), "Haste counted");
	ensure(($session->core->getLevels(hrtime(true))["nuker-a"] ?? 0) === 3, "Wrong Nuker count");
	(new PlayerQuitEvent($player))->call();
	echo "Nuker A on confirmed terrain with batched inputs passed.\n";
}

function verifyWall(RelayListener $listener, BackendServer $backend) : void{
	$player = new FixturePlayer("phase", $backend, 89);
	start($player);
	terrain($player);
	metadata($player);
	foreach([64, 65] as $y){
		downstream($player, UpdateBlockPacket::create(new BlockPosition(5, $y, 3), 1, 0, 0));
	}
	$core = $listener->getSession($player)?->core ?? throw new RuntimeException("No wall session");
	$now = hrtime(true);
	$listener->tick($now - 3_500_000_000);
	$id = $player->connection->probeId ?? throw new RuntimeException("Missing wall probe");
	ensure($core->getLatency()->acknowledge($id * 1000, $now - 1_500_000_000), "Missing initial terrain ACK");
	$listener->tick();
	$id = $player->connection->probeId ?? throw new RuntimeException("Missing follow-up probe");
	ensure(upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Wall ACK forwarded");
	for($tick = 1; $tick <= 8; ++$tick){
		ensure(!upstream($player, input($tick, 64.0, x: 4.5)), "Normal input blocked near a wall");
	}
	ensure(!isset($core->getLevels(hrtime(true))["phase-a"]), "Standing near a wall counted");
	foreach([6.5, 6.5] as $x){
		ensure(!upstream($player, input($tick++, 64.0, x: $x)), "Phase observation cancelled input");
	}
	ensure(($core->getLevels(hrtime(true))["phase-a"] ?? 0) === 1, "Confirmed wall traversal missed");
	foreach([6.3, 6.1, 5.9, 5.7, 5.5, 5.3, 5.1, 4.9, 4.7, 4.5, 4.5] as $x){
		ensure(!upstream($player, input($tick++, 64.0, x: $x)), "Gradual movement cancelled");
	}
	$levels = $core->getLevels(hrtime(true));
	ensure(($levels["phase-a"] ?? 0) === 2, "Gradual wall entry missed");
	ensure(!isset($levels["fly-a"]) && !isset($levels["speed-a"]), "Uncertain support counted as speed or flight");
	downstream($player, UpdateBlockPacket::create(new BlockPosition(5, 64, 3), 0, 0, 0));
	foreach([6.5, 6.5] as $x){
		upstream($player, input($tick++, 64.0, x: $x));
	}
	ensure(($core->getLevels(hrtime(true))["phase-a"] ?? 0) === 2, "Unsettled wall counted");
	(new PlayerQuitEvent($player))->call();
	echo "Phase A on confirmed and changing walls passed.\n";
}

function liquidWalk(RelayListener $listener, BackendServer $backend) : void{
	$player = new FixturePlayer("liquid", $backend, 63);
	start($player);
	terrain($player, floor: 2);
	metadata($player);
	$core = $listener->getSession($player)?->core ?? throw new RuntimeException("No liquid session");
	$listener->tick();
	$id = $player->connection->probeId ?? throw new RuntimeException("No terrain probe");
	for($tick = 1; $tick <= 18; ++$tick){
		upstream($player, input($tick, 64.0, x: 3.5 + 0.2 * $tick));
	}
	ensure(!isset($core->getLevels(hrtime(true))["jesus-a"]), "Unacknowledged liquid counted");
	usleep(2_000_000);
	ensure(upstream($player, NetworkStackLatencyPacket::response($id * 1000)), "Liquid ACK forwarded");
	usleep(210_000);
	for(; $tick <= 37; ++$tick){
		ensure(!upstream($player, input($tick, 64.0, x: 3.5 + 0.2 * $tick)), "Liquid observation cancelled input");
	}
	$levels = $core->getLevels(hrtime(true));
	ensure(($levels["jesus-a"] ?? 0) === 1 && !isset($levels["fly-a"]), "Liquid traversal was not isolated from flight");
	(new PlayerQuitEvent($player))->call();
	echo "Jesus A on confirmed liquid terrain passed.\n";
}

final class TimedListener implements Listener{
	public int $elapsedNs = 0;

	public function __construct(private RelayListener $listener, private ?TickBreakdown $parts){}

	public function onClient(ClientPacketEvent $event) : void{
		$start = hrtime(true);
		$this->listener->onClient($event);
		$duration = hrtime(true) - $start;
		$this->elapsedNs += $duration;
		$this->parts?->record($event->getPacketId() === NetworkStackLatencyPacket::NETWORK_ID ? "ACK replies" : "Player inputs", $duration);
	}

	public function onBackend(BackendPacketEvent $event) : void{
		$start = hrtime(true);
		$this->listener->onBackend($event);
		$duration = hrtime(true) - $start;
		$this->elapsedNs += $duration;
		$this->parts?->record("Backend packets", $duration);
	}
}

function benchmark(RelayListener $listener, BackendServer $backend, bool $profile, ?TickCpu $cpu, ?TickBreakdown $parts) : void{
	$timer = null;
	$handlerSamples = [];
	if($profile){
		$timer = new TimedListener($listener, $parts);
		HandlerList::unregister($listener);
		HandlerList::register($timer);
	}
	$players = [];
	for($i = 0; $i < 100; ++$i){
		$player = new FixturePlayer("test-$i", $backend, $i + 1);
		start($player);
		terrain($player);
		metadata($player);
		$players[] = $player;
	}
	$replies = [];
	$samples = [];
	$acks = 0;
	$started = hrtime(true);
	for($tick = 0; $tick < 260; ++$tick){
		$cpu?->start();
		$start = hrtime(true);
		$listener->tick($start);
		if($timer !== null){
			$timer->elapsedNs = hrtime(true) - $start;
			$parts?->record("Scheduler", $timer->elapsedNs);
		}
		foreach($replies[$tick] ?? [] as [$player, $id]){
			$acks += (int) upstream($player, NetworkStackLatencyPacket::response($id * 1000));
		}
		unset($replies[$tick]);
		$packet = input($tick, 64.0);
		$input = PacketRelay::encode($packet, ProtocolInfo::CURRENT_PROTOCOL);
		foreach($players as $i => $player){
			(new ClientPacketEvent($player->connection, $packet::NETWORK_ID, $input, ProtocolInfo::CURRENT_PROTOCOL))->call();
			$move = MoveActorAbsolutePacket::create($i + 1, new Vector3(3.5, 65.62, 3.5 + ($tick & 1) * 0.02), 0.0, 0.0, 0.0, 0);
			$buffer = PacketRelay::encode($move, ProtocolInfo::CURRENT_PROTOCOL);
			for($j = 1; $j <= 8; ++$j){
				$target = $players[($i + $j) % 100];
				(new BackendPacketEvent($target, $backend, $move::NETWORK_ID, $buffer, ProtocolInfo::CURRENT_PROTOCOL))->call();
			}
			if($player->connection->probeId !== null){
				$replies[$tick + 40][] = [$player, $player->connection->probeId];
				$player->connection->probeId = null;
			}
		}
		$elapsed = hrtime(true) - $start;
		$parts?->finish($tick >= 60);
		if($tick >= 60){
			$cpu?->stop();
			$samples[] = $elapsed / 1_000_000;
			if($timer !== null){
				$handlerSamples[] = $timer->elapsedNs / 1_000_000;
			}
		}
		$remaining = $started + ($tick + 1) * 50_000_000 - hrtime(true);
		if($remaining > 0){
			usleep(intdiv($remaining, 1000));
		}
	}
	$cpu?->report();
	$parts?->report();
	sort($samples);
	ensure($acks > 6_000, "Too few ACKs");
	printf("AquaRelay fixture | 100 players | 20 TPS | 40-tick RTT | %d ACKs | mean %.3f ms | p99 %.3f ms\n", $acks, array_sum($samples) / count($samples), $samples[197]);
	if($timer !== null){
		HandlerList::unregister($timer);
		sort($handlerSamples);
		printf("Cairn handlers and scheduler | mean %.3f ms | p99 %.3f ms | %.2f%% of 50 ms at p99\n",
			array_sum($handlerSamples) / count($handlerSamples), $handlerSamples[197], $handlerSamples[197] * 2);
	}
}

$root = dirname(__DIR__, 2);
$data = sys_get_temp_dir() . "/cairn-integration-" . bin2hex(random_bytes(6)) . "/";
mkdir($data . "data/Cairn", 0755, true);
file_put_contents($data . "data/Cairn/palettes.yml", "fixture:\n  protocol: " . ProtocolInfo::CURRENT_PROTOCOL . "\n  hashed: false\n  blocks:\n    0: air\n    1: solid\n    2: liquid\n    3: solid\n  minimum-break-ticks:\n    3: 10\n");
$server = new class extends ProxyServer{
	private FixtureLogger $testLogger;
	private TaskScheduler $testScheduler;
	private SimpleCommandMap $testCommands;

	public function __construct(){
		$this->testLogger = new FixtureLogger();
		$this->testScheduler = new TaskScheduler();
		$this->testCommands = new SimpleCommandMap($this->testLogger);
	}
	public function getLogger() : MainLogger{ return $this->testLogger; }
	public function getScheduler() : TaskScheduler{ return $this->testScheduler; }
	public function getCommandMap() : SimpleCommandMap{ return $this->testCommands; }
};
HandlerList::setLogger($server->getLogger());
$loader = new PharPluginLoader($server, $data);
$manager = new PluginManager($server, new PluginLoader($server, $data));
$plugin = $loader->load($root . "/build/Cairn-aquarelay.phar") ?? throw new RuntimeException("Could not load Cairn");
$manager->enablePlugin($plugin);
ensure($plugin->isEnabled(), "Plugin did not enable");
ensure(!class_exists("pocketmine\\player\\Player"), "Fixture loaded Altay classes");
$listener = (new ReflectionProperty($plugin, "listener"))->getValue($plugin);
$backend = BackendServer::create("fixture", "127.0.0.1", 19133, 0);
if(in_array("--benchmark", $argv, true)){
	require __DIR__ . "/../benchmarks/TickCpu.php";
	require __DIR__ . "/../benchmarks/TickBreakdown.php";
	$breakdown = in_array("--breakdown", $argv, true);
	benchmark($listener, $backend, $breakdown || in_array("--handlers", $argv, true), in_array("--cpu", $argv, true) ? new TickCpu() : null, $breakdown ? new TickBreakdown() : null);
}else{
	verifyPacketReader();
	integration($listener, $backend);
	verifyMoveBroadcast($listener, $backend);
	verifyMining($listener, $backend);
	verifyWall($listener, $backend);
	liquidWalk($listener, $backend);
}
$manager->disablePlugin($plugin);
ensure(!HandlerList::hasHandlers(ClientPacketEvent::class), "Disable retained packet listener");
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($data, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path){
	$path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
}
rmdir($data);
