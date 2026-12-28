<?php

declare(strict_types=1);

use cairn\check\combat\ReachCheck;
use cairn\core\combat\AttackFrame;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\InputMode;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

$clients = [];
for($i = 0; $i < 100; ++$i){
	$player = new SimulatedPlayer("Player$i");
	$clients[] = [$player, new SimulatedConnection($player), new SimulatedPlayer("Target$i"), new LatencyTracker(), new ReachCheck()];
}

$samples = [];
$attacks = 0;
$replies = [];
for($tick = 0; $tick < 1100; ++$tick){
	$now = $tick * 50_000_000;
	$pos = new Vector3(0, 65.621, 3.5 + 0.1 * sin($tick * 0.05));
	$eyes = new Vector3(0, 65.62, 0);
	foreach($clients as $index => [, $connection, $target, $latency]){
		if(isset($replies[$tick][$index])){
			$latency->acknowledge($replies[$tick][$index], $now);
		}
		$latency->getTransactions()->recordActor($target->getId(), $pos);
		$latency->probe($connection->sendProbe(...), $now);
		if($connection->probeId !== null){
			$replies[$tick + 40][$index] = $connection->probeId;
			$connection->probeId = null;
		}
	}
	unset($replies[$tick]);

	$packet = new SimulatedInput($tick, InputMode::MOUSE_KEYBOARD, testPosition: $eyes);
	$start = hrtime(true);
	foreach($clients as $index => [$player, , $target, $latency, $reach]){
		$reach->recordInput(AttackFrame::fromInput($tick, InputPacket::read($packet), $now));
		if(($tick + $index) % 2 === 0){
			$reach->recordAttack($target->getId(), $eyes, $now);
			$failed = $reach->check(new AltayPlayer($player), AltayPlayer::actor($target), $latency, $now);
			if($tick >= 100){
				if(!$failed){
					throw new RuntimeException("Expected an out-of-range hit");
				}
				++$attacks;
			}
		}
	}
	if($tick >= 100){
		$samples[] = (hrtime(true) - $start) / 1_000_000;
	}
}
sort($samples, SORT_NUMERIC);
printf("100 inputs and 50 attacks/tick, 2 s RTT, %d attacks, mean %.3f ms, p99 %.3f ms (%.2f%% of a tick)\n",
	$attacks, array_sum($samples) / count($samples), $samples[989], $samples[989] * 2);
