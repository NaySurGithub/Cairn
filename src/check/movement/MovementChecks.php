<?php

declare(strict_types=1);

namespace cairn\check\movement;

use cairn\core\movement\MovementSetback;
use cairn\core\movement\MovementTerrain;
use cairn\core\network\AcknowledgedState;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Attribute;
use cairn\core\state\CorrectablePlayer;
use cairn\core\state\EffectIds;
use cairn\core\state\GameMode;
use cairn\core\state\PlayerView;
use cairn\core\state\Position;
use cairn\core\state\Size;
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
	private ?PhaseCheck $phase;
	private ?NoSlowCheck $noSlow;
	private ?Position $last = null;
	private int $tick = 0;
	private int $inputNs = 0;
	private bool $grounded = false;
	private bool $stationary = false;
	private bool $supportKnown = false;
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

	public function __construct(bool $speed, bool $fly, private bool $airJumpEnabled, bool $jesus = false, bool $phase = false, bool $noSlow = false){
		$this->setback = new MovementSetback();
		$this->jesus = $jesus ? new JesusCheck() : null;
		$this->phase = $phase ? new PhaseCheck() : null;
		$this->noSlow = $noSlow ? new NoSlowCheck() : null;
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

	private function resetTerrainChecks() : void{
		$this->stationary = false;
		$this->jesus?->reset();
		$this->phase?->reset();
		$this->noSlow?->reset();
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
		$this->resetTerrainChecks();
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
		$this->resetTerrainChecks();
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
		$this->resetTerrainChecks();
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

	private function canCheckTerrain(PlayerView $player) : bool{
		return $this->motionTicks === 0 && $this->verticalTicks === 0 && $this->boostTicks === 0 &&
			$this->skipSpeed === 0 && !$player->isSwimming() && !$player->getAllowFlight();
	}

	private static function waiting(int $sentNs, LatencyTracker $latency, int $nowNs) : bool{
		$confirmed = $latency->getLastConfirmedSendNs($nowNs);
		return ($confirmed === null || $confirmed <= $sentNs) && $nowNs - $sentNs < LatencyTracker::TIMEOUT_NS;
	}

	/** @return SpeedCheck::NAME|FlyCheck::NAME|AirJumpCheck::NAME|JesusCheck::NAME|PhaseCheck::NAME|NoSlowCheck::NAME|null */
	public function recordInput(PlayerView $player, LatencyTracker $latency, int $tick, int $nowNs, bool $usingItemKnown = true, bool $supportKnown = true, ?Position $feet = null) : ?string{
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
		$feet ??= $player->getPosition();
		$last = $this->last;
		$grounded = $player->isOnGround();
		$wasGrounded = $this->grounded;
		$hadSupportSample = $this->supportKnown;
		$this->supportKnown = $supportKnown;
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
		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$mode = $state->getGameMode();
		if(!$player->allowsMovementChecks() || $mode === GameMode::CREATIVE || $mode === GameMode::SPECTATOR ||
			!$feet->getWorld()->isInLoadedTerrain($feet)){
			$this->resetTerrainChecks();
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
		//the proxy reuses the same feet while turning in place. support and terrain can still change
		if($this->stationary){
			if($last === $feet && $grounded && $supportKnown){
				return null;
			}
			$this->stationary = false;
		}
		$dx = $feet->x - $last->x;
		$dy = (float) ($feet->y - $last->y);
		$dz = $feet->z - $last->z;
		$horizontal = (float) ($dx * $dx + $dz * $dz);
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

		//the proxy cannot establish support inside a wall. only the swept collision is usable there
		if(!$supportKnown || !$hadSupportSample){
			$this->speed?->reset(true);
			$this->noSlow?->reset();
			$this->jesus?->reset();
			$this->resetVertical();
			if($this->phase !== null && $this->canCheckTerrain($player) && $horizontal !== 0.0){
				return $this->phase->record($last, $feet, $player->getSize(), $latency, $nowNs) ? PhaseCheck::NAME : null;
			}
			$this->phase?->reset();
			return null;
		}

		if($this->boostTicks > 0){
			--$this->boostTicks;
		}elseif($this->jesus !== null && $this->motionTicks === 0 && $this->verticalTicks === 0 &&
			$this->jesus->record($player, $latency, $feet, $horizontal, $dy, $tick, $nowNs)){
			$this->resetVertical();
			$this->phase?->reset();
			$this->noSlow?->reset();
			return JesusCheck::NAME;
		}

		if($grounded && $wasGrounded && $horizontal === 0.0 && $dy === 0.0){
			if($this->motionTicks === 0){
				$this->phase?->reset();
				$this->noSlow?->reset();
			}
			if($this->skipSpeed === 0 && $this->motionTicks === 0){
				$this->setback->recordGround($feet);
				$this->stationary = $this->skipFly === 0 && $this->verticalTicks === 0 && $this->boostTicks === 0;
			}
			if($this->skipSpeed > 0){
				--$this->skipSpeed;
			}
			if($this->skipFly > 0){
				--$this->skipFly;
			}
			$this->speed?->reset(true);
			$this->resetVertical();
			return null;
		}
		++$this->samples;
		//recordMotion already cleared phase and item use. a short grounded step needs only speed
		if($grounded && $wasGrounded && $this->motionTicks > 0 && $horizontal <= 0.09){
			return $this->recordGround($player, $feet, $horizontal, $state, $latency, $nowNs, null);
		}
		$terrain = MovementTerrain::NORMAL;
		$size = null;
		//recordMotion already reset both checks until the impulse expires
		$item = null;
		if($this->motionTicks === 0){
			$stable = ($this->phase !== null || $this->noSlow !== null) && $this->canCheckTerrain($player);
			if($this->phase !== null){
				if(!$stable || $horizontal === 0.0){
					$this->phase->reset();
				}else{
					$size = $player->getSize();
					if($this->phase->record($last, $feet, $size, $latency, $nowNs)){
						$this->noSlow?->reset();
						return PhaseCheck::NAME;
					}
				}
			}
			$item = $this->noSlow !== null && $usingItemKnown && $stable && $grounded && $wasGrounded &&
				abs($dy) < 0.001 && $player->isUsingItem() ? $player->getSlowingItemId() : null;
		}
		//check takeoff and fast movement immediately, then sample ordinary jumps every four inputs
		$inspect = $grounded ? $horizontal > 0.09 || $item !== null :
			$wasGrounded || $horizontal > 0.1764 || ($dy > -0.5 && ($tick & 3) === ($player->getId() & 3));
		if($inspect){
			$size ??= $player->getSize();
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
		if(!$grounded){
			if($this->motionTicks === 0){
				$this->noSlow?->reset();
			}
			return $this->recordAir($player, $last, $feet, $dy, $latency, $nowNs, $size, $inspect ? $terrain : null);
		}

		if($item !== null && ($terrain !== MovementTerrain::NORMAL || $size === null || $latency->getReachWindowNs($nowNs) === null ||
			$queue->hasUnsettledPlayerState() ||
			MovementTerrain::hasUnsettledFloor($feet, $size, $queue, $nowNs) ||
			MovementTerrain::inspect($last, $size) !== MovementTerrain::NORMAL ||
			MovementTerrain::hasUnsettledFloor($last, $size, $queue, $nowNs))){
			$item = null;
		}
		if($item === null && $this->motionTicks === 0){
			$this->noSlow?->reset();
		}
		//the landing segment still includes air travel. allow two more inputs for momentum
		if(!$wasGrounded){
			$this->skipSpeed = max($this->skipSpeed, 3);
		}
		return $this->recordGround($player, $feet, $horizontal, $state, $latency, $nowNs, $item);
	}

	/** @return SpeedCheck::NAME|NoSlowCheck::NAME|null */
	private function recordGround(PlayerView $player, Position $feet, float $horizontal, AcknowledgedState $state, LatencyTracker $latency, int $nowNs, ?int $item) : ?string{
		if($this->skipFly > 0){
			--$this->skipFly;
		}
		if($this->verticalActive){
			$this->resetVertical();
		}
		if($this->skipSpeed > 0){
			--$this->skipSpeed;
			$this->speed?->reset();
			return null;
		}

		$speed = $noSlow = false;
		if($this->speed !== null || $item !== null){
			$attribute = max($player->getMovementSpeed(), $state->getAttribute(Attribute::MOVEMENT_SPEED) ?? 0.0);
			$minimum = 0.13;
			if($state->hasEffects()){
				$effectNs = self::effectTime($latency, $nowNs);
				if(($amplifier = $state->getEffectAmplifier(EffectIds::SPEED, $effectNs)) !== null){
					$minimum *= 1.0 + 0.2 * ($amplifier + 1);
				}
			}
			$precision = max(abs($feet->x), abs($feet->z)) / 8_388_608.0;
			$attribute = max($attribute, $minimum);
			$speed = $this->speed?->record($horizontal, $attribute, $this->horizontalImpulse, $precision) ?? false;
			if($item !== null && $this->noSlow !== null){
				$noSlow = $this->noSlow->record($horizontal, $attribute, $precision, $item);
			}
		}
		//grounded steps over liquid would evict the bank before Jesus can flag
		if(!$noSlow && $this->motionTicks === 0 && ($this->speed?->isWithinLimit() ?? true) && !$this->jesus?->isOverLiquid()){
			$this->setback->recordGround($feet);
		}
		return $speed ? SpeedCheck::NAME : ($noSlow ? NoSlowCheck::NAME : null);
	}

	private static function effectTime(LatencyTracker $latency, int $nowNs) : int{
		//the input reflecting an effect can arrive a round trip after we sent it
		return $nowNs - ($latency->getRttNs($nowNs) ?? 0) - $latency->getJitterAllowanceNs($nowNs);
	}

	/** @return AirJumpCheck::NAME|FlyCheck::NAME|null */
	private function recordAir(PlayerView $player, Position $last, Position $feet, float $dy, LatencyTracker $latency, int $nowNs, ?Size $size, ?int $terrain) : ?string{
		if($this->skipSpeed > 0){
			--$this->skipSpeed;
		}
		$this->speed?->reset(true);
		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$effectNs = $state->hasEffects() ? self::effectTime($latency, $nowNs) : null;
		if($this->skipFly > 0 || $this->verticalTicks > 0 || !$player->hasGravity() ||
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
				$size ??= $player->getSize();
				if($terrain === null){
					$terrain = MovementTerrain::inspect($feet, $size);
				}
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
		return null;
	}

	public function getMeasurement(string $name) : string{
		return (match($name){
			SpeedCheck::NAME => $this->speed,
			AirJumpCheck::NAME => $this->airJump,
			FlyCheck::NAME => $this->fly,
			JesusCheck::NAME => $this->jesus,
			PhaseCheck::NAME => $this->phase,
			NoSlowCheck::NAME => $this->noSlow,
			default => null
		})?->getMeasurement() ?? "";
	}

	public function getReport() : string{
		return sprintf("%d samples, %d gaps, %d airborne ticks, %s", $this->samples, $this->gaps,
			$this->fly?->getAirTicks() ?? 0, $this->syncNs !== null || $this->motionNs !== null ? "awaiting ACK" : "tracking");
	}
}
