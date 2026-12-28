<?php

declare(strict_types=1);

use cairn\check\movement\MovementChecks;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\tests\fixture\SimulatedWorld;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

$world = new SimulatedWorld();

$clients = [];
for($i = 0; $i < 100; ++$i){
	$player = new SimulatedPlayer("Player$i", $world);
	$clients[] = [$player, new SimulatedConnection($player), new LatencyTracker(), new MovementChecks(true, true, true, true)];
}

$samples = [];
$replies = [];
$heights = [0.0, 0.42, 0.7532, 1.0013, 1.1661, 1.2492, 1.2522, 1.1768, 1.0244, 0.7967, 0.4952, 0.1213, 0.0, 0.0];
for($tick = 0; $tick < 1100; ++$tick){
	$now = $tick * 50_000_000;
	foreach($clients as $index => [$player, $connection, $latency]){
		if(isset($replies[$tick][$index])){
			$latency->acknowledge($replies[$tick][$index], $now);
		}
		$latency->probe($connection->sendProbe(...), $now);
		if($connection->probeId !== null){
			$replies[$tick + 40][$index] = $connection->probeId;
			$connection->probeId = null;
		}
		$height = $index % 2 === 0 ? 0.0 : $heights[($tick + $index) % count($heights)];
		$player->feet->x += $height > 0.0 ? 0.36 : 0.286;
		$player->feet->y = 64 + $height;
		$player->grounded = $height === 0.0;
	}
	unset($replies[$tick]);
	$start = hrtime(true);
	foreach($clients as [$player, , $latency, $checks]){
		if(($flag = $checks->recordInput(new AltayPlayer($player), $latency, $tick, $now)) !== null){
			throw new RuntimeException("Unexpected $flag at tick $tick");
		}
	}
	if($tick >= 100){
		$samples[] = (hrtime(true) - $start) / 1_000_000;
	}
}
sort($samples, SORT_NUMERIC);
printf("100 moving players, 2 s RTT, mean %.3f ms, p99 %.3f ms (%.2f%% of a tick)\n",
	array_sum($samples) / count($samples), $samples[989], $samples[989] * 2);
