<?php

declare(strict_types=1);

use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityMotionEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

function benchmark(int $count, bool $realtime) : void{
	$settings = Environment::settings();
	if(!$realtime){
		//the accelerated loop can run thousands of client ticks per second
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $settings["checks"];
		$checks["input-rate"]["alert"] = 0;
		$settings["checks"] = $checks;
	}
	$plugin = Environment::enable($settings);
	$clients = [];
	$motion = new Vector3(0.2, 0.4, 0);
	for($i = 0; $i < $count; ++$i){
		$player = new SimulatedPlayer("Player$i");
		(new PlayerJoinEvent($player, ""))->call();
		$clients[] = [$player, new SimulatedConnection($player)];
	}

	$viewers = [];
	for($i = 0; $i < $count; ++$i){
		for($j = 1; $j <= 8; ++$j){
			$viewers[$i][] = $clients[($i + $j) % $count][1];
		}
	}
	$warmup = $realtime ? 60 : 100;
	$duration = $realtime ? 200 : 1000;
	$samples = [];
	$replies = [];
	$acknowledged = 0;
	for($tick = 0; $tick < $warmup + $duration; ++$tick){
		$from = new Location($tick * 0.2, 64, 0, null, 0, 0);
		$to = new Location(($tick + 1) * 0.2, 64, 0, null, 0, 0);
		$packet = new SimulatedInput($tick);
		$start = hrtime(true);
		$plugin->getScheduler()->mainThreadHeartbeat($tick);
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
		foreach($clients as $index => [$player, $connection]){
			(new DataPacketDecodeEvent($connection, $packet->pid(), ""))->call();
			(new DataPacketReceiveEvent($connection, $packet))->call();
			(new PlayerMoveEvent($player, $from, $to))->call();
			$move = MoveActorAbsolutePacket::create($player->getId(), $to, 0, 0, 0, 1);
			(new DataPacketSendEvent($viewers[$index], [$move]))->call();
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
		if($tick >= $warmup){
			$samples[] = $elapsedNs / 1_000_000;
		}
		if($realtime && $elapsedNs < 50_000_000){
			usleep(intdiv(50_000_000 - $elapsedNs, 1000));
		}
	}
	Environment::disable($plugin);
	sort($samples, SORT_NUMERIC);
	$p99 = $samples[(int) ceil($duration * 0.99) - 1];
	printf("%3d players   mean %.3f ms   p99 %.3f ms   %.2f%% of 50 ms at p99   %d ACKs\n",
		$count, array_sum($samples) / $duration, $p99, $p99 * 2, $acknowledged);
}

$realtime = in_array("--realtime", $argv, true);
echo "Altay events, eight viewers per player, replies after 40 ticks. No transport, physics or terrain.\n";
echo $realtime ? "20 TPS, 200 samples after warmup.\n" : "Accelerated, 1000 samples after warmup.\n";
foreach([50, 100, 200] as $count){
	benchmark($count, $realtime);
}
