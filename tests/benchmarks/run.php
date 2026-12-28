<?php

declare(strict_types=1);

use cairn\Cairn;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\tests\fixture\SimulatedWorld;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityMotionEvent;
use pocketmine\event\Event;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;

require __DIR__ . "/TickCpu.php";
require __DIR__ . "/TickBreakdown.php";
require dirname(__DIR__, 2) . "/vendor/autoload.php";

const TICK_BUDGET_MS = 2.5;

function timeHandlers(Cairn $plugin, int &$elapsedNs, ?TickBreakdown $parts) : void{
	$manager = $plugin->getServer()->getPluginManager();
	$lists = HandlerListManager::global();
	foreach([DataPacketDecodeEvent::class, DataPacketReceiveEvent::class, PlayerMoveEvent::class, DataPacketSendEvent::class, EntityMotionEvent::class] as $class){
		foreach($lists->getHandlersFor($class) as $listener){
			if($listener->getPlugin() !== $plugin){
				continue;
			}
			$handler = $listener->getHandler();
			$lists->getListFor($class)->unregister($listener);
			$manager->registerEvent($class, static function(Event $event) use ($handler, &$elapsedNs, $parts) : void{
				$start = hrtime(true);
				$handler($event);
				$duration = hrtime(true) - $start;
				$elapsedNs += $duration;
				if($parts !== null){
					$parts->record(match(true){
						$event instanceof DataPacketSendEvent => "Outbound packets",
						$event instanceof PlayerMoveEvent => "Position history",
						$event instanceof EntityMotionEvent => "Motion events",
						$event instanceof DataPacketReceiveEvent => $event->getPacket() instanceof NetworkStackLatencyPacket ? "ACK replies" : "Player inputs",
						default => "Packet decode events"
					}, $duration);
				}
			}, $listener->getPriority(), $plugin, $listener->isHandlingCancelled());
		}
	}
}

function benchmark(int $count, bool $realtime, bool $movement, bool $profile, ?TickCpu $cpu, ?TickBreakdown $parts) : void{
	$world = $movement ? new SimulatedWorld() : null;
	$settings = Environment::settings();
	if(!$realtime){
		//the accelerated loop can run thousands of client ticks per second
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $settings["checks"];
		$checks["input-rate"]["alert"] = 0;
		$settings["checks"] = $checks;
	}
	$plugin = Environment::enable($settings);
	$handlerNs = 0;
	$handlerSamples = [];
	if($profile){
		timeHandlers($plugin, $handlerNs, $parts);
	}
	$clients = [];
	$motion = new Vector3(0.2, 0.4, 0);
	for($i = 0; $i < $count; ++$i){
		$player = new SimulatedPlayer("Player$i", $world);
		(new PlayerJoinEvent($player, ""))->call();
		$clients[] = [$player, new SimulatedConnection($player)];
	}

	$participants = [];
	foreach($clients as $i => [$player, $connection]){
		$viewers = [];
		for($j = 1; $j <= 8; ++$j){
			$viewers[] = $clients[($i + $j) % $count][1];
		}
		$participants[] = [$player, $connection, $viewers];
	}
	$warmup = $realtime ? 60 : 100;
	$duration = $realtime ? 200 : 1000;
	$samples = [];
	$replies = [];
	$acknowledged = 0;
	for($tick = 0; $tick < $warmup + $duration; ++$tick){
		$from = new Location($tick * 0.2, 64, 0, $world, 0, 0);
		$to = new Location(($tick + 1) * 0.2, 64, 0, $world, 0, 0);
		$packet = $movement ?
			new SimulatedInput($tick, testYaw: $tick * 0.15, testPosition: new Vector3($to->x, 65.621, 0)) :
			new SimulatedInput($tick);
		$handlerNs = 0;
		$cpu?->start();
		$start = hrtime(true);
		$plugin->getScheduler()->mainThreadHeartbeat($tick);
		if($profile){
			$handlerNs = hrtime(true) - $start;
			$parts?->record("Scheduler", $handlerNs);
		}
		foreach($replies[$tick] ?? [] as [$target, $id]){
			$decode = new DataPacketDecodeEvent($target, NetworkStackLatencyPacket::NETWORK_ID, "");
			$decode->cancel();
			$decode->call();
			if(!$decode->isCancelled()){
				$reply = new DataPacketReceiveEvent($target, NetworkStackLatencyPacket::response($id * 1000));
				$reply->call();
				if($reply->isCancelled()){
					++$acknowledged;
				}
			}
		}
		unset($replies[$tick]);
		foreach($participants as $index => [$player, $connection, $viewers]){
			(new DataPacketDecodeEvent($connection, $packet->pid(), ""))->call();
			(new DataPacketReceiveEvent($connection, $packet))->call();
			(new PlayerMoveEvent($player, $from, $to))->call();
			if($movement){
				$player->feet = $to;
			}
			$move = MoveActorAbsolutePacket::create($player->getId(), $to, 0, 0, 0, 1);
			(new DataPacketSendEvent($viewers, [$move]))->call();
			if(($tick + $index) % 20 === 0){
				(new EntityMotionEvent($player, $motion))->call();
				(new DataPacketSendEvent([$connection], [SetActorMotionPacket::create($player->getId(), $motion, 0)]))->call();
			}
			if($connection->probeId !== null){
				$replies[$tick + 40][] = [$connection, $connection->probeId];
				$connection->probeId = null;
			}
		}
		$elapsedNs = hrtime(true) - $start;
		$parts?->finish($tick >= $warmup);
		if($tick >= $warmup){
			$cpu?->stop();
			$samples[] = $elapsedNs / 1_000_000;
			if($profile){
				$handlerSamples[] = $handlerNs / 1_000_000;
			}
		}
		if($realtime && $elapsedNs < 50_000_000){
			usleep(intdiv(50_000_000 - $elapsedNs, 1000));
		}
	}
	Environment::disable($plugin);
	//allow the scheduler one extra tick to cross the 100 ms probe interval
	if($realtime && $acknowledged < $count * intdiv($warmup + $duration - 40, 3)){
		throw new RuntimeException("Too few ACKs for the simulated transaction load");
	}
	$cpu?->report();
	$parts?->report();
	sort($samples, SORT_NUMERIC);
	$p99 = $samples[(int) ceil($duration * 0.99) - 1];
	printf("%3d players   mean %.3f ms   p99 %.3f ms   %.2f%% of 50 ms at p99   %d ACKs\n",
		$count, array_sum($samples) / $duration, $p99, $p99 * 2, $acknowledged);
	if($profile){
		sort($handlerSamples, SORT_NUMERIC);
		$handlerP99 = $handlerSamples[(int) ceil($duration * 0.99) - 1];
		printf("Cairn handlers and scheduler   mean %.3f ms   p99 %.3f ms   %.2f%% of 50 ms at p99\n",
			array_sum($handlerSamples) / $duration, $handlerP99, $handlerP99 * 2);
	}
	if($count === 100){
		printf("100-player p99 budget of %.2f ms (5%%): %s\n", TICK_BUDGET_MS, $p99 <= TICK_BUDGET_MS ? "within budget" : "over budget");
	}
}

$realtime = in_array("--realtime", $argv, true);
$breakdown = in_array("--breakdown", $argv, true);
$profile = $breakdown || in_array("--handlers", $argv, true);
$movement = in_array("--world", $argv, true);
$jitStatus = function_exists("opcache_get_status") ? (opcache_get_status(false)["jit"] ?? null) : null;
$jit = is_array($jitStatus) && ($jitStatus["on"] ?? false) === true;
printf("PHP %s, JIT %s. Altay events, eight viewers per player, replies after 40 ticks. No transport or physics.\n", PHP_VERSION, $jit ? "on" : "off");
echo $movement ? "Walking and turning in a simulated world.\n" : "Event dispatch without a loaded world.\n";
echo $realtime ? "20 TPS, 200 samples after warmup.\n" : "Accelerated, 1000 samples after warmup.\n";
$counts = in_array("--100", $argv, true) ? [100] : [50, 100, 200];
foreach($counts as $count){
	benchmark($count, $realtime, $movement, $profile, in_array("--cpu", $argv, true) ? new TickCpu() : null, $breakdown ? new TickBreakdown() : null);
}
