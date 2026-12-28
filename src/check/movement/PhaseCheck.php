<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\network\LatencyTracker;
use cairn\network\TransactionQueue;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\AxisAlignedBB;
use function abs;
use function floor;
use function max;
use function min;
use function sprintf;
use function sqrt;

final class PhaseCheck{
	public const NAME = "phase-a";

	private const PENETRATION = 0.22;
	private const STEP = 0.65;

	private ?Position $start = null;
	private ?Position $last = null;
	private int $startNs = 0;
	private string $measurement = "";

	public function reset() : void{
		$this->start = $this->last = null;
		$this->measurement = "";
	}

	public function record(Position $from, Position $to, Size $size, LatencyTracker $latency, int $nowNs) : bool{
		$start = $this->start;
		$last = $this->last;
		$this->start = $this->last = null;
		if($from->world !== $to->world || !$from->isValid() || !$to->isValid() ||
			max(abs($to->x), abs($to->z)) > 1_000_000.0 || abs($to->y) > 32_768.0 ||
			abs($to->y - $from->y) > self::STEP || ($from->x == $to->x && $from->z == $to->z)){
			return false;
		}
		//combine short, straight inputs so a gradual entry still starts outside the wall
		if($start !== null && $last !== null && $start->world === $from->world && $last->equals($from) &&
			$nowNs - $this->startNs <= 250_000_000 && abs($to->y - $start->y) <= self::STEP &&
			($from->x - $start->x) * ($to->x - $from->x) >= 0.0 &&
			($from->z - $start->z) * ($to->z - $from->z) >= 0.0){
			$from = $start;
		}else{
			$this->startNs = $nowNs;
		}
		$dx = abs($to->x - $from->x);
		$dz = abs($to->z - $from->z);
		if($dx * $dx + $dz * $dz > 25.0){
			return false;
		}
		$radius = $size->getWidth() * 0.5;
		$height = $size->getHeight();
		//only the vertical band occupied at both ends, above a possible step
		$bottom = max($from->y, $to->y) + self::STEP;
		$top = min($from->y, $to->y) + $height - 0.1;
		if(!($radius > self::PENETRATION && $radius <= 1.0 && $height <= 4.0 && $top > $bottom)){
			return false;
		}
		$window = $latency->getReachWindowNs($nowNs);
		$queue = $latency->getTransactions();
		if($window === null || $queue->hasUnsettledPlayerState()){
			return false;
		}

		if(max($dx, $dz) < self::PENETRATION){
			$this->start = $from;
			$this->last = $to;
			return false;
		}
		$world = $from->getWorld();
		$sweep = new AxisAlignedBB(
			min($from->x, $to->x) - $radius, $bottom, min($from->z, $to->z) - $radius,
			max($from->x, $to->x) + $radius, $top, max($from->z, $to->z) + $radius
		);
		$minX = (int) floor($sweep->minX) >> 4;
		$maxX = (int) floor($sweep->maxX) >> 4;
		$minZ = (int) floor($sweep->minZ) >> 4;
		$maxZ = (int) floor($sweep->maxZ) >> 4;
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				if(!$world->isChunkLoaded($x, $z)){
					return false;
				}
			}
		}
		$boxes = $world->getBlockCollisionBoxes($sweep);
		if($boxes === null || $boxes === []){
			return false;
		}

		//both axis orders must be blocked. a straight diagonal alone can cut a legal corner
		$core = $radius - self::PENETRATION;
		$xFirst = $zFirst = $crossed = false;
		foreach($boxes as $box){
			if(!$box->intersectsWith($sweep)){
				continue;
			}
			//allow a player already embedded in the wall to get out
			if($from->x + $radius > $box->minX + 0.01 && $from->x - $radius < $box->maxX - 0.01 &&
				$from->z + $radius > $box->minZ + 0.01 && $from->z - $radius < $box->maxZ - 0.01){
				return false;
			}
			$left = $box->minX - $core;
			$right = $box->maxX + $core;
			$near = $box->minZ - $core;
			$far = $box->maxZ + $core;
			if(max($from->x, $to->x) <= $left || min($from->x, $to->x) >= $right ||
				max($from->z, $to->z) <= $near || min($from->z, $to->z) >= $far){
				continue;
			}
			//the two possible detours may be blocked by unrelated boxes off the actual path
			if(!$crossed){
				if($dx == 0.0 || $dz == 0.0){
					$crossed = true;
				}else{
					$x1 = ($left - $from->x) / ($to->x - $from->x);
					$x2 = ($right - $from->x) / ($to->x - $from->x);
					$z1 = ($near - $from->z) / ($to->z - $from->z);
					$z2 = ($far - $from->z) / ($to->z - $from->z);
					$crossed = max(min($x1, $x2), min($z1, $z2)) < min(max($x1, $x2), max($z1, $z2));
				}
			}
			$xFirst = $xFirst || ($from->z > $near && $from->z < $far) || ($to->x > $left && $to->x < $right);
			$zFirst = $zFirst || ($from->x > $left && $from->x < $right) || ($to->z > $near && $to->z < $far);
		}
		if(!$crossed || !$xFirst || !$zFirst){
			$this->start = $from;
			$this->last = $to;
			return false;
		}
		if(!self::stable($sweep, $queue, $nowNs, $window)){
			return false;
		}
		$this->measurement = sprintf("%.3f blocks horizontally through collision, %.3f vertical", sqrt($dx * $dx + $dz * $dz), $to->y - $from->y);
		return true;
	}

	private static function stable(AxisAlignedBB $box, TransactionQueue $queue, int $nowNs, int $window) : bool{
		$minX = (int) floor($box->minX);
		$minY = (int) floor($box->minY) - 1;
		$minZ = (int) floor($box->minZ);
		$maxX = (int) floor($box->maxX);
		$maxY = (int) floor($box->maxY);
		$maxZ = (int) floor($box->maxZ);
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				for($y = $minY; $y <= $maxY; ++$y){
					if(($x === $minX || ($x & 15) === 0) && ($z === $minZ || ($z & 15) === 0) &&
						($y === $minY || ($y & 15) === 0) &&
						$queue->hasUnsettledSection(($x >> 4) . ":" . ($y >> 4) . ":" . ($z >> 4), $nowNs)){
						return false;
					}
					if($queue->hasUnsettledBlock($x, $y, $z, $nowNs, $window)){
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
