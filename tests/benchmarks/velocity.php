<?php

declare(strict_types=1);

use cairn\check\movement\VelocityChecks;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\tests\fixture\SimulatedWorld;
use pocketmine\math\Vector3;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

$world = new SimulatedWorld();

$clients = [];
for($i = 0; $i < 100; ++$i){
	$player = new SimulatedPlayer("Player$i", $world);
	$clients[] = [$player, new SimulatedConnection($player), new LatencyTracker(), new VelocityChecks(true, true)];
}

$samples = [];
$replies = [];
for($tick = 0; $tick < 1100; ++$tick){
	$now = $tick * 50_000_000;
	$start = hrtime(true);
	foreach($clients as $index => [$player, $connection, $latency, $checks]){
		$age = ($tick + $index) % 20;
		if($age === 0){
			$motion = new Vector3(0.24, 0.4, -0.32);
			$checks->expectHit($tick, $now);
			$checks->sent($motion, $tick, $now);
			$latency->getTransactions()->changes()->motion = $motion;
			$latency->probe($connection->sendProbe(...), $now + 1);
			$replies[$tick + 40][$index] = $connection->probeId;
		}
		if(isset($replies[$tick][$index])){
			$latency->acknowledge($replies[$tick][$index], $now);
			$checks->acknowledge($latency, $tick);
		}
		$scale = $tick >= 40 && $age < 11 ? 0.91 ** $age : 0.0;
		$dy = $scale > 0.0 ? (0.4 + 3.92) * 0.98 ** $age - 3.92 : 0.0;
		$feet = $player->feet->add(0.24 * $scale, $dy, -0.32 * $scale)->round(4);
		$feet->y = max(64.0, $feet->y);
		$input = new SimulatedInput($tick, testPosition: $player->getOffsetPosition($feet));
		if($checks->isTracking() && $checks->recordInput(new AltayPlayer($player), InputPacket::read($input), $latency, $tick + 1, $now) !== []){
			throw new RuntimeException("Unexpected velocity violation at tick $tick");
		}
		$player->feet = $feet;
		$player->grounded = $feet->y === 64.0;
	}
	unset($replies[$tick]);
	if($tick >= 100){
		$samples[] = (hrtime(true) - $start) / 1_000_000;
	}
}
sort($samples, SORT_NUMERIC);
printf("100 players, 100 hits/s, 2 s RTT, mean %.3f ms, p99 %.3f ms (%.2f%% of a tick)\n",
	array_sum($samples) / count($samples), $samples[989], $samples[989] * 2);
echo $clients[0][3]->getReport() . "\n";
