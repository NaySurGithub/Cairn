<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\state\Actor;
use cairn\state\CorrectablePlayer;
use cairn\state\Position;
use cairn\state\Size;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\inventory\ArmorInventory;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\player\Player;
use pocketmine\world\Position as ServerPosition;
use WeakMap;
use function ceil;
use function is_finite;

final readonly class AltayPlayer implements CorrectablePlayer{
	public function __construct(private Player $player, private ?NetworkSession $connection = null){}

	public static function actor(Living $target) : Actor{
		return new Actor($target->getId(), self::sizeOf($target), $target->getOffsetPosition(Vector3::zero())->y);
	}

	private static function sizeOf(Living $entity) : Size{
		//a change of pose or scale replaces the size object
		$size = $entity->getSize();
		/** @var WeakMap<EntitySizeInfo, Size> $sizes */
		static $sizes = new WeakMap();
		return $sizes[$size] ??= new Size($size->getHeight(), $size->getWidth());
	}

	public static function position(ServerPosition $position) : Position{
		$world = $position->world;
		return Position::at($position, $world !== null && $world->isLoaded() ? AltayWorld::from($world) : null);
	}

	public function getPosition() : Position{
		return self::position($this->player->getPosition());
	}

	public function getSize() : Size{
		return self::sizeOf($this->player);
	}

	public function teleport(Position $position) : bool{
		$world = $position->world;
		return $world instanceof AltayWorld && ($actual = $world->getWorld()) !== null &&
			$this->player->teleport(ServerPosition::fromObject($position, $actual));
	}

	public function resyncMovement(Position $position) : void{
		($this->connection ?? $this->player->getNetworkSession())->syncMovement($position, mode: MovePlayerPacket::MODE_RESET);
	}

	public function getId() : int{
		return $this->player->getId();
	}

	public function getName() : string{
		return $this->player->getName();
	}

	public function getOffsetPosition(Vector3 $position) : Vector3{
		return $this->player->getOffsetPosition($position);
	}

	public function getEyePos() : Vector3{
		return $this->player->getEyePos();
	}

	public function getDirectionVector() : Vector3{
		return $this->player->getDirectionVector();
	}

	public function isAlive() : bool{
		return $this->player->isAlive();
	}

	public function isConnected() : bool{
		return $this->player->isConnected();
	}

	public function isCreative(bool $literal = false) : bool{
		return $this->player->isCreative($literal);
	}

	public function isSpectator() : bool{
		return $this->player->isSpectator();
	}

	public function isRiding() : bool{
		return $this->player->isRiding();
	}

	public function isFlying() : bool{
		return $this->player->isFlying();
	}

	public function isSleeping() : bool{
		return $this->player->isSleeping();
	}

	public function isGliding() : bool{
		return $this->player->isGliding();
	}

	public function isSwimming() : bool{
		return $this->player->isSwimming();
	}

	public function isUsingItem() : bool{
		return $this->player->isUsingItem();
	}

	public function isOnGround() : bool{
		return $this->player->isOnGround();
	}

	public function hasBlockCollision() : bool{
		return $this->player->hasBlockCollision();
	}

	public function hasGravity() : bool{
		return $this->player->hasGravity();
	}

	public function allowsMovementChecks() : bool{
		$p = $this->player;
		return $p->isAlive() && !$p->isCreative() && !$p->isRiding() && !$p->isFlying() &&
			!$p->isSleeping() && $p->hasBlockCollision() && !$p->isGliding();
	}

	public function allowsFallObservation() : bool{
		$p = $this->player;
		if(!$p->isAlive() || $p->isCreative() || $p->getAllowFlight() || $p->isFlying() || $p->isRiding() ||
			$p->isSleeping() || $p->isGliding() || $p->isSwimming() || !$p->hasGravity() || !$p->hasBlockCollision() ||
			$p->hasNoClientPredictions()){
			return false;
		}
		$effects = $p->getEffects();
		if($effects->all() !== [] && ($effects->has(VanillaEffects::LEVITATION()) || $effects->has(VanillaEffects::JUMP_BOOST()) ||
			$effects->has(VanillaEffects::RESISTANCE()))){
			return false;
		}
		$armor = $p->getArmorInventory();
		return $armor->isSlotEmpty(ArmorInventory::SLOT_FEET) || !$armor->getBoots()->hasEnchantment(VanillaEnchantments::FEATHER_FALLING());
	}

	public function getAllowFlight() : bool{
		return $this->player->getAllowFlight();
	}

	public function getMovementSpeed() : float{
		return $this->player->getMovementSpeed();
	}

	public function getJumpVelocity() : float{
		return $this->player->getJumpVelocity();
	}

	public function getFallDistance() : float{
		return $this->player->getFallDistance();
	}

	public function setFallDistance(float $distance) : void{
		$this->player->setFallDistance($distance);
	}

	public function restoreFallDamage(float $distance) : ?float{
		$player = $this->player;
		if(!is_finite($distance) || $distance < 4.0 || !$player->isConnected() || !$player->isOnGround() ||
			!$this->allowsFallObservation() || $player->isSpectator()){
			return null;
		}

		//the measured feet position may be a fraction of a block off an integer boundary
		$damage = new EntityDamageEvent($player, EntityDamageEvent::CAUSE_FALL, ceil($distance - 3.0 - 0.0001));
		$player->attack($damage);
		return $damage->isCancelled() ? 0.0 : $damage->getFinalDamage();
	}

	public function kick(string $reason) : bool{
		return $this->player->kick($reason);
	}
}
