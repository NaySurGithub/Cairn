<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\player\Player;
use cairn\network\AcknowledgedState;
use cairn\state\Attribute;
use cairn\state\GameMode;
use cairn\state\Input;
use cairn\state\PlayerView;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\math\AxisAlignedBB;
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

	public function __construct(
		private Player $player,
		private int $id,
		private ClientWorld $world,
		private AcknowledgedState $state,
		Vector3 $spawn
	){
		$this->position = Position::at($spawn->subtract(0, self::STANDING_OFFSET, 0), $world);
	}

	public function reset(ClientWorld $world, Vector3 $point) : void{
		$this->world->close();
		$this->world = $world;
		$this->input = null;
		$this->onGround = false;
		$this->position = Position::at($point->subtract(0, self::STANDING_OFFSET, 0), $world);
	}

	public function recordInput(Input $input) : void{
		$this->input = $input;
		$this->position = Position::at($input->position->subtract(0, self::STANDING_OFFSET, 0), $this->world);
		$this->onGround = false;
	}

	public function beginInput(int $nowNs, bool $measureSupport) : ?bool{
		$this->world->beginInput($nowNs);
		if(!$measureSupport){
			return null;
		}
		$p = $this->position;
		$r = $this->getSize()->getWidth() * 0.5;
		$hits = $this->world->getBlockCollisionBoxes(new AxisAlignedBB(
			$p->x - $r, $p->y - 0.04, $p->z - $r, $p->x + $r, $p->y + 0.04, $p->z + $r
		));
		if($hits === null){
			return null;
		}
		foreach($hits as $box){
			if(abs($p->y - $box->maxY) <= 0.035){
				$this->onGround = true;
				break;
			}
		}
		return $this->onGround;
	}

	public function hasPose() : bool{
		$width = $this->state->playerState("width");
		$height = $this->state->playerState("height");
		return $this->input !== null && $this->state->playerState("flags") !== null &&
			$this->state->playerState("flags2") !== null && is_float($width) && abs($width - 0.6) < 0.01 &&
			is_float($height) && abs($height - 1.8) < 0.01 && !$this->flag(Flags::SNEAKING) &&
			!$this->flag(Flags::CRAWLING) && !$this->flag(Flags::SWIMMING) && !$this->flag(Flags::GLIDING) &&
			!$this->isRiding() && !$this->isSleeping();
	}

	public function hasMovementState() : bool{
		$health = $this->state->playerState("health");
		$speed = $this->state->getAttribute(Attribute::MOVEMENT_SPEED);
		return $this->hasPose() && is_float($health) && is_finite($health) && $health > 0 &&
			is_float($speed) && is_finite($speed) && $speed > 0 && $this->state->playerState("flight") === false &&
			$this->state->playerState("flying") === false && $this->state->playerState("noclip") === false &&
			$this->state->playerState("invulnerable") === false && $this->hasGravity() && $this->hasBlockCollision() &&
			($this->state->getGameMode() === GameMode::SURVIVAL || $this->state->getGameMode() === GameMode::ADVENTURE);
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
		return new Size((float) $this->state->playerState("height"), (float) $this->state->playerState("width"));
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
		return $this->flag(Flags::RIDING) || $this->state->playerState("riding") === true;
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
		return $this->flag(Flags::ACTION);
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
		return $this->hasMovementState() && $this->state->playerState("emptyBoots") === true;
	}

	public function kick(string $reason) : bool{
		if(!$this->isConnected()){
			return false;
		}
		$this->player->disconnect($reason);
		return true;
	}
}
