<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\player\Player;
use cairn\core\network\AcknowledgedState;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Attribute;
use cairn\core\state\EffectIds;
use cairn\core\state\GameMode;
use cairn\core\state\Input;
use cairn\core\state\PlayerView;
use cairn\core\state\Position;
use cairn\core\state\Size;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags as Flags;
use function abs;
use function cos;
use function deg2rad;
use function is_finite;
use function sin;

final class RelayPlayer implements PlayerView{
	public const STANDING_OFFSET = 1.62;

	private ?Input $input = null;
	private Position $position;
	private bool $onGround = false;
	private int $revision = -1;
	private bool $pose = false;
	private bool $movement = false;
	private bool $riding;
	private bool $usingItem;
	private Size $size;

	public function __construct(
		private Player $player,
		private int $id,
		private ClientWorld $world,
		private AcknowledgedState $state,
		Vector3 $spawn
	){
		$this->position = new Position($spawn->x, $spawn->y - self::STANDING_OFFSET, $spawn->z, $world);
	}

	public function reset(ClientWorld $world, Vector3 $point) : void{
		$this->world->close();
		$this->world = $world;
		$this->input = null;
		$this->revision = -1;
		$this->onGround = false;
		$this->position = new Position($point->x, $point->y - self::STANDING_OFFSET, $point->z, $world);
	}

	public function recordInput(Input $input) : void{
		$p = $input->position;
		if($this->input === null || ($p !== $this->input->position && !$p->equals($this->input->position))){
			$this->position = new Position($p->x, $p->y - self::STANDING_OFFSET, $p->z, $this->world);
		}
		$this->input = $input;
		$this->onGround = false;
	}

	public function beginInput(int $nowNs, bool $measureSupport) : ?bool{
		$this->world->beginInput($nowNs);
		if(!$measureSupport || !$this->allowsMovementChecks()){
			return null;
		}
		$support = $this->world->standingSupport($this->position, $this->size->getWidth());
		$this->onGround = $support ?? false;
		return $support;
	}

	public function canMeasureMining(LatencyTracker $latency, int $nowNs) : bool{
		$mode = $this->state->getGameMode();
		if($mode !== GameMode::SURVIVAL && $mode !== GameMode::ADVENTURE){
			return false;
		}
		if(!$this->state->hasEffects()){
			return true;
		}
		$effectNs = $nowNs - ($latency->getRttNs($nowNs) ?? 0) - $latency->getJitterAllowanceNs($nowNs);
		return $this->state->getEffectAmplifier(EffectIds::HASTE, $effectNs) === null &&
			$this->state->getEffectAmplifier(EffectIds::CONDUIT_POWER, $effectNs) === null;
	}

	public function minimumBreakTicks(int $x, int $y, int $z, int $nowNs) : ?int{
		$this->world->beginInput($nowNs);
		return $this->world->getBlockAt($x, $y, $z)?->minimumBreakTicks;
	}

	private function refreshState() : void{
		$revision = $this->state->playerRevision();
		if($this->revision === $revision){
			return;
		}
		//all pose and movement flags below come from the same acknowledged snapshot
		$this->revision = $revision;
		$width = $this->state->playerState("width");
		$height = $this->state->playerState("height");
		$this->size = new Size((float) $height, (float) $width);
		$this->riding = $this->flag(Flags::RIDING) || $this->state->playerState("riding") === true;
		$this->usingItem = $this->flag(Flags::ACTION);
		$this->pose = $this->knowsMode() && $this->state->playerState("flags") !== null &&
			$this->state->playerState("flags2") !== null && is_float($width) && abs($width - 0.6) < 0.01 &&
			is_float($height) && abs($height - 1.8) < 0.01 && !$this->flag(Flags::SNEAKING) &&
			!$this->flag(Flags::CRAWLING) && !$this->flag(Flags::SWIMMING) && !$this->flag(Flags::GLIDING) &&
			!$this->riding && !$this->isSleeping();
		$health = $this->state->playerState("health");
		$speed = $this->state->getAttribute(Attribute::MOVEMENT_SPEED);
		$this->movement = $this->pose && is_float($health) && is_finite($health) && $health > 0 &&
			is_float($speed) && is_finite($speed) && $speed > 0 && $this->state->playerState("flight") === false &&
			$this->state->playerState("flying") === false && $this->state->playerState("noclip") === false &&
			$this->state->playerState("invulnerable") === false && $this->hasGravity() && $this->hasBlockCollision() &&
			($this->state->getGameMode() === GameMode::SURVIVAL || $this->state->getGameMode() === GameMode::ADVENTURE);
	}

	public function hasPose() : bool{
		$this->refreshState();
		return $this->input !== null && $this->pose;
	}

	public function allowsMovementChecks() : bool{
		$this->refreshState();
		return $this->input !== null && $this->movement;
	}

	public function knowsMode() : bool{
		return match($this->state->getGameMode()){
			GameMode::SURVIVAL, GameMode::CREATIVE, GameMode::ADVENTURE, GameMode::SPECTATOR,
			GameMode::SURVIVAL_VIEWER, GameMode::CREATIVE_VIEWER => true,
			default => false
		};
	}

	private function flag(int $flag) : bool{
		$value = $this->state->playerState($flag < 64 ? "flags" : "flags2");
		return is_int($value) && ($value & (1 << ($flag & 63))) !== 0;
	}

	public function getId() : int{
		return $this->id;
	}

	public function getName() : string{
		return $this->player->getName();
	}

	public function getPosition() : Position{
		return $this->position;
	}

	public function getOffsetPosition(Vector3 $position) : Vector3{
		return $position->add(0, self::STANDING_OFFSET, 0);
	}

	public function getEyePos() : Vector3{
		return $this->input->position ?? $this->getOffsetPosition($this->position);
	}

	public function getDirectionVector() : Vector3{
		$yaw = deg2rad($this->input->yaw ?? 0);
		$pitch = deg2rad($this->input->pitch ?? 0);
		$xz = cos($pitch);
		return new Vector3(-$xz * sin($yaw), -sin($pitch), $xz * cos($yaw));
	}

	public function getSize() : Size{
		$this->refreshState();
		return $this->size;
	}

	public function isAlive() : bool{
		return (float) $this->state->playerState("health") > 0;
	}

	public function isConnected() : bool{
		return $this->player->getNetworkSession()->isConnected();
	}

	public function isCreative(bool $literal = false) : bool{
		return $this->state->getGameMode() === GameMode::CREATIVE || (!$literal && $this->isSpectator());
	}

	public function isSpectator() : bool{
		return match($this->state->getGameMode()){
			GameMode::SPECTATOR, GameMode::SURVIVAL_VIEWER, GameMode::CREATIVE_VIEWER => true,
			default => false
		};
	}

	public function isRiding() : bool{
		$this->refreshState();
		return $this->riding;
	}

	public function isFlying() : bool{
		return $this->state->playerState("flying") !== false;
	}

	public function isSleeping() : bool{
		return $this->flag(Flags::SLEEPING);
	}

	public function isGliding() : bool{
		return $this->flag(Flags::GLIDING);
	}

	public function isSwimming() : bool{
		return $this->flag(Flags::SWIMMING);
	}

	public function isUsingItem() : bool{
		$this->refreshState();
		return $this->usingItem;
	}

	public function getSlowingItemId() : ?int{
		//the acknowledged ACTION flag does not identify the item accepted by the backend
		return null;
	}

	public function isOnGround() : bool{
		return $this->onGround;
	}

	public function hasBlockCollision() : bool{
		return $this->flag(Flags::HAS_COLLISION);
	}

	public function hasGravity() : bool{
		return $this->flag(Flags::AFFECTED_BY_GRAVITY);
	}

	public function getAllowFlight() : bool{
		return $this->state->playerState("flight") !== false;
	}

	public function getMovementSpeed() : float{
		return $this->state->getAttribute(Attribute::MOVEMENT_SPEED) ?? INF;
	}

	public function getJumpVelocity() : float{
		return 0.42;
	}

	public function allowsFallObservation() : bool{
		return $this->allowsMovementChecks() && $this->state->playerState("emptyBoots") === true;
	}

	public function kick(string $reason) : bool{
		if(!$this->isConnected()){
			return false;
		}
		$this->player->disconnect($reason);
		return true;
	}
}
