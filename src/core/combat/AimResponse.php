<?php

declare(strict_types=1);

namespace cairn\core\combat;

use cairn\core\network\LatencyTracker;
use pocketmine\math\Vector3;
use function abs;
use function array_slice;
use function atan2;
use function count;
use function intdiv;
use function max;
use function min;
use function rad2deg;
use function round;
use function sprintf;
use function sqrt;

final class AimResponse{
	//Damage immunity alone can separate two observed hits by ten ticks.
	private const MAX_ATTACK_GAP = 16;
	private const HALF_WINDOW = 10;
	private const WINDOW = 2 * self::HALF_WINDOW;
	private const MAX_DELAY = 3;

	private ?int $target = null;
	private int $lastAttack = 0;
	private int $firstTick = 0;
	private int $lastMatch = 0;
	private bool $matchedWindow = false;
	private ?string $preview = null;
	private ?int $lastPreviewNs = null;
	private int $streak = 0;
	private int $skipped = 0;
	private int $lastEvaluated = 0;
	/** @var list<int> */
	private array $attacks = [];
	/** @var list<int> indices with a continuous lag history */
	private array $samples = [];
	/** @var list<int> */
	private array $ticks = [];
	/** @var list<int> */
	private array $arrivalNs = [];
	private int $lastNs = 0;
	private float $lastYaw = 0.0;
	private ?float $bearing = null;
	private float $eyeX = 0.0;
	private float $eyeZ = 0.0;
	/** @var list<float> */
	private array $strafe = [];
	private ?StrafeTracking $tracking = null;
	private ?AimSettling $settling = null;
	private int $steadyTicks = 0;
	private int $lastApproachNs = 0;
	private float $approachRate = 0.0;
	/** @var list<float> signed error before turning */
	private array $errors = [];
	/** @var list<float> */
	private array $turns = [];
	private ?float $previousGain = null;
	private int $previousDelay = 0;
	private float $previousMomentum = 0.0;
	private ?string $trace = null;
	private int $windows = 0;
	private string $lastFit = "learning";
	private string $status = "waiting";

	public function takePreview() : ?string{
		$preview = $this->preview;
		$this->preview = null;
		return $preview;
	}

	public function takeTrace() : string{
		$trace = $this->trace ?? "";
		$this->trace = "";
		return $trace;
	}

	public function reset(string $reason = "tracking reset", bool $keepMatches = false) : void{
		$this->status = $reason;
		$this->preview = null;
		if($this->trace !== null && $this->target !== null){
			$this->trace .= " [" . $reason . "]";
		}
		if(!$keepMatches){
			$this->tracking = null;
		}
		$this->settling = null;
		$this->approachRate = 0.0;
		$this->target = null;
		$this->bearing = null;
		$this->clearWindow();
		$this->previousGain = null;
	}

	private function clearWindow() : void{
		$this->steadyTicks = $this->streak = $this->lastEvaluated = 0;
		$this->samples = $this->ticks = $this->arrivalNs = $this->attacks = [];
		$this->errors = $this->turns = $this->strafe = [];
	}

	private function skip(string $reason) : void{
		++$this->skipped;
		$this->status = $reason;
		if($this->trace !== null && $this->target !== null){
			$this->trace .= " [" . $reason . "]";
		}
		$this->bearing = null;
		$this->steadyTicks = $this->streak = 0;
	}

	public function getReport() : string{
		return sprintf("%d/%d valid, %d skipped, %d windows, last: %s (%s)", min(self::WINDOW, count($this->samples)), self::WINDOW, $this->skipped, $this->windows, $this->lastFit, $this->status) . ($this->tracking !== null ? ", " . $this->tracking->getReport() : "");
	}

	public function attack(int $id, int $tick, float $yaw, int $nowNs) : ?string{
		if($this->target !== $id || $tick - $this->lastAttack > self::MAX_ATTACK_GAP){
			if($this->target !== null){
				$this->reset("target changed", true);
			}
			$this->target = $id;
			$this->firstTick = $tick;
			$this->lastYaw = $yaw;
			$this->lastNs = $nowNs;
		}
		$this->lastAttack = $tick;
		$this->attacks[] = $tick;
		if($this->previousGain !== null && $tick - $this->lastMatch > 60){
			$this->previousGain = null;
		}
		$count = count($this->samples);
		$this->preview = null;
		if($this->steadyTicks >= 10 && count($this->attacks) >= 3){
			$approach = $this->horizontalApproach($nowNs);
			if($approach !== null){
				return $approach;
			}
		}
		$settled = $this->settling?->attack($nowNs);
		if($settled !== null){
			if($settled[0]){
				return $settled[1];
			}
			$this->preview = $settled[1];
			$this->lastPreviewNs = $nowNs;
		}
		if($this->previousGain === null && $this->streak >= 4 && count($this->attacks) >= 2 &&
			($this->lastPreviewNs === null || $nowNs - $this->lastPreviewNs >= 1_000_000_000)){
			$this->preview = $this->earlyResponse();
			if($this->preview !== null){
				$this->lastPreviewNs = $nowNs;
			}
		}
		if($count < self::WINDOW || $count - $this->lastEvaluated < 4){
			return null;
		}
		$this->lastEvaluated = $count;
		//a rejected window slides forward. matched windows must never share inputs
		$indices = array_slice($this->samples, -self::WINDOW);
		$this->matchedWindow = false;
		$result = $this->evaluate($indices);
		if($this->matchedWindow){
			if($result === null){
				$this->preview = "first match, " . $this->lastFit;
				$this->lastPreviewNs = $nowNs;
			}
			$this->lastMatch = $tick;
		}
		if($this->previousGain !== null){
			//keep the reference but don't mix a quiet window with the next attempt
			$this->firstTick = $tick;
			$this->clearWindow();
			$this->attacks[] = $tick;
		}
		return $result;
	}

	public function input(int $tick, float $yaw, float $pitchDelta, Vector3 $eye, int $nowNs, LatencyTracker $latency) : void{
		if($this->target === null){
			return;
		}
		$elapsed = $nowNs - $this->lastNs;
		$lastYaw = $this->lastYaw;
		$this->lastYaw = $yaw;
		$this->lastNs = $nowNs;
		if($tick - $this->lastAttack > self::MAX_ATTACK_GAP || $elapsed < 0 || $elapsed > 250_000_000){
			$this->reset("long gap", $elapsed >= 0 && $elapsed <= 250_000_000);
			return;
		}
		if($tick - $this->firstTick >= 80){
			$this->clearWindow();
			$this->firstTick = $tick;
		}
		$sent = $latency->getLastConfirmedSendNs($nowNs);
		if($sent === null || $nowNs - $sent > 850_000_000 || $latency->getRttNs($nowNs) > 300_000_000 || $latency->getJitterNs($nowNs) > 80_000_000){
			$this->reset("uncertain ACK");
			return;
		}
		$queue = $latency->getTransactions();
		$point = $queue->getConfirmed()->getActorPosition($this->target);
		$latest = $queue->getSentActor($this->target);
		if($point === null || $latest === null){
			$this->reset("missing actor");
			return;
		}
		$x = $point->x - $eye->x;
		$z = $point->z - $eye->z;
		$distance = $x * $x + $z * $z;
		$bearing = rad2deg(atan2(-$x, $z));
		$error = self::wrap($bearing - $lastYaw);
		$turn = self::wrap($yaw - $lastYaw);
		if(!($distance >= 0.25 && $distance <= 64.0) || abs($turn) > 60.0){
			$this->reset("out of range");
			return;
		}
		$pendingMovement = $latest->distanceSquared($point) > 0.0001;
		if($distance >= 1.0 && abs($error) <= 25.0 && abs($latest->y - $point->y) < 0.05){
			$this->settling ??= new AimSettling();
			$towards = abs($error - $turn) < abs($error);
			if($towards && $pendingMovement){
				//both endpoints must agree while a horizontal update is in flight
				$pending = self::wrap(rad2deg(atan2($eye->x - $latest->x, $latest->z - $eye->z)) - $lastYaw);
				$towards = abs($pending) <= 25.0 && abs($pending - $turn) < abs($pending);
			}
			$this->settling->record($turn, $pitchDelta, $towards, $nowNs);
		}else{
			$this->settling?->clear();
		}
		if(($elapsed < 10_000_000 || $elapsed > 120_000_000) && $pendingMovement){
			$this->skip("pending target movement");
			return;
		}
		if($distance < 1.0 || abs($error) > 25.0 || abs($turn) > 20.0 ||
			($this->bearing !== null && Angle::distance($bearing, $this->bearing) > 15.0)){
			$this->skip("large displacement");
			return;
		}
		if($this->trace !== null){
			$this->trace .= sprintf(" %d/%.4f/%.4f", $tick, $error, $turn);
		}
		//hold the target fixed at its current confirmed position for both viewpoints
		$strafe = $this->bearing === null ? 0.0 : self::wrap($bearing - rad2deg(atan2($this->eyeX - $point->x, $point->z - $this->eyeZ)));
		$this->eyeX = $eye->x;
		$this->eyeZ = $eye->z;
		$this->strafe[] = abs($strafe) <= 15.0 ? $strafe : 0.0;
		if(!$pendingMovement && abs($pitchDelta) <= 0.5 && abs($error) <= 12.0 &&
			$error * $turn >= -0.001 && abs($turn) <= abs($error) * 0.6){
			$this->steadyTicks = $this->bearing !== null && Angle::distance($bearing, $this->bearing) <= 0.03 ?
				$this->steadyTicks + 1 : 1;
		}else{
			$this->steadyTicks = 0;
		}
		$this->bearing = $bearing;
		//never compare an error before a skipped input with a turn after it
		if(++$this->streak > self::MAX_DELAY){
			$this->samples[] = count($this->turns);
		}
		$this->ticks[] = $tick;
		$this->arrivalNs[] = $nowNs;
		$this->errors[] = $error;
		$this->turns[] = $turn;
	}

	//at a steady bearing, compare proportional convergence with a constant turn
	private function horizontalApproach(int $nowNs) : ?string{
		$end = count($this->turns);
		$remaining = $this->errors[$end - 1] - $this->turns[$end - 1];
		$limit = min(16, $this->steadyTicks);
		for($n = 10; $n <= $limit; ++$n){
			$start = $end - $n;
			$initial = $this->errors[$start];
			if(abs($initial) < 2.5 || $remaining * $initial <= 0.0 || abs($remaining) > abs($initial) * 0.55 ||
				$this->attacks[count($this->attacks) - 3] < $this->ticks[$start] - 1 ||
				abs($this->lastNs - $this->arrivalNs[$start] - ($n - 1) * 50_000_000) > 120_000_000){
				continue;
			}
			$ratio = ($remaining / $initial) ** (1.0 / $n);
			if($ratio < 0.74 || $ratio > 0.97){
				continue;
			}
			$prediction = $initial;
			$linear = ($remaining - $initial) / $n;
			$residual = $baseline = 0.0;
			$moving = 0;
			for($i = $start; $i < $end; ++$i){
				$moving += (int) (abs($this->turns[$i]) > 0.01);
				$actual = $this->errors[$i] - $this->turns[$i];
				$prediction *= $ratio;
				$residual += ($actual - $prediction) ** 2;
				$baseline += ($actual - $initial - ($i - $start + 1) * $linear) ** 2;
			}
			if($moving < 5 || $residual > $n * 0.24 ** 2 || $residual >= 0.5 * $baseline){
				continue;
			}
			$rate = $initial > 0.0 ? 1.0 - $ratio : $ratio - 1.0;
			$confirmed = $this->approachRate * $rate < 0.0 && $nowNs - $this->lastApproachNs <= 5_000_000_000 &&
				abs($rate + $this->approachRate) <= 0.25 * abs($this->approachRate);
			$this->approachRate = $rate;
			$this->lastApproachNs = $nowNs;
			$this->steadyTicks = 0;
			$detail = sprintf("horizontal convergence, %d ticks, gain %.3f, RMS %.3f deg", $n, abs($rate), sqrt($residual / $n));
			if($confirmed){
				return $detail;
			}
			$this->preview = $detail;
			$this->lastPreviewNs = $nowNs;
			return null;
		}
		return null;
	}

	//estimate only a proportional response here. fitting an offset as well on
	//four turns would make almost any smooth correction look convincing
	private function earlyResponse() : ?string{
		$end = count($this->turns);
		$n = min(8, $this->streak);
		$start = $end - $n;
		$elapsed = $this->arrivalNs[$end - 1] - $this->arrivalNs[$start];
		if(abs($elapsed - ($n - 1) * 50_000_000) > 90_000_000){
			return null;
		}
		for($lag = 0; $lag <= 1 && $n - $lag >= 4; ++$lag){
			$first = $start + $lag;
			$split = $first + intdiv($n - $lag, 2);
			$xx = $xy = $travel = $change = 0.0;
			for($i = $first; $i < $end; ++$i){
				$v = $this->turns[$i];
				$travel += abs($v);
				if($i > $first){
					$change += ($v - $this->turns[$i - 1]) ** 2;
				}
				if($i < $split){
					$e = $this->errors[$i - $lag];
					$xx += $e * $e;
					$xy += $e * $v;
				}
			}
			if($xx < 4.0 || $travel < 6.0 || $change < 0.8){
				continue;
			}
			$gain = $xy / $xx;
			if($gain < 0.1 || $gain > 0.9){
				continue;
			}
			$train = $test = $baseline = 0.0;
			for($i = $first; $i < $end; ++$i){
				$error = $this->turns[$i] - $gain * $this->errors[$i - $lag];
				if($i < $split){
					$train += $error * $error;
				}else{
					$test += $error * $error;
					$baseline += ($this->turns[$i] - $this->turns[$i - 1]) ** 2;
				}
			}
			if($train <= ($split - $first) * 0.12 ** 2 && $test <= ($end - $split) * 0.12 ** 2 &&
				$baseline > 0.1 && $test <= $baseline * 0.1){
				return sprintf("%d turns, gain %.3f, lag %dt, prediction RMS %.3f deg", $n - $lag, $gain, $lag, sqrt($test / ($end - $split)));
			}
		}
		return null;
	}

	private static function wrap(float $angle) : float{
		return $angle - 360.0 * round($angle / 360.0);
	}

	/** @param list<int> $indices */
	private function evaluate(array $indices) : ?string{
		++$this->windows;
		$previous = $this->previousGain;
		$this->status = "sampled";
		//the transport can deliver several consecutive client ticks in one batch
		$first = $indices[0] - self::MAX_DELAY;
		$lastIndex = $indices[self::WINDOW - 1];
		$start = $this->ticks[$first];
		$duration = $this->arrivalNs[$lastIndex] - $this->arrivalNs[$first];
		if(abs($duration - ($this->ticks[$lastIndex] - $start) * 50_000_000) > 200_000_000){
			$this->lastFit = "irregular window timing";
			return null;
		}
		$attacks = 0;
		//Count the attack that established the target before the first sampled turn only once.
		foreach($this->attacks as $tick){
			if($tick < $start){
				$attacks = (int) ($start - $tick <= self::MAX_ATTACK_GAP);
			}else{
				++$attacks;
			}
		}
		$n = count($indices);
		$sum = $squares = $inertia = 0.0;
		$left = $right = $accelerating = $braking = 0;
		foreach($indices as $i){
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
		$oneWay = $left < 3 || $right < 3;
		if($attacks < 3 || $accelerating < 3 || $braking < 3 || $variance < $n * ($oneWay ? 1.0 : 0.36)){
			$this->lastFit = sprintf("%d hits, %d accel, %d brake, SD %.2f", $attacks, $accelerating, $braking, sqrt(max(0.0, $variance / $n)));
			return null;
		}

		//a quiet window cannot contradict the previous fit
		$this->previousGain = null;
		//fit turn = gain * error + bias. the bias allows an aim point away from the centre
		$best = $gain = 0.0;
		$delay = 0;
		for($lag = 0; $lag <= self::MAX_DELAY; ++$lag){
			$x = $xx = $xy = 0.0;
			foreach($indices as $i){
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
		$this->tracking ??= new StrafeTracking();
		$strafe = $this->tracking->evaluate(
			$indices, $this->ticks, $this->strafe, $this->errors, $this->turns, $this->lastNs,
			$gain, $delay, $best, sqrt($residual / $n)
		);
		if($strafe !== null){
			$this->status = "confirmed";
			return $strafe;
		}
		$momentum = 0.0;
		if($delay > 1 || $gain < 0.08 || $gain > 1.1 || $best < ($oneWay ? 0.99 : 0.97) || $residual > $n * 0.18 ** 2 || $residual > $inertia * 0.25){
			$model = $this->fitMomentum($indices);
			if($model === null){
				return null;
			}
			[$gain, $momentum, $delay] = $model;
		}
		$consistent = $previous !== null && $this->previousDelay === $delay && abs($this->previousMomentum - $momentum) <= 0.1 && abs($gain - $previous) <= $previous * 0.2;
		$this->status = $consistent ? "confirmed" : "first match";
		$this->matchedWindow = true;
		$this->previousGain = $gain;
		$this->previousDelay = $delay;
		$this->previousMomentum = $momentum;
		return $consistent ? "repeated aim response, " . $this->lastFit : null;
	}

	/**
	 * Fit turn = gain * error + momentum * previous turn + bias on ten inputs.
	 * The other ten must independently beat simply continuing the previous turn.
	 *
	 * @param list<int> $indices
	 * @return array{float, float, int}|null
	 */
	private function fitMomentum(array $indices) : ?array{
		$n = self::HALF_WINDOW;
		for($lag = 0; $lag <= 1; ++$lag){
			$x = $y = $z = $xx = $yy = $xy = $xz = $yz = 0.0;
			for($j = 0; $j < $n; ++$j){
				$i = $indices[$j];
				$a = $this->errors[$i - $lag];
				$b = $this->turns[$i - 1];
				$c = $this->turns[$i];
				$x += $a;
				$y += $b;
				$z += $c;
				$xx += $a * $a;
				$yy += $b * $b;
				$xy += $a * $b;
				$xz += $a * $c;
				$yz += $b * $c;
			}
			$xx -= $x * $x / $n;
			$yy -= $y * $y / $n;
			$xy -= $x * $y / $n;
			$xz -= $x * $z / $n;
			$yz -= $y * $z / $n;
			$det = $xx * $yy - $xy * $xy;
			if($xx < 1.0 || $yy < 1.0 || $det < 0.08 * $xx * $yy){
				continue;
			}
			$gain = ($xz * $yy - $yz * $xy) / $det;
			$momentum = ($yz * $xx - $xz * $xy) / $det;
			if($gain < 0.1 || $gain > 1.0 || $momentum < 0.15 || $momentum > 0.9){
				continue;
			}
			$bias = ($z - $gain * $x - $momentum * $y) / $n;
			$train = $test = $baseline = 0.0;
			foreach($indices as $j => $i){
				$last = $this->turns[$i - 1];
				$error = $this->turns[$i] - ($gain * $this->errors[$i - $lag] + $momentum * $last + $bias);
				if($j < $n){
					$train += $error * $error;
				}else{
					$test += $error * $error;
					$baseline += ($this->turns[$i] - $last) ** 2;
				}
			}
			if($train <= $n * 0.12 ** 2 && $test <= $n * 0.12 ** 2 && $baseline >= 1.0 && $test <= $baseline * 0.1){
				$this->lastFit = sprintf("gain %.3f, momentum %.3f, lag %d ticks, prediction RMS %.3f deg", $gain, $momentum, $lag, sqrt($test / $n));
				return [$gain, $momentum, $lag];
			}
		}
		return null;
	}
}
