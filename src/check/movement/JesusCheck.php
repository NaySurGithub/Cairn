<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\core\network\LatencyTracker;
use cairn\core\state\EffectIds;
use cairn\core\state\PlayerView;
use cairn\core\state\Position;
use function abs;
use function floor;
use function max;
use function min;
use function round;
use function sprintf;
use function sqrt;

final class JesusCheck{
	public const NAME = "jesus-a";

	private ?Position $start = null;
	private int $steps = 0;
	private float $minY = 0.0;
	private float $maxY = 0.0;
	private string $measurement = "";

	public function reset() : void{
		$this->start = null;
		$this->steps = 0;
	}

	public function isOverLiquid() : bool{
		return $this->start !== null;
	}

	public function record(PlayerView $player, LatencyTracker $latency, Position $feet, float $horizontalSquared, float $dy, int $tick, int $nowNs) : bool{
		if($horizontalSquared < 0.0004 || $horizontalSquared > 1.0 || abs($dy) > 0.035){
			$this->reset();
			return false;
		}
		//spread the first block lookup over four ticks. once on liquid, verify every step
		if($this->start === null && ($tick & 3) !== ($player->getId() & 3)){
			return false;
		}
		$surface = (int) round($feet->y);
		if($feet->y < $surface - 0.12 || $feet->y > $surface + 0.05 ||
			!self::overLiquid($player, $latency, $feet, $surface, $nowNs)){
			$this->reset();
			return false;
		}
		if($this->start === null || $feet->y < $this->maxY - 0.045 || $feet->y > $this->minY + 0.045){
			$this->start = $feet;
			$this->steps = 0;
			$this->minY = $this->maxY = $feet->y;
			return false;
		}
		$this->minY = min($this->minY, $feet->y);
		$this->maxY = max($this->maxY, $feet->y);
		if(++$this->steps < 10){
			return false;
		}
		$dx = $feet->x - $this->start->x;
		$dz = $feet->z - $this->start->z;
		$distanceSquared = $dx * $dx + $dz * $dz;
		if($distanceSquared < 1.5 ** 2){
			return false;
		}
		$this->measurement = sprintf("%.2f blocks over liquid, %d steps, %.3f vertical range", sqrt($distanceSquared), $this->steps, $this->maxY - $this->minY);
		$this->reset();
		return true;
	}

	private static function overLiquid(PlayerView $player, LatencyTracker $latency, Position $feet, int $surface, int $nowNs) : bool{
		$world = $feet->getWorld();
		$cx = (int) floor($feet->x);
		$cz = (int) floor($feet->z);
		if(!$world->isChunkLoaded($cx >> 4, $cz >> 4) || !$world->getBlockAt($cx, $surface - 1, $cz)?->liquid){
			return false;
		}
		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$window = $latency->getReachWindowNs($nowNs);
		if($window === null || $queue->hasUnsettledFallState() || $player->isSwimming() || $player->isSpectator() ||
			$player->getAllowFlight() || !$player->hasGravity()){
			return false;
		}
		$effectNs = $nowNs - ($latency->getRttNs($nowNs) ?? 0) - $latency->getJitterAllowanceNs($nowNs);
		if($state->getEffectAmplifier(EffectIds::LEVITATION, $effectNs) !== null ||
			$state->getEffectAmplifier(EffectIds::SLOW_FALLING, $effectNs) !== null){
			return false;
		}
		$size = $player->getSize();
		if($size->getWidth() <= 0.0 || $size->getWidth() > 2.0 || $size->getHeight() < 1.0 || $size->getHeight() > 4.0){
			return false;
		}
		//a single corner on a bank or a lily pad is enough to support the player
		$radius = $size->getWidth() * 0.5 + 0.04;
		$maxX = (int) floor($feet->x + $radius);
		$maxZ = (int) floor($feet->z + $radius);
		$top = (int) floor($feet->y + $size->getHeight());
		for($x = (int) floor($feet->x - $radius); $x <= $maxX; ++$x){
			for($z = (int) floor($feet->z - $radius); $z <= $maxZ; ++$z){
				if(!$world->isChunkLoaded($x >> 4, $z >> 4) ||
					(($x !== $cx || $z !== $cz) && !$world->getBlockAt($x, $surface - 1, $z)?->liquid) ||
					$queue->hasUnsettledBlock($x, $surface - 1, $z, $nowNs, $window)){
					return false;
				}
				for($y = $surface; $y <= $top; ++$y){
					if(!$world->getBlockAt($x, $y, $z)?->air || $queue->hasUnsettledBlock($x, $y, $z, $nowNs, $window)){
						return false;
					}
				}
			}
		}
		return true;
	}

	public function getMeasurement() : string{
		return $this->measurement;
	}
}
