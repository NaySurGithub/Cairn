<?php

declare(strict_types=1);

namespace cairn\check\combat;

use cairn\core\combat\AimResponse;
use cairn\core\combat\Angle;
use cairn\core\combat\HorizontalTracking;
use cairn\core\combat\RotationGcd;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Actor;
use cairn\core\state\Input;
use pocketmine\math\Vector3;
use function abs;
use function atan2;
use function deg2rad;
use function is_finite;
use function max;
use function rad2deg;
use function sprintf;
use function sqrt;
use function tan;

final class AimAssistCheck{
	public const NAME = "aim-assist";

	private const MAX_INPUT_AGE_NS = 150_000_000;
	private const MAX_ATTACK_GAP_NS = 3_000_000_000;
	private const GAMEPAD_PITCH_SCALE = 0.7;

	private RotationGcd $gcd;
	private ?AimResponse $response = null;
	private HorizontalTracking $horizontal;
	private HorizontalTracking $centre;
	private string $measurement = "";
	private int $confirmedHits = 0;
	private int $trackingAlerts = 0;
	private ?int $mode = null;
	private int $tick = 0;
	private int $inputNs = 0;
	private ?int $clientTick = null;
	private float $yaw = 0.0;
	private float $pitch = 0.0;
	private float $x = 0.0;
	private float $y = 0.0;
	private float $z = 0.0;
	private float $turnSquared = 0.0;
	private bool $stopped = false;
	private ?int $irregularTick = null;
	private ?int $lastIrregularHit = null;
	private bool $pendingHit = false;
	private int $offGridTurns = 0;
	private int $matchedHits = 0;
	private int $attacks = 0;
	private ?int $attackTick = null;
	private int $attackNs = 0;
	private int $irregularHits = 0;
	private ?int $targetId = null;
	private float $targetX = 0.0;
	private float $targetZ = 0.0;
	private float $targetYaw = 0.0;
	private float $targetPitch = 0.0;
	private float $targetHeight = 0.0;
	private float $previousYaw = 0.0;
	private float $previousPitch = 0.0;
	private bool $yawCorrected = false;
	private bool $pitchCorrected = false;
	private int $centredHits = 0;
	private int $preciseStops = 0;

	public function __construct(){
		$this->gcd = new RotationGcd();
		$this->horizontal = new HorizontalTracking();
		$this->centre = new HorizontalTracking();
	}

	public function reset() : void{
		$this->mode = null;
		$this->gcd->reset();
		$this->pendingHit = false;
		$this->attackTick = $this->irregularTick = $this->lastIrregularHit = null;
		$this->turnSquared = 0.0;
		$this->stopped = false;
		$this->irregularHits = 0;
		$this->resetTracking();
	}

	public function getReport() : string{
		$mode = match($this->mode){
			Input::MODE_MOUSE_KEYBOARD => "mouse",
			Input::MODE_GAME_PAD => "gamepad",
			Input::MODE_TOUCHSCREEN => "touch",
			default => "unknown"
		};
		$step = $this->gcd->getStep();
		$grid = $step === null ? "learning" : sprintf("%.5f deg", $step);
		if($this->gcd->isRecalibrating()){
			$grid .= " (rechecking)";
		}
		return sprintf("%s, step %s, %d off-grid hits, %d centred, %d stops",
			$mode, $grid, $this->irregularHits, $this->centredHits, $this->preciseStops);
	}

	public function getMeasurement() : string{
		return $this->measurement;
	}

	public function getTrackingReport() : string{
		return sprintf("%d off-grid turns, %d/%d matched, %d confirmed, %d horizontal, %d axis, %d alerts",
			$this->offGridTurns, $this->matchedHits, $this->attacks, $this->confirmedHits, $this->horizontal->getHits(), $this->centre->getHits(), $this->trackingAlerts);
	}

	public function takePreview() : ?string{
		return $this->response?->takePreview();
	}

	public function takeResponseTrace() : string{
		return $this->response?->takeTrace() ?? "";
	}

	public function getResponseReport() : string{
		return $this->response?->getReport() ?? "waiting for confirmed target";
	}

	private function resetTracking(bool $engagementEnded = false) : void{
		$this->response?->reset($engagementEnded ? "engagement ended" : "tracking reset", $engagementEnded);
		$this->clearTarget();
		$this->horizontal->reset();
		$this->centre->reset();
	}

	private function clearTarget() : void{
		$this->targetId = null;
		$this->centredHits = $this->preciseStops = 0;
	}

	public function recordInput(int $tick, int $mode, float $yaw, float $pitch, Vector3 $position, int $nowNs, ?LatencyTracker $latency = null, ?int $clientTick = null) : void{
		$turned = $yaw !== $this->yaw || $pitch !== $this->pitch;
		if(!is_finite($yaw) || !is_finite($pitch) || abs($pitch) >= 89.9 ||
			!is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z)){
			$this->reset();
			return;
		}
		$continuous = $this->mode === $mode && $tick === $this->tick + 1 && $nowNs - $this->inputNs <= 500_000_000;
		if(!$continuous){
			$this->reset();
			$this->mode = $mode;
		}elseif(!$turned){
			$this->stopped = $this->turnSquared >= 9.0;
			$this->turnSquared = 0.0;
			if($this->pendingHit && !$this->gcd->isRecalibrating()){
				$this->pendingHit = false;
			}
		}else{
			$dx = Angle::distance($yaw, $this->yaw);
			$dy = abs($pitch - $this->pitch);
			if($mode === Input::MODE_GAME_PAD){
				$dy /= self::GAMEPAD_PITCH_SCALE;
			}
			$turn = $dx * $dx + $dy * $dy;
			$this->stopped = $this->turnSquared >= 9.0 && $turn <= 0.0025;
			$this->turnSquared = $turn;
			if($dx > 30.0 || $dy > 30.0){
				$this->irregularTick = null;
			}else{
				$step = $this->gcd->getStep();
				$irregular = $this->gcd->record($dx, $dy, $mode === Input::MODE_MOUSE_KEYBOARD);
				if($this->pendingHit && !$this->gcd->isRecalibrating()){
					$this->pendingHit = false;
				}
				if($step !== $this->gcd->getStep()){
					$this->irregularHits = 0;
					$this->lastIrregularHit = $this->irregularTick = null;
				}elseif($irregular){
					++$this->offGridTurns;
					$this->irregularTick = $tick;
				}
			}
		}
		if($clientTick !== null && $this->clientTick !== null && $clientTick !== $this->clientTick + 1){
			$this->response?->reset("client tick gap");
		}
		$this->clientTick = $clientTick;
		if($latency !== null){
			$this->response?->input($tick, $yaw, $pitch - $this->pitch, $position, $nowNs, $latency);
		}
		if($this->targetId !== null){
			//a steady turn can stay centred without any adjustment between attacks
			$this->yawCorrected = $this->yawCorrected || Angle::distance($yaw, 2 * $this->yaw - $this->previousYaw) > 0.001;
			$this->pitchCorrected = $this->pitchCorrected || abs($pitch - 2 * $this->pitch + $this->previousPitch) > 0.001;
		}
		$this->previousYaw = $continuous ? $this->yaw : $yaw;
		$this->previousPitch = $continuous ? $this->pitch : $pitch;
		$this->tick = $tick;
		$this->inputNs = $nowNs;
		$this->yaw = $yaw;
		$this->pitch = $pitch;
		$this->x = $position->x;
		$this->y = $position->y;
		$this->z = $position->z;
	}

	public function recordAttack(Actor $target, ?Vector3 $position, int $nowNs) : bool{
		if($this->mode === null || $this->attackTick === $this->tick || $nowNs - $this->inputNs > self::MAX_INPUT_AGE_NS){
			return false;
		}
		if($nowNs - $this->attackNs > self::MAX_ATTACK_GAP_NS || ($this->attackTick !== null && $this->tick - $this->attackTick > 60)){
			$this->irregularHits = 0;
			$this->resetTracking(true);
		}
		$this->attackNs = $nowNs;
		$this->attackTick = $this->tick;
		++$this->attacks;
		if($this->lastIrregularHit !== null && $this->tick - $this->lastIrregularHit > 60){
			$this->irregularHits = 0;
		}
		$matched = $this->irregularTick !== null && $this->tick - $this->irregularTick <= 5;
		//don't let one unconfirmed sensitivity change account for multiple hits
		$gridViolation = $matched && !$this->pendingHit && $this->irregularHits >= 3;
		if($matched){
			$this->pendingHit = $this->gcd->isRecalibrating();
			++$this->matchedHits;
			++$this->irregularHits;
			$this->lastIrregularHit = $this->tick;
		}elseif($this->turnSquared > 0.0){
			$this->irregularHits = max(0, $this->irregularHits - 1);
		}
		$this->irregularTick = null;

		$tracking = $axis = false;
		$response = null;
		if($position !== null && is_finite($position->y)){
			++$this->confirmedHits;
			$dx = $position->x - $this->x;
			$dz = $position->z - $this->z;
			$distanceSquared = $dx * $dx + $dz * $dz;
			if($distanceSquared >= 0.25 && $distanceSquared <= 64.0){
				$this->response ??= new AimResponse();
				$response = $this->response->attack($target->id, $this->tick, $this->yaw, $this->inputNs);
				$tracking = $this->horizontal->record($target->id, $target->size->getWidth(), $dx, $dz, $this->yaw, $this->pitch, $this->tick);
				$axis = $this->checkTarget($target, $position, $dx, $dz, $distanceSquared);
			}else{
				$this->resetTracking();
			}
		}else{
			$this->resetTracking();
		}
		if($response !== null || $tracking || $axis || $gridViolation || $this->centredHits >= 5 || $this->preciseStops >= 4){
			++$this->trackingAlerts;
			$this->measurement = $response ?? match(true){
				$axis => "7 horizontal centre corrections",
				$tracking => "5 hitbox edge corrections",
				$gridViolation => $this->irregularHits . " off-grid hits",
				$this->centredHits >= 5 => "5 fixed-height corrections",
				default => "4 precise stops"
			};
			$this->irregularHits = 0;
			$this->resetTracking();
			if($response !== null){
				$this->response->attack($target->id, $this->tick, $this->yaw, $this->inputNs);
			}
			return true;
		}
		return false;
	}

	private function checkTarget(Actor $target, Vector3 $position, float $dx, float $dz, float $distanceSquared) : bool{
		$yaw = rad2deg(atan2(-$dx, $dz));
		$error = Angle::distance($this->yaw, $yaw);
		if($error > 0.2){
			$this->clearTarget();
			$this->centre->reset();
			return false;
		}

		//compare the height where the view ray crosses the target's vertical axis
		$feet = $position->y - $target->networkOffset;
		$height = $this->y - tan(deg2rad($this->pitch)) * sqrt($distanceSquared) - $feet;
		if($height < 0.0 || $height > $target->size->getHeight()){
			$this->clearTarget();
			$this->centre->reset();
			return false;
		}
		if($this->targetId !== $target->id || abs($this->targetHeight - $height) > 0.025){
			$this->clearTarget();
		}elseif(($this->targetX - $dx) ** 2 + ($this->targetZ - $dz) ** 2 >= 0.01){
			$lateral = Angle::distance($yaw, $this->targetYaw) >= 1.5;
			//knockback directly away from the player may only change the pitch
			$vertical = abs($this->pitch - $this->targetPitch) >= 0.15 && abs($this->targetHeight - $height) <= 0.001;
			if($lateral || $vertical){
				$corrected = $lateral ? $this->yawCorrected : $this->pitchCorrected;
				$this->centredHits = $corrected && $error <= 0.06 ? $this->centredHits + 1 : 0;
			}
			if($lateral && $this->mode === Input::MODE_GAME_PAD){
				$this->preciseStops = $this->stopped ? $this->preciseStops + 1 : 0;
			}
		}
		$this->yawCorrected = $this->pitchCorrected = false;
		$this->targetId = $target->id;
		$this->targetX = $dx;
		$this->targetZ = $dz;
		$this->targetHeight = $height;
		$this->targetYaw = $yaw;
		$this->targetPitch = $this->pitch;

		//a horizontal correction can follow the centre while the player aims up or down independently
		return $this->centre->recordBearing($target->id, $dx, $dz, $this->yaw, null, $this->tick, $yaw, 0.08, 7);
	}
}
