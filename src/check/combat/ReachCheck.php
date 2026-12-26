<?php

declare(strict_types=1);

namespace cairn\check\combat;

use cairn\combat\AttackFrame;
use cairn\network\LatencyTracker;
use cairn\network\TransactionQueue;
use pocketmine\entity\Living;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\player\Player;
use function abs;
use function is_finite;
use function max;
use function min;
use function sprintf;
use function sqrt;

final class ReachCheck{
	public const NAME = "reach-a";

	private const DISPLAY_WINDOW_NS = 500_000_000 + TransactionQueue::INTERPOLATION_NS;

	private ?AttackFrame $input = null;
	private ?AttackFrame $previous = null;
	private ?int $targetId = null;
	private ?Vector3 $origin = null;
	private int $attackNs = 0;
	private int $measured = 0;
	private int $uncertain = 0;
	private int $delayed = 0;
	private int $rttNs = 0;
	private ?float $distance = null;
	private int $windowNs = 0;
	private int $recoveryUntilNs = 0;
	private ?Vector3 $beforeStall = null;
	private float $limit = 0.0;

	public function reset() : void{
		$this->previous = $this->input = $this->origin = $this->beforeStall = null;
		$this->recoveryUntilNs = $this->windowNs = 0;
		$this->targetId = null;
		$this->distance = null;
	}

	public function recordInput(?AttackFrame $frame) : void{
		if($frame === null){
			$this->reset();
			return;
		}
		$this->targetId = null;
		$last = $this->input;
		if($last !== null){
			$elapsed = $frame->timeNs - $last->timeNs;
			$consecutive = $frame->sequence === $last->sequence + 1;
			if($elapsed > 150_000_000 || !$consecutive){
				$this->beforeStall = $last->position;
				$this->recoveryUntilNs = $frame->timeNs + TransactionQueue::HISTORY_NS;
			}
			if(!$consecutive || $elapsed > 250_000_000 || $frame->mode !== $last->mode || $frame->interaction !== $last->interaction){
				$last = null;
			}
		}
		$this->previous = $last;
		$this->input = $frame;
	}

	public function recordAttack(int $targetId, Vector3 $origin, int $nowNs) : void{
		$this->targetId = $targetId;
		$this->origin = clone $origin;
		$this->attackNs = $nowNs;
	}

	public function check(Player $player, Living $target, LatencyTracker $latency, int $nowNs) : bool{
		$id = $target->getId();
		$targetId = $this->targetId;
		$this->targetId = null;
		if($targetId !== $id || $nowNs - $this->attackNs > 150_000_000){
			return false;
		}

		$this->distance = null;
		++$this->uncertain;
		$probe = $latency->getLastConfirmedSendNs($nowNs);
		$window = $latency->getReachWindowNs($nowNs);
		$this->windowNs = $window ?? 0;
		if($window === null || $probe === null || $nowNs - $probe > 3_000_000_000 || $this->input === null ||
			$nowNs - $this->input->timeNs > 250_000_000 || $this->previous === null || $this->origin === null || $player->isRiding()){
			return false;
		}
		$recovering = $nowNs < $this->recoveryUntilNs;
		if($recovering){
			$this->windowNs = TransactionQueue::HISTORY_NS;
		}
		$queue = $latency->getTransactions();
		$bounds = $queue->getActorBounds($id, $nowNs, $this->windowNs);
		if($bounds === null){
			return false;
		}

		$mode = $queue->getConfirmed()->getGameMode();
		$creative = $player->isCreative(true);
		if($player->isSpectator() || $mode === GameMode::SPECTATOR || $mode === GameMode::CREATIVE_VIEWER ||
			$mode === GameMode::SURVIVAL_VIEWER || ($mode !== null && $mode !== GameMode::DEFAULT && ($mode === GameMode::CREATIVE) !== $creative)){
			return false;
		}
		//the entity cap is separate from the block picking distance
		$this->limit = $creative ? 7.0 : 3.0;
		$eyes = $player->getEyePos();
		$size = $target->getSize();
		$width = $size->getWidth() * 0.5;
		$height = $size->getHeight();
		$offset = $target->getOffsetPosition(new Vector3(0, 0, 0))->y;
		$bounds->offset(-$eyes->x, -$eyes->y - $offset, -$eyes->z);
		$bounds->expand($width, 0.0, $width);
		$bounds->maxY += $height;

		//the attack can arrive between movement packets. never replace the server's origin with a client claim
		$last = $this->previous->position;
		$input = $this->input->position;
		$origin = $this->origin;
		if($input->distanceSquared($eyes) > 4.0 || $last->distanceSquared($eyes) > 9.0){
			return false;
		}
		if(!is_finite($origin->x) || !is_finite($origin->y) || !is_finite($origin->z) || $origin->distanceSquared($input) > 1.0){
			$origin = $input;
		}
		if($recovering && $this->beforeStall !== null){
			$bounds = $bounds->addCoord($eyes->x - $this->beforeStall->x, $eyes->y - $this->beforeStall->y, $eyes->z - $this->beforeStall->z);
		}
		$bounds->minX -= max($eyes->x, $last->x, $input->x, $origin->x) - $eyes->x;
		$bounds->minY -= max($eyes->y, $last->y, $input->y, $origin->y) - $eyes->y;
		$bounds->minZ -= max($eyes->z, $last->z, $input->z, $origin->z) - $eyes->z;
		$bounds->maxX += $eyes->x - min($eyes->x, $last->x, $input->x, $origin->x);
		$bounds->maxY += $eyes->y - min($eyes->y, $last->y, $input->y, $origin->y);
		$bounds->maxZ += $eyes->z - min($eyes->z, $last->z, $input->z, $origin->z);

		//the absolute error of a network float grows with distance from the world origin
		$bounds->expand(self::precision($eyes->x), self::precision($eyes->y), self::precision($eyes->z));
		$dx = max(0.0, $bounds->minX, -$bounds->maxX);
		$dy = max(0.0, $bounds->minY, -$bounds->maxY);
		$dz = max(0.0, $bounds->minZ, -$bounds->maxZ);
		$distance = sqrt($dx * $dx + $dy * $dy + $dz * $dz);

		//a touch attack need not follow the crosshair. a missed ray alone isn't evidence of reach
		if(!$recovering && $this->input->usesCrosshair() && $this->previous->yaw === $this->input->yaw &&
			$this->previous->pitch === $this->input->pitch && $last->equals($input) &&
			$origin->distanceSquared($input) < 0.000001 && $eyes->distanceSquared($input) < 0.000001){
			$distance = self::rayDistance($bounds, $player->getDirectionVector()) ?? $distance;
		}
		if(!is_finite($distance)){
			return false;
		}
		if($distance <= $this->limit){
			//distinguish a hit that only fits a historical position from a hit in the confirmed box
			$confirmed = $queue->getConfirmed()->getActorPosition($id);
			if($confirmed === null || !self::inRange($confirmed, $eyes, $width, $height, $offset, $this->limit)){
				return false;
			}
		}elseif($this->windowNs < self::DISPLAY_WINDOW_NS){
			//test individual samples so positions from different ticks can't form a larger hitbox
			foreach($queue->getPreviousPositions($id, $nowNs, $this->windowNs, self::DISPLAY_WINDOW_NS) as $position){
				if(self::inRange($position, $eyes, $width, $height, $offset, $this->limit) ||
					self::inRange($position, $input, $width, $height, $offset, $this->limit) ||
					self::inRange($position, $last, $width, $height, $offset, $this->limit) ||
					self::inRange($position, $origin, $width, $height, $offset, $this->limit)){
					++$this->delayed;
					return false;
				}
			}
		}
		--$this->uncertain;
		++$this->measured;
		$this->distance = $distance;
		$this->rttNs = $latency->getRttNs($nowNs) ?? 0;
		return $distance > $this->limit;
	}

	private static function inRange(Vector3 $position, Vector3 $eyes, float $width, float $height, float $offset, float $limit) : bool{
		$x = max(0.0, abs($position->x - $eyes->x) - $width - self::precision($eyes->x));
		$y = $position->y - $offset - $eyes->y;
		$y = max(0.0, max($y, -$y - $height) - self::precision($eyes->y));
		$z = max(0.0, abs($position->z - $eyes->z) - $width - self::precision($eyes->z));
		return $x * $x + $y * $y + $z * $z <= $limit * $limit;
	}

	private static function precision(float $coordinate) : float{
		return (abs($coordinate) + 16.0) / 8_388_608.0;
	}

	private static function rayDistance(AxisAlignedBB $box, Vector3 $direction) : ?float{
		$near = 0.0;
		$far = INF;
		foreach([[$direction->x, $box->minX, $box->maxX], [$direction->y, $box->minY, $box->maxY], [$direction->z, $box->minZ, $box->maxZ]] as [$axis, $low, $high]){
			if(abs($axis) < 1.0e-10){
				if($low > 0.0 || $high < 0.0){
					return null;
				}
				continue;
			}
			$a = $low / $axis;
			$b = $high / $axis;
			$near = max($near, min($a, $b));
			$far = min($far, max($a, $b));
			if($near > $far){
				return null;
			}
		}
		return $near;
	}

	public function getMeasurement() : string{
		$input = match($this->input?->mode){
			InputMode::MOUSE_KEYBOARD => "mouse",
			InputMode::GAME_PAD => "pad",
			InputMode::TOUCHSCREEN => $this->input->usesCrosshair() ? "touch aim" : "touch",
			default => "unknown"
		};
		return $this->distance === null ? "unknown" : sprintf("%.6f / %.1f | %s | %.0f ms RTT | %.0f ms history",
			$this->distance, $this->limit, $input, $this->rttNs / 1_000_000, $this->windowNs / 1_000_000);
	}

	public function getReport() : string{
		$measurement = $this->distance === null ? sprintf("unknown (%.0f ms history)", $this->windowNs / 1_000_000) : $this->getMeasurement();
		return sprintf("%s, %d measured, %d uncertain, %d delayed", $measurement, $this->measured, $this->uncertain, $this->delayed);
	}
}
