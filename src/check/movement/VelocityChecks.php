<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\movement\MovementTerrain;
use cairn\movement\velocity\VelocityMeasurement;
use cairn\movement\velocity\VelocitySample;
use cairn\network\LatencyTracker;
use cairn\network\TransactionQueue;
use cairn\state\Attribute;
use cairn\state\EffectIds;
use cairn\state\Input;
use cairn\state\PlayerView;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\Vector3;
use function abs;
use function array_key_first;
use function count;
use function is_finite;
use function max;
use function sprintf;
use function sqrt;

final class VelocityChecks{
	private const HISTORY = 96;
	private const AFTER_ACK = 5;

	private ?VelocityAxisCheck $horizontal;
	private ?VelocityAxisCheck $vertical;
	private ?int $hitNs = null;
	private int $hitSequence = 0;
	private int $motionSentNs = 0;
	/** @var array<int, array{Vector3, int}> send time => [motion, input sequence] */
	private array $pending = [];
	/** @var array<int, VelocitySample> */
	private array $samples = [];
	private ?Vector3 $motion = null;
	private int $start = 0;
	private int $processed = 0;
	private int $ack = 0;
	private int $lastAck = 0;
	private int $lastInputNs = 0;
	private int $lastSequence = 0;
	private ?Position $from = null;
	private ?Vector3 $reported = null;
	private ?Vector3 $previousReported = null;
	private bool $grounded = false;
	private bool $steering = false;
	private bool $jumping = false;
	private int $uncertain = 0;
	private ?VelocityMeasurement $lastMeasurement = null;

	public function __construct(bool $horizontal, bool $vertical){
		$this->horizontal = $horizontal ? new VelocityAxisCheck() : null;
		$this->vertical = $vertical ? new VelocityAxisCheck() : null;
	}

	public function expectHit(int $sequence, int $nowNs) : void{
		$this->hitSequence = $sequence;
		$this->hitNs = $nowNs;
	}

	public function isTracking() : bool{
		return $this->motion !== null || $this->pending !== [];
	}

	public function discard() : void{
		$this->uncertain += count($this->pending) + (int) ($this->motion !== null);
		$this->pending = $this->samples = [];
		$this->motion = $this->reported = $this->previousReported = $this->from = null;
		$this->hitNs = null;
	}

	public function sent(Vector3 $motion, int $sequence, int $nowNs) : void{
		//only the packet sent to the victim tells us the final impulse after resistance and plugins
		$lengthSquared = $motion->lengthSquared();
		if($this->hitNs === null || $this->hitSequence !== $sequence || $nowNs - $this->hitNs > 100_000_000 ||
			!is_finite($lengthSquared) || $lengthSquared > 9.0 || $lengthSquared < 0.0001 ||
			count($this->pending) >= 16){
			$this->discard();
			return;
		}
		$this->hitNs = null;
		$this->pending[$nowNs] = [$motion, $sequence];
	}

	public function acknowledge(LatencyTracker $latency, int $sequence) : void{
		if($this->pending === []){
			return;
		}
		$state = $latency->getTransactions()->getConfirmed();
		$sent = $state->getMotionSentNs();
		if($sent === null || $sent <= $this->lastAck){
			return;
		}
		$this->lastAck = $sent;
		while(($time = array_key_first($this->pending)) !== null && $time <= $sent){
			[$motion, $start] = $this->pending[$time];
			unset($this->pending[$time]);
			if(!$state->hasMotion($motion)){
				++$this->uncertain;
				continue;
			}
			if($this->motion !== null || $sequence - $start >= self::HISTORY - self::AFTER_ACK){
				$this->uncertain += 1 + (int) ($this->motion !== null);
				$this->motion = null;
				continue;
			}
			$this->motion = $motion;
			$this->motionSentNs = $time;
			//do not reuse a launch already attributed to another hit in a combo
			$this->start = max($start, $this->processed);
			$this->ack = $sequence;
		}
		if(!$this->isTracking()){
			$this->discard();
		}
	}

	/** @return array<string, string> */
	public function recordInput(PlayerView $player, Input $packet, LatencyTracker $latency, int $sequence, int $nowNs) : array{
		$oldest = array_key_first($this->pending);
		if(($oldest !== null && $nowNs - $oldest >= LatencyTracker::TIMEOUT_NS) ||
			!$player->isAlive() || $player->isCreative() || $player->isFlying() || $player->getAllowFlight() ||
			$player->isGliding() || $player->isSwimming() || $player->isRiding() || $player->isSleeping() ||
			!$player->hasGravity() || !$player->hasBlockCollision()){
			$this->discard();
			return [];
		}
		$feet = $player->getPosition();
		$from = $this->from;
		if($from !== null && $this->reported !== null){
			$elapsed = $nowNs - $this->lastInputNs;
			$dx = $feet->x - $from->x;
			$dy = $feet->y - $from->y;
			$dz = $feet->z - $from->z;
			//the preceding input must actually have been accepted by the server
			if($sequence !== $this->lastSequence + 1 || $from->world !== $feet->world ||
				($elapsed > 250_000_000 && $elapsed > 250_000_000 + $latency->getJitterAllowanceNs($nowNs)) ||
				$dx * $dx + $dy * $dy + $dz * $dz > 16.0 ||
				$player->getOffsetPosition($feet)->distanceSquared($this->reported) > 0.0001){
				$this->discard();
				return [];
			}
			//NOTE: retain sub-millimetre motion only when both inputs agree with the rounded server positions
			$previous = $this->previousReported;
			$raw = false;
			if($previous !== null){
				$rx = $this->reported->x - $previous->x;
				$ry = $this->reported->y - $previous->y;
				$rz = $this->reported->z - $previous->z;
				$raw = max(abs($rx - $dx), abs($ry - $dy), abs($rz - $dz)) <= 0.000101;
				if($raw){
					$dx = $rx;
					$dy = $ry;
					$dz = $rz;
				}
			}
			$this->samples[$this->lastSequence] = new VelocitySample($from, new Vector3($dx, $dy, $dz), $raw, $this->grounded, $this->steering, $this->jumping);
			unset($this->samples[$this->lastSequence - self::HISTORY]);
		}
		$this->from = $feet;
		$this->lastSequence = $sequence;
		$this->lastInputNs = $nowNs;
		$this->previousReported = $this->reported;
		$this->reported = $packet->position;
		$this->grounded = $player->isOnGround();
		$this->steering = $packet->steering;
		$this->jumping = $packet->jumping;
		if($this->motion === null || $sequence <= $this->ack + self::AFTER_ACK){
			return [];
		}

		$result = $this->measure($player, $feet, $this->motion, $latency, $nowNs);
		$this->processed = $sequence - 1;
		$this->motion = null;
		if($this->pending === []){
			$this->discard();
		}
		return $result;
	}

	/** @return array<string, string> */
	private function measure(PlayerView $player, Position $feet, Vector3 $motion, LatencyTracker $latency, int $nowNs) : array{
		++$this->uncertain;
		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$effectNs = $state->hasEffects() ? $nowNs - ($latency->getRttNs($nowNs) ?? 0) - $latency->getJitterAllowanceNs($nowNs) : $nowNs;
		if(!$state->hasMotion($motion) || !$feet->isValid() ||
			$state->getEffectAmplifier(EffectIds::LEVITATION, $effectNs) !== null ||
			$state->getEffectAmplifier(EffectIds::SLOW_FALLING, $effectNs) !== null){
			return [];
		}
		$horizontal = sqrt($motion->x ** 2 + $motion->z ** 2);
		$index = $this->findResponse($motion, $horizontal, $player->getJumpVelocity());
		if($index === null){
			return [];
		}
		$sample = $this->samples[$index];
		$from = $sample->from;
		$size = $player->getSize();
		if(!$sample->isClear($motion, $size, $queue, $nowNs) ||
			MovementTerrain::inspect($this->samples[$index + 1]->from, $size) !== MovementTerrain::NORMAL){
			return [];
		}
		--$this->uncertain;
		$result = [];
		//NOTE: positions are network floats, then the server rounds feet to four decimal places
		$xzError = ($sample->raw ? 0.000002 : 0.00016) + max(abs($from->x), abs($from->z)) / 4_194_304.0;
		$yError = ($sample->raw ? 0.000002 : 0.00011) + (abs($from->y) + 2.0) / 4_194_304.0;
		$control = 0.0;
		if($sample->steering || ($this->samples[$index - 1]->steering ?? false)){
			$level = ($state->getEffectAmplifier(EffectIds::SPEED, $effectNs) ?? -1) + 1;
			$speed = max($player->getMovementSpeed(), $state->getAttribute(Attribute::MOVEMENT_SPEED) ?? 0.0, 0.13 * (1.0 + 0.2 * $level));
			$control = $sample->grounded ? $speed + 0.005 : max(0.03, $speed * 0.2);
		}
		$travel = [$sample->horizontal()];
		for($i = 1; $i <= self::AFTER_ACK && isset($this->samples[$index + $i]); ++$i){
			$travel[] = $this->samples[$index + $i]->horizontal();
		}
		if($this->horizontal !== null && $horizontal > $xzError + 0.01){
			if($this->horizontal->record($horizontal, $travel[0], $xzError + $control, $nowNs)){
				$result[VelocityAxisCheck::HORIZONTAL] = $this->horizontal->getMeasurement();
			}elseif($control === 0.0 && abs($travel[0] - $horizontal) <= $xzError && abs($sample->delta->y - $motion->y) <= $yError){
				$stop = $this->findHorizontalStop($index, $travel, $xzError, $size, $queue, $nowNs);
				if($stop !== null){
					$result[VelocityAxisCheck::HORIZONTAL] = sprintf("XZ %.4f to %.4f at tick +%d", $travel[$stop - 1], $travel[$stop], $stop);
				}
			}
		}
		if($this->vertical !== null && $motion->y > $yError + 0.01 &&
			$this->vertical->record($motion->y, $sample->delta->y, $yError, $nowNs)){
			$result[VelocityAxisCheck::VERTICAL] = $this->vertical->getMeasurement();
		}
		$this->lastMeasurement = new VelocityMeasurement($this->motionSentNs, $travel, $sample->delta->y, $result);
		return $result;
	}

	public function getLastMeasurement() : ?VelocityMeasurement{
		return $this->lastMeasurement;
	}

	/** @param list<float> $travel */
	private function findHorizontalStop(int $index, array $travel, float $error, Size $size, TransactionQueue $queue, int $nowNs) : ?int{
		$previous = $this->samples[$index];
		if($previous->jumping || $previous->delta->y < 0.1 || $error > 0.005){
			return null;
		}
		//require two stationary inputs while the vertical arc continues uninterrupted
		for($i = 1; isset($travel[$i + 1]); ++$i){
			$step = $this->samples[$index + $i];
			$dy = ($previous->delta->y - 0.08) * 0.98;
			if($step->grounded || $step->steering || $step->jumping || $dy <= 0.0 ||
				abs($step->delta->y - $dy) > 0.01 || $travel[$i - 1] < 0.1){
				return null;
			}
			if($travel[$i] <= $error && $travel[$i + 1] <= $error){
				$next = $this->samples[$index + $i + 1];
				if($next->grounded || $next->steering || $next->jumping ||
					abs($next->delta->y - ($dy - 0.08) * 0.98) > 0.01){
					return null;
				}
				//include the space the player would have crossed without ground friction
				$path = new Vector3($previous->delta->x * 0.91, $dy, $previous->delta->z * 0.91);
				return $step->isClear($path, $size, $queue, $nowNs) && MovementTerrain::inspect($next->from, $size) === MovementTerrain::NORMAL ? $i : null;
			}
			$previous = $step;
		}
		return null;
	}

	private function findResponse(Vector3 $motion, float $horizontal, float $jump) : ?int{
		//the covering probe can be sent a few inputs after the motion
		$first = max($this->start + 1, $this->ack - 6);
		//a late reply can put the entire launch before the usual window
		for($i = $this->start + 1; $i < $first; ++$i){
			$early = $this->samples[$i] ?? null;
			if($early !== null && $early->delta->y > 0.0 && abs($early->delta->y - $motion->y) < 0.002){
				return null;
			}
		}
		$end = $this->ack + self::AFTER_ACK - 1;
		$launch = null;
		$best = null;
		$error = INF;
		$peak = 0.0;
		$peakIndex = null;
		for($i = $first; $i <= $end; ++$i){
			$step = $this->samples[$i] ?? null;
			$next = $this->samples[$i + 1] ?? null;
			if($step === null || $next === null){
				return null;
			}
			$dy = $step->delta->y;
			$previous = $this->samples[$i - 1] ?? null;
			if($step->grounded && ($step->jumping || abs($dy - $jump) < 0.002)){
				return null;
			}
			if($dy > 0.005 && ($previous === null || $dy > ($previous->delta->y - 0.08) * 0.98 + 0.01)){
				if(abs($next->delta->y - ($dy - 0.08) * 0.98) > 0.01 || $launch !== null){
					return null;
				}
				$launch = $i;
			}
			//a launch takes priority over every horizontal candidate
			if($launch !== null){
				continue;
			}
			$speed = $step->horizontal();
			if($speed > $peak){
				$peak = $speed;
				$peakIndex = $i;
			}
			$distance = abs($speed - $horizontal) + abs($dy - $motion->y);
			if($distance < $error){
				$error = $distance;
				$best = $i;
			}
		}
		if($launch !== null){
			return $launch;
		}
		//no new vertical arc. do not count a launch clipped by the end of the window as missing
		if($this->samples[$end + 1]->delta->y > 0.005){
			return null;
		}
		if($peakIndex !== null && $peak > $horizontal && !$this->samples[$peakIndex]->steering &&
			($this->samples[$peakIndex - 1] ?? null)?->horizontal() === 0.0){
			return $peakIndex;
		}
		return $best;
	}

	public function getReport() : string{
		return sprintf("A %s, B %s, %d waiting, %d uncertain", $this->horizontal?->getReport() ?? "off",
			$this->vertical?->getReport() ?? "off", count($this->pending) + (int) ($this->motion !== null), $this->uncertain);
	}
}
