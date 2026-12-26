<?php

declare(strict_types=1);

namespace cairn\movement;

use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\movement\fall\FallDamage;
use cairn\movement\fall\FallMovement;
use cairn\movement\fall\FallTerrain;
use cairn\network\LatencyTracker;
use cairn\network\TransactionQueue;
use cairn\state\EffectIds;
use cairn\state\GameMode;
use cairn\state\Input;
use cairn\state\PlayerView;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\AxisAlignedBB;
use function abs;
use function floor;
use function is_finite;
use function max;
use function min;

final class FallObservation{
	/** @var array{Input, int}|null */
	private ?array $pending = null;
	private ?Position $previous = null;
	private int $exemptUntil = 0;
	private int $levelFrames = 0;
	private int $levelInputs = 0;

	public function __construct(private ?NoFallCheck $collision, private ?NoFallMotionCheck $motion){}

	public function reset() : void{
		$this->pending = null;
		$this->previous = null;
		$this->levelFrames = $this->levelInputs = 0;
		$this->collision?->reset();
		$this->motion?->reset();
	}

	public function exempt(int $untilNs) : void{
		$this->reset();
		$this->exemptUntil = max($this->exemptUntil, $untilNs);
	}

	public function damage(PlayerView $player, float $amount, bool $cancelled) : void{
		if($this->pending === null || !$player->isOnGround() || $cancelled || !is_finite($amount) || $amount <= 0.0){
			$this->reset();
			return;
		}
		[$input] = $this->pending;
		$feet = $player->getPosition();
		if($this->previous !== null && $this->previous->world === $feet->world && $this->previous->y > $feet->y &&
			$player->getOffsetPosition($feet)->distanceSquared($input->position) <= 0.0001){
			$damage = new FallDamage($input->tick, $amount);
			$this->collision?->recordDamage($damage);
			$this->motion?->recordDamage($damage);
		}else{
			//an unattributed fall event must never be followed by a second damage attempt
			$this->reset();
		}
	}

	/** @return array{string, string, ?float}|null */
	public function input(PlayerView $player, LatencyTracker $latency, Input $input, int $nowNs, bool $eligible) : ?array{
		if(!$eligible || $nowNs < $this->exemptUntil){
			if($this->pending !== null || $this->previous !== null){
				$this->reset();
			}
			return null;
		}
		if($this->pending !== null && $this->pending[0]->position->y === $input->position->y &&
			$input->tick - $this->pending[0]->tick === 1){
			if(++$this->levelInputs >= 5){
				if($this->levelInputs === 5){
					$this->reset();
					$this->levelInputs = 5;
				}else{
					$this->levelInputs = 6;
				}
				$this->pending = [$input, $nowNs];
				return null;
			}
		}else{
			$this->levelInputs = 0;
		}

		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$effectNs = $nowNs - ($latency->getRttNs($nowNs) ?? 0) - $latency->getJitterAllowanceNs($nowNs);
		$mode = $state->getGameMode();
		if($queue->hasUnsettledFallState() ||
			$mode === GameMode::CREATIVE || $mode === GameMode::SPECTATOR || $mode === GameMode::CREATIVE_VIEWER ||
			$mode === GameMode::SURVIVAL_VIEWER || $state->getEffectAmplifier(EffectIds::LEVITATION, $effectNs) !== null ||
			$state->getEffectAmplifier(EffectIds::SLOW_FALLING, $effectNs) !== null ||
			$state->getEffectAmplifier(EffectIds::JUMP_BOOST, $effectNs) !== null ||
			$state->getEffectAmplifier(EffectIds::RESISTANCE, $effectNs) !== null){
			if($this->pending !== null || $this->previous !== null){
				$this->reset();
			}
			return null;
		}

		$pending = $this->pending;
		$this->pending = [$input, $nowNs];
		if($pending === null){
			return null;
		}
		[$previousInput, $receivedNs] = $pending;
		$feet = $player->getPosition();
		if(!$feet->isValid() || $input->tick - $previousInput->tick !== 1 ||
			$player->getOffsetPosition($feet)->distanceSquared($previousInput->position) > 0.0001){
			$this->reset();
			return null;
		}
		$from = $this->previous;
		$this->previous = $feet;
		if($from === null){
			return null;
		}
		if(abs($from->y - $feet->y) < 0.00001){
			if($this->levelFrames >= 3){
				return null;
			}
			if(++$this->levelFrames === 3){
				$this->collision?->reset();
				$this->motion?->reset();
				return null;
			}
		}else{
			$this->levelFrames = 0;
		}
		if(!$player->allowsFallObservation()){
			$this->reset();
			return null;
		}
		$terrain = self::terrain($from, $feet, $player->getSize(), $queue, $nowNs);
		$movement = new FallMovement($previousInput->tick, $feet->y, $receivedNs, $terrain, $previousInput->verticalContact);
		$collision = $this->collision?->recordMovement($movement) ?? false;
		$motion = $this->motion?->recordMovement($movement) ?? false;
		return match(true){
			$collision => [NoFallCheck::NAME, $this->collision->getMeasurement(), $this->collision->getUnreportedDrop()],
			$motion => [NoFallMotionCheck::NAME, $this->motion->getMeasurement(), $this->motion->getUnreportedDrop()],
			default => null
		};
	}

	private static function terrain(Position $from, Position $feet, Size $size, TransactionQueue $queue, int $nowNs) : FallTerrain{
		if($feet->world !== $from->world || $feet->distanceSquared($from) > 21.0 || $size->getWidth() <= 0 ||
			$size->getWidth() > 2.0 || $size->getHeight() <= 0 || $size->getHeight() > 4.0){
			return FallTerrain::UNKNOWN;
		}
		$world = $feet->getWorld();
		$radius = $size->getWidth() * 0.5;
		$pad = $radius + 0.08;
		$sweep = new AxisAlignedBB(
			min($from->x, $feet->x) - $pad, min($from->y, $feet->y) - 0.18, min($from->z, $feet->z) - $pad,
			max($from->x, $feet->x) + $pad, max($from->y, $feet->y) + $size->getHeight() + 0.15, max($from->z, $feet->z) + $pad
		);
		$xMax = (int) floor($sweep->maxX);
		$yMin = (int) floor($sweep->minY);
		$yMax = (int) floor($sweep->maxY);
		$zMax = (int) floor($sweep->maxZ);
		for($x = (int) floor($sweep->minX); $x <= $xMax; ++$x){
			for($z = (int) floor($sweep->minZ); $z <= $zMax; ++$z){
				if(!$world->isChunkLoaded($x >> 4, $z >> 4)){
					return FallTerrain::UNKNOWN;
				}
				for($y = $yMin; $y <= $yMax; ++$y){
					$block = $world->getBlockAt($x, $y, $z);
					if($block === null || $block->hazard || $block->fallExempt || $block->terrain >= MovementTerrain::CLIMBABLE ||
						$queue->hasUnsettledBlock($x, $y, $z, $nowNs)){
						return FallTerrain::UNKNOWN;
					}
				}
			}
		}

		$boxes = $world->getBlockCollisionBoxes($sweep);
		if($boxes === null){
			return FallTerrain::UNKNOWN;
		}
		$under = new AxisAlignedBB($feet->x - $radius, $feet->y - 0.04, $feet->z - $radius,
			$feet->x + $radius, $feet->y + 0.04, $feet->z + $radius);
		foreach($boxes as $box){
			if(abs($box->maxY - $feet->y) <= 0.035 && $box->intersectsWith($under)){
				return FallTerrain::SUPPORTED;
			}
		}
		return $boxes === [] ? FallTerrain::CLEAR : FallTerrain::NEAR_CONTACT;
	}
}
