<?php

declare(strict_types=1);

namespace cairn\core\combat;

use cairn\core\network\LatencyTracker;
use pocketmine\math\Vector3;
use function abs;
use function atan2;
use function count;
use function max;
use function rad2deg;
use function round;
use function sprintf;
use function sqrt;

final class AimResponse{
	private const WINDOW = 20;
	private const MAX_DELAY = 3;

	private ?int $target = null;
	private int $lastAttack = 0;
	private int $attacks = 0;
	private int $lastNs = 0;
	private float $lastYaw = 0.0;
	private ?float $bearing = null;
	/** @var list<float> signed error before turning */
	private array $errors = [];
	/** @var list<float> */
	private array $turns = [];
	private ?float $previousGain = null;
	private int $previousDelay = 0;
	private int $windows = 0;
	private string $lastFit = "learning";
	private string $status = "waiting";

	public function reset(string $reason = "tracking reset") : void{
		$this->status = $reason;
		$this->target = null;
		$this->bearing = null;
		$this->attacks = 0;
		$this->errors = $this->turns = [];
		$this->previousGain = null;
	}

	public function getReport() : string{
		return sprintf("%d inputs, %d windows, last: %s (%s)", count($this->turns), $this->windows, $this->lastFit, $this->status);
	}

	public function attack(int $id, int $tick, float $yaw, int $nowNs) : ?string{
		if($this->target !== $id || $tick - $this->lastAttack > 10){
			if($this->target !== null){
				$this->reset("target changed");
			}
			$this->target = $id;
			$this->lastYaw = $yaw;
			$this->lastNs = $nowNs;
		}
		$this->lastAttack = $tick;
		++$this->attacks;
		if(count($this->turns) < self::WINDOW + self::MAX_DELAY){
			return null;
		}
		$result = $this->evaluate();
		$this->attacks = 0;
		$this->errors = $this->turns = [];
		return $result;
	}

	public function input(int $tick, float $yaw, Vector3 $eye, int $nowNs, LatencyTracker $latency) : void{
		if($this->target === null){
			return;
		}
		$elapsed = $nowNs - $this->lastNs;
		$sent = $latency->getLastConfirmedSendNs($nowNs);
		if($tick - $this->lastAttack > 10 || $elapsed < 10_000_000 || $elapsed > 120_000_000){
			$this->reset($tick - $this->lastAttack > 10 ? "attack gap" : "input timing");
			return;
		}
		if($sent === null || $nowNs - $sent > 850_000_000 || $latency->getRttNs($nowNs) > 300_000_000 || $latency->getJitterNs($nowNs) > 80_000_000){
			$this->reset("uncertain ACK");
			return;
		}
		$queue = $latency->getTransactions();
		$point = $queue->getConfirmed()->getActorPosition($this->target);
		if($point === null || $queue->getSentActor($this->target) === null){
			$this->reset("missing actor");
			return;
		}
		$x = $point->x - $eye->x;
		$z = $point->z - $eye->z;
		$distance = $x * $x + $z * $z;
		$bearing = rad2deg(atan2(-$x, $z));
		$error = self::wrap($bearing - $this->lastYaw);
		$turn = self::wrap($yaw - $this->lastYaw);
		if(!($distance >= 1.0 && $distance <= 64.0) || abs($error) > 25.0 || abs($turn) > 20.0 ||
			($this->bearing !== null && Angle::distance($bearing, $this->bearing) > 15.0)){
			$this->reset("large displacement");
			return;
		}
		$this->bearing = $bearing;
		$this->lastYaw = $yaw;
		$this->lastNs = $nowNs;
		$this->errors[] = $error;
		$this->turns[] = $turn;
	}

	private static function wrap(float $angle) : float{
		return $angle - 360.0 * round($angle / 360.0);
	}

	private function evaluate() : ?string{
		++$this->windows;
		$previous = $this->previousGain;
		$this->previousGain = null;
		$this->status = "sampled";
		$this->lastFit = "insufficient variation";
		$end = count($this->turns);
		$n = $end - self::MAX_DELAY;
		$sum = $squares = $inertia = 0.0;
		$left = $right = $accelerating = $braking = 0;
		for($i = self::MAX_DELAY; $i < $end; ++$i){
			$v = $this->turns[$i];
			$last = $this->turns[$i - 1];
			$sum += $v;
			$squares += $v * $v;
			$inertia += ($v - $last) ** 2;
			$left += (int) ($v < -0.3);
			$right += (int) ($v > 0.3);
			$change = abs($v) - abs($last);
			$accelerating += (int) ($change > 0.2);
			$braking += (int) ($change < -0.2);
		}
		$variance = $squares - $sum * $sum / $n;
		if($this->attacks < 3 || $left < 3 || $right < 3 || $accelerating < 3 || $braking < 3 || $variance < $n * 0.36){
			return null;
		}

		//fit turn = gain * error + bias. the bias allows an aim point away from the centre
		$best = $gain = 0.0;
		$delay = 0;
		for($lag = 0; $lag <= self::MAX_DELAY; ++$lag){
			$x = $xx = $xy = 0.0;
			for($i = self::MAX_DELAY; $i < $end; ++$i){
				$error = $this->errors[$i - $lag];
				$x += $error;
				$xx += $error * $error;
				$xy += $error * $this->turns[$i];
			}
			$spread = $xx - $x * $x / $n;
			$covariance = $xy - $x * $sum / $n;
			if($spread < 0.01 || $covariance <= 0.0){
				continue;
			}
			$fit = $covariance ** 2 / ($spread * $variance);
			if($fit > $best){
				$best = $fit;
				$gain = $covariance / $spread;
				$delay = $lag;
			}
		}
		$residual = max(0.0, $variance * (1.0 - $best));
		$this->lastFit = sprintf("R2 %.3f, gain %.3f, lag %d ticks, RMS %.3f deg", $best, $gain, $delay, sqrt($residual / $n));
		if($delay > 1 || $gain < 0.08 || $gain > 1.1 || $best < 0.97 || $residual > $n * 0.18 ** 2 || $residual > $inertia * 0.25){
			return null;
		}
		$consistent = $previous !== null && $this->previousDelay === $delay && abs($gain - $previous) <= $previous * 0.2;
		$this->status = $consistent ? "confirmed" : "first match";
		$this->previousGain = $gain;
		$this->previousDelay = $delay;
		return $consistent ? "repeated aim response, " . $this->lastFit : null;
	}
}
