<?php

declare(strict_types=1);

namespace cairn\core\movement;

use cairn\core\network\LatencyTracker;
use cairn\core\network\TransactionQueue;
use cairn\core\state\CorrectablePlayer;
use cairn\core\state\Position;
use cairn\core\state\Size;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use function abs;
use function count;
use function floor;
use function sprintf;

final class MovementSetback{
	private const HISTORY_SIZE = 8;
	private const COOLDOWN_NS = 750_000_000;

	/** @var Position[] */
	private array $ground = [];
	private int $lastGround = -1;
	private ?Position $takeoff = null;
	private float $fallDistance = 0.0;
	private ?int $pendingNs = null;
	private ?Vector3 $expected = null;
	private int $lastSyncNs = 0;
	private int $resends = 0;
	private int $nextNs = 0;
	private int $sent = 0;
	private int $expired = 0;

	public function reset() : void{
		$this->ground = [];
		$this->lastGround = -1;
		$this->takeoff = null;
		$this->pendingNs = null;
		$this->expected = null;
		$this->nextNs = 0;
	}

	public function recordGround(Position $feet, bool $initial = false) : void{
		$last = $this->ground[$this->lastGround] ?? null;
		if($last !== null && ($initial || ($last->world === $feet->world && $last->equals($feet)))){
			return;
		}
		$this->lastGround = ($this->lastGround + 1) % self::HISTORY_SIZE;
		$this->ground[$this->lastGround] = $feet;
	}

	public function recordJump(?Position $from, float $fallDistance = 0.0) : void{
		$this->takeoff = $from;
		$this->fallDistance = $fallDistance;
	}

	public function awaitsPosition() : bool{
		return $this->expected !== null;
	}

	public function resync(CorrectablePlayer $player, LatencyTracker $latency, int $nowNs) : void{
		if($this->expected === null || $nowNs - $this->lastSyncNs < $latency->getResyncIntervalNs($nowNs)){
			return;
		}
		if(!$player->isAlive() || $player->isRiding() || $player->isCreative() || $player->isSleeping()){
			$this->reset();
			return;
		}
		//resend the current server position without teleporting or resetting fall distance
		$feet = $player->getPosition();
		$this->expected = $player->getOffsetPosition($feet);
		$this->lastSyncNs = $nowNs;
		++$this->resends;
		$player->resyncMovement($feet);
	}

	public function acceptsPosition(Vector3 $position) : bool{
		if($this->expected === null){
			return true;
		}
		//NOTE: use the same one-block tolerance as the server for movement after a teleport
		if($position->distanceSquared($this->expected) <= 1.0){
			$this->expected = null;
			return true;
		}
		return false;
	}

	public function isPending(LatencyTracker $latency, int $nowNs) : bool{
		if($this->pendingNs === null){
			return false;
		}
		//an ACK for a probe sent before the teleport cannot release the correction
		$confirmed = $latency->getTransactions()->getConfirmed()->getCorrectionSentNs();
		if($confirmed === null || $confirmed <= $this->pendingNs){
			if($nowNs - $this->pendingNs < LatencyTracker::TIMEOUT_NS){
				return true;
			}
			++$this->expired;
		}
		$this->pendingNs = null;
		$this->nextNs = $nowNs + self::COOLDOWN_NS;
		return false;
	}

	public function apply(CorrectablePlayer $player, LatencyTracker $latency, bool $useTakeoff, int $nowNs) : bool{
		if($this->expected !== null || $this->isPending($latency, $nowNs) || $nowNs < $this->nextNs ||
			!$player->isConnected() || !$player->isAlive() || $player->isCreative() || $player->isRiding() ||
			$player->isFlying() || $player->isGliding() || $player->isSleeping() || !$player->hasBlockCollision()){
			return false;
		}

		$this->nextNs = $nowNs + self::COOLDOWN_NS;
		$queue = $latency->getTransactions();
		$size = $player->getSize();
		$position = $useTakeoff && $this->takeoff !== null ?
			self::destination($player, $this->takeoff, $size, $queue, $nowNs, false) : null;
		$air = $position !== null;
		for($age = 0; $position === null && $age < count($this->ground); ++$age){
			$index = ($this->lastGround + self::HISTORY_SIZE - $age) % self::HISTORY_SIZE;
			$position = self::destination($player, $this->ground[$index], $size, $queue, $nowNs, true);
		}
		if($position === null){
			return false;
		}

		//teleport fires the session reset synchronously. keep the verified ground for a second jump
		$ground = $this->ground;
		$lastGround = $this->lastGround;
		$fallDistance = $this->fallDistance;
		if(!$player->teleport(clone $position)){
			return false;
		}
		$actual = $player->getPosition();
		if($actual->world === $position->world && $actual->distanceSquared($position) < 0.000001){
			$this->ground = $ground;
			$this->lastGround = $lastGround;
			if($air){
				$player->setFallDistance($fallDistance);
			}
		}
		$this->takeoff = null;
		$this->expected = $player->getOffsetPosition($actual);
		$this->lastSyncNs = $nowNs;
		$this->pendingNs = $nowNs;
		++$this->sent;
		return true;
	}

	private static function destination(CorrectablePlayer $player, Position $feet, Size $size, TransactionQueue $queue, int $nowNs, bool $ground) : ?Position{
		if(!$feet->isValid() || $feet->world !== $player->getPosition()->world || $size->getWidth() > 2.0 || $size->getHeight() > 4.0){
			return null;
		}
		$world = $feet->getWorld();
		if(!$world->isInLoadedTerrain($feet) || MovementTerrain::hasUnsettledFloor($feet, $size, $queue, $nowNs)){
			return null;
		}
		$radius = $size->getWidth() * 0.5;
		$body = new AxisAlignedBB(
			$feet->x - $radius, $feet->y + 0.001, $feet->z - $radius,
			$feet->x + $radius, $feet->y + $size->getHeight(), $feet->z + $radius
		);
		$maxX = (int) floor($body->maxX);
		$maxY = (int) floor($body->maxY + 0.05);
		$maxZ = (int) floor($body->maxZ);
		for($x = (int) floor($body->minX); $x <= $maxX; ++$x){
			for($z = (int) floor($body->minZ); $z <= $maxZ; ++$z){
				if(!$world->isChunkLoaded($x >> 4, $z >> 4)){
					return null;
				}
				for($y = (int) floor($feet->y - 0.05); $y <= $maxY; ++$y){
					$block = $world->getBlockAt($x, $y, $z);
					if($block === null || $block->hazard){
						return null;
					}
				}
			}
		}
		if($ground){
			//snap rounding error to the actual collision surface, including slabs and stairs
			$floor = new AxisAlignedBB($body->minX, $feet->y - 0.05, $body->minZ, $body->maxX, $feet->y + 0.05, $body->maxZ);
			$top = null;
			foreach(($world->getBlockCollisionBoxes($floor) ?? []) as $box){
				if(abs($box->maxY - $feet->y) <= 0.05 && ($top === null || $box->maxY > $top)){
					$top = $box->maxY;
				}
			}
			if($top === null){
				return null;
			}
			$body = $body->offsetCopy(0, $top - $feet->y, 0);
			$feet = new Position($feet->x, $top, $feet->z, $world);
		}
		return $world->getBlockCollisionBoxes($body) === [] ? $feet : null;
	}

	public function getReport() : string{
		return sprintf("%d setbacks, %d resends, %d expired, %s", $this->sent, $this->resends, $this->expired,
			$this->expected !== null ? "awaiting position" : ($this->pendingNs !== null ? "awaiting ACK" : ($this->ground === [] ? "no ground saved" : "ground saved")));
	}
}
