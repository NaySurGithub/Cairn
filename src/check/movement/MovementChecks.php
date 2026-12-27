<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\movement\MovementSetback;
use cairn\movement\MovementTerrain;
use cairn\network\LatencyTracker;
use cairn\state\Attribute;
use cairn\state\CorrectablePlayer;
use cairn\state\EffectIds;
use cairn\state\GameMode;
use cairn\state\PlayerView;
use cairn\state\Position;
use pocketmine\math\Vector3;
use function abs;
use function ceil;
use function max;
use function min;
use function sprintf;
use function sqrt;

final class MovementChecks{
	private MovementSetback $setback;
	private float $takeoffJump = 0.0;
	private bool $verticalActive = false;
	private float $lastFallDistance = 0.0;
	private ?SpeedCheck $speed;
	private ?FlyCheck $fly;
	private ?AirJumpCheck $airJump;
	private ?JesusCheck $jesus;
	private ?Position $last = null;
	private int $tick = 0;
	private int $inputNs = 0;
	private bool $grounded = false;
	private int $skipSpeed = 0;
	private int $skipFly = 0;
	private int $boostTicks = 0;
	private ?int $syncNs = null;
	private ?int $motionNs = null;
	private int $motionTicks = 0;
	private float $horizontalImpulse = 0.0;
	private int $verticalTicks = 0;
	private int $samples = 0;
	private int $gaps = 0;

	public function __construct(bool $speed, bool $fly, private bool $airJumpEnabled, bool $jesus = false){
		$this->setback = new MovementSetback();
		$this->jesus = $jesus ? new JesusCheck() : null;
		$this->speed = $speed ? new SpeedCheck() : null;
		$this->fly = $fly ? new FlyCheck() : null;
		//classify jumps even when only fly is enabled
		$this->airJump = $fly || $airJumpEnabled ? new AirJumpCheck() : null;
	}

	public function getSetback() : MovementSetback{
		return $this->setback;
	}

	public function correct(CorrectablePlayer $player, LatencyTracker $latency, string $check, int $nowNs) : bool{
		if(!$this->setback->apply($player, $latency, $check === AirJumpCheck::NAME, $nowNs)){
			return false;
		}
		//the position gate protects against stale input. a missing ACK must not suspend checks
		$this->discardInput();
		$this->syncNs = null;
		$this->skipSpeed = $this->skipFly = 4;
		return true;
	}

	private function resetVertical() : void{
		if(!$this->verticalActive){
			return;
		}
		$this->verticalActive = false;
		$this->setback->recordJump(null);
		$this->lastFallDistance = 0.0;
		$this->airJump?->reset();
		$this->fly?->reset();
	}

	public function discardInput() : void{
		$this->last = null;
		$this->jesus?->reset();
		$this->speed?->reset(true);
		$this->resetVertical();
	}

	public function reset() : void{
		$this->discardInput();
		$this->setback->reset();
		$this->takeoffJump = 0.0;
		$this->skipSpeed = $this->skipFly = $this->boostTicks = 0;
		$this->motionTicks = $this->verticalTicks = 0;
		$this->horizontalImpulse = 0.0;
		$this->syncNs = $this->motionNs = null;
	}

	public function synchronize(int $nowNs) : void{
		$this->last = null;
		$this->jesus?->reset();
		$this->speed?->reset();
		$this->resetVertical();
		$this->syncNs = $nowNs;
	}

	public function boost(int $nowNs, int $duration) : void{
		$this->synchronize($nowNs);
		$this->skipSpeed = $this->skipFly = $this->boostTicks = min(200, max(12, $duration + 12));
	}

	public function recordMotion(Vector3 $motion, int $nowNs) : void{
		$horizontal = sqrt($motion->x * $motion->x + $motion->z * $motion->z);
		if($horizontal === 0.0 && $motion->y === 0.0){
			return;
		}
		$this->jesus?->reset();
		$this->horizontalImpulse = max($this->horizontalImpulse, $horizontal);
		$this->motionNs = $nowNs;
		$this->motionTicks = 16;
		if($motion->y !== 0.0){
			$this->resetVertical();
		}
		if($motion->y > 0.0){
			$this->verticalTicks = max($this->verticalTicks, min(80, 8 + (int) ceil($motion->y / 0.08)));
		}
		$this->speed?->reset();
	}

	private static function waiting(int $sentNs, LatencyTracker $latency, int $nowNs) : bool{
		$confirmed = $latency->getLastConfirmedSendNs($nowNs);
		return ($confirmed === null || $confirmed <= $sentNs) && $nowNs - $sentNs < LatencyTracker::TIMEOUT_NS;
	}

	/** @return SpeedCheck::NAME|FlyCheck::NAME|AirJumpCheck::NAME|JesusCheck::NAME|null */
	public function recordInput(PlayerView $player, LatencyTracker $latency, int $tick, int $nowNs) : ?string{
		if($this->setback->awaitsPosition()){
			return null;
		}
		$this->setback->isPending($latency, $nowNs);
		if($this->syncNs !== null){
			if(self::waiting($this->syncNs, $latency, $nowNs)){
				return null;
			}
			$this->syncNs = null;
			$this->skipSpeed = max($this->skipSpeed, 4);
			$this->skipFly = max($this->skipFly, 4);
		}

		//NOTE: the previous input has been applied by now, even if both arrived in the same tick
		$feet = $player->getPosition();
		$last = $this->last;
		$grounded = $player->isOnGround();
		$wasGrounded = $this->grounded;
		$gap = $tick - $this->tick;
		$elapsed = $nowNs - $this->inputNs;
		$this->tick = $tick;
		$this->inputNs = $nowNs;
		$this->grounded = $grounded;
		if($grounded && !$wasGrounded){
			$this->takeoffJump = 0.0;
		}
		$this->last = $feet;
		if(!$feet->isValid()){
			$this->discardInput();
			return null;
		}
		if($last !== null && $last->world !== $feet->world){
			$this->reset();
			return null;
		}
		if($last !== null && ($gap !== 1 || ($elapsed > 250_000_000 && $elapsed > 250_000_000 + $latency->getJitterAllowanceNs($nowNs)))){
			++$this->gaps;
			$this->discardInput();
			return null;
		}
		$state = $latency->getTransactions()->getConfirmed();
		$mode = $state->getGameMode();
		if(!$player->allowsMovementChecks() || $mode === GameMode::CREATIVE || $mode === GameMode::SPECTATOR ||
			!$feet->getWorld()->isInLoadedTerrain($feet)){
			$this->jesus?->reset();
			$this->skipSpeed = $this->skipFly = 12;
			$this->speed?->reset();
			$this->resetVertical();
			$this->setback->reset();
			$this->takeoffJump = 0.0;
			return null;
		}
		if($last === null){
			if($grounded && $this->skipSpeed === 0 && $this->motionNs === null){
				$this->setback->recordGround($feet, initial: true);
			}
			return null;
		}
		$dx = $feet->x - $last->x;
		$dy = $feet->y - $last->y;
		$dz = $feet->z - $last->z;
		$horizontal = $dx * $dx + $dz * $dz;
		if($this->motionNs !== null && !self::waiting($this->motionNs, $latency, $nowNs)){
			$this->motionNs = null;
		}
		if($this->motionNs === null){
			if($this->motionTicks > 0 && --$this->motionTicks === 0){
				$this->horizontalImpulse = 0.0;
			}
			if($this->verticalTicks > 0){
				--$this->verticalTicks;
			}
		}

		if($this->boostTicks > 0){
			--$this->boostTicks;
		}elseif($this->jesus !== null && $this->motionTicks === 0 && $this->verticalTicks === 0 &&
			$this->jesus->record($player, $latency, $feet, $horizontal, $dy, $tick, $nowNs)){
			$this->resetVertical();
			return JesusCheck::NAME;
		}

		if($grounded && $wasGrounded && $horizontal === 0.0 && $dy === 0.0){
			if($this->skipSpeed === 0 && $this->motionTicks === 0){
				$this->setback->recordGround($feet);
			}
			$this->skipSpeed = max(0, $this->skipSpeed - 1);
			$this->skipFly = max(0, $this->skipFly - 1);
			$this->speed?->reset(true);
			$this->resetVertical();
			return null;
		}
		++$this->samples;
		$terrain = MovementTerrain::NORMAL;
		$size = null;
		//check takeoff and fast movement immediately, then sample ordinary jumps every four inputs
		if($grounded ? $horizontal > 0.09 : $wasGrounded || $horizontal > 0.1764 || ($dy > -0.5 && ($tick & 3) === ($player->getId() & 3))){
			$size = $player->getSize();
			$terrain = MovementTerrain::inspect($feet, $size, $dy > 0.0 && $horizontal > 0.09);
			if($wasGrounded && !$grounded){
				$terrain = max($terrain, MovementTerrain::inspect($last, $size));
			}
		}
		if($terrain !== MovementTerrain::NORMAL){
			$this->skipSpeed = max($this->skipSpeed, $terrain === MovementTerrain::SLIPPERY ? 24 : 12);
			if($terrain !== MovementTerrain::SLIPPERY){
				$this->skipFly = max($this->skipFly, $terrain === MovementTerrain::BOUNCE ? 60 : 8);
			}
		}
		//the input reflecting an effect can arrive a round trip after we sent it
		$effectNs = $state->hasEffects() ? $nowNs - ($latency->getRttNs($nowNs) ?? 0) - $latency->getJitterAllowanceNs($nowNs) : null;
		$speed = false;
		//the landing segment still includes air travel. allow two more inputs for momentum
		if($grounded && !$wasGrounded){
			$this->skipSpeed = max($this->skipSpeed, 3);
		}
		if(!$grounded || $this->skipSpeed > 0){
			if($this->skipSpeed > 0){
				--$this->skipSpeed;
			}
			$this->speed?->reset(!$grounded);
		}else{
			if($this->speed !== null){
				$attribute = max($player->getMovementSpeed(), $state->getAttribute(Attribute::MOVEMENT_SPEED) ?? 0.0);
				$minimum = 0.13;
				if($effectNs !== null && ($amplifier = $state->getEffectAmplifier(EffectIds::SPEED, $effectNs)) !== null){
					$minimum *= 1.0 + 0.2 * ($amplifier + 1);
				}
				$precision = max(abs($feet->x), abs($feet->z)) / 8_388_608.0;
				$speed = $this->speed->record($horizontal, max($attribute, $minimum), $this->horizontalImpulse, $precision);
			}
			//grounded steps over liquid would evict the bank before Jesus can flag
			if($this->motionTicks === 0 && ($this->speed?->isWithinLimit() ?? true) && !$this->jesus?->isOverLiquid()){
				$this->setback->recordGround($feet);
			}
		}
		if($grounded || $this->skipFly > 0 || $this->verticalTicks > 0 || !$player->hasGravity() ||
			$player->getAllowFlight() || ($effectNs !== null && $state->getEffectAmplifier(EffectIds::LEVITATION, $effectNs) !== null)){
			if($this->skipFly > 0){
				--$this->skipFly;
			}
			if($this->verticalActive){
				$this->resetVertical();
			}
		}elseif($this->airJump !== null){
			$this->verticalActive = true;
			$level = $effectNs !== null ? ($state->getEffectAmplifier(EffectIds::JUMP_BOOST, $effectNs) ?? -1) + 1 : 0;
			$jump = max($player->getJumpVelocity(), 0.42 + 0.1 * $level);
			$precision = abs($feet->y) / 8_388_608.0;
			$airJump = $this->airJump->record($dy, $jump, $precision);
			$pending = $this->airJump->isPending();
			if($pending){
				$this->setback->recordJump($last, $this->lastFallDistance);
			}elseif(!$airJump){
				$this->setback->recordJump(null);
			}
			$this->lastFallDistance = $player instanceof CorrectablePlayer ? $player->getFallDistance() : 0.0;
			//losing jump boost cannot undo the initial impulse
			if($this->takeoffJump === 0.0 || $airJump){
				$this->takeoffJump = $jump;
			}
			if($airJump){
				//the second arc has its own apex and fall time
				$this->fly?->reset();
			}
			$slow = $effectNs !== null && $state->getEffectAmplifier(EffectIds::SLOW_FALLING, $effectNs) !== null;
			$fly = $this->fly?->record($dy, max($this->takeoffJump, $jump), $slow, $precision) ?? false;
			if($pending || $airJump || $fly){
				if($size === null){
					$size = $player->getSize();
					$terrain = MovementTerrain::inspect($feet, $size);
				}
				$queue = $latency->getTransactions();
				if($terrain > MovementTerrain::SLIPPERY || MovementTerrain::hasSupport($feet, $size) ||
					MovementTerrain::hasUnsettledFloor($feet, $size, $queue, $nowNs) ||
					($pending && (MovementTerrain::inspect($last, $size) > MovementTerrain::SLIPPERY ||
						MovementTerrain::hasSupport($last, $size) || MovementTerrain::hasUnsettledFloor($last, $size, $queue, $nowNs)))){
					$this->resetVertical();
				}elseif($airJump && $this->airJumpEnabled){
					return AirJumpCheck::NAME;
				}elseif($fly && !$pending){
					return FlyCheck::NAME;
				}
			}
		}else{
			$this->resetVertical();
		}
		return $speed ? SpeedCheck::NAME : null;
	}

	public function getMeasurement(string $name) : string{
		return (match($name){
			SpeedCheck::NAME => $this->speed,
			AirJumpCheck::NAME => $this->airJump,
			FlyCheck::NAME => $this->fly,
			JesusCheck::NAME => $this->jesus,
			default => null
		})?->getMeasurement() ?? "";
	}

	public function getReport() : string{
		return sprintf("%d samples, %d gaps, %d airborne ticks, %s", $this->samples, $this->gaps,
			$this->fly?->getAirTicks() ?? 0, $this->syncNs !== null || $this->motionNs !== null ? "awaiting ACK" : "tracking");
	}
}
