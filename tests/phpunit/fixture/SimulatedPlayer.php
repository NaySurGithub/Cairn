<?php

declare(strict_types=1);

namespace cairn\tests\fixture;

use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\inventory\ArmorInventory;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\lang\Translatable;
use pocketmine\math\Vector3;
use pocketmine\permission\Permission;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\Position;
use pocketmine\world\World;

final class SimulatedPlayer extends Player{
	/** @var list<string> */
	public array $messages = [];
	/** @var list<string> */
	public array $grants = [];
	public ?Vector3 $destination = null;
	/** @var (\Closure(Vector3) : bool)|null */
	public ?\Closure $onTeleport = null;
	/** @var (\Closure(EntityDamageEvent) : void)|null */
	public ?\Closure $onAttack = null;
	public ?string $kickReason = null;
	public ?Server $testServer = null;
	public bool $creative = false;
	public bool $spectator = false;
	public bool $grounded = true;
	public bool $riding = false;
	public bool $testSwimming = false;
	public bool $allowTestFlight = false;
	public float $speed = 0.1;
	public float $jump = 0.42;
	public Vector3 $feet;

	private ?EffectManager $testEffects = null;
	private ?ArmorInventory $testArmor = null;

	public function getEffects() : EffectManager{
		return $this->testEffects ??= new EffectManager($this);
	}

	public function getArmorInventory() : ArmorInventory{
		return $this->testArmor ??= new class($this) extends ArmorInventory{
			public function getBoots() : Item{
				return new Item(new ItemIdentifier(123), "Fixture boots");
			}
		};
	}

	public function attack(EntityDamageEvent $source) : void{
		if($this->onAttack !== null){
			($this->onAttack)($source);
		}else{
			parent::attack($source);
		}
	}

	public function getAllowFlight() : bool{
		return $this->allowTestFlight;
	}

	public function getMovementSpeed() : float{
		return $this->speed;
	}

	public function getJumpVelocity() : float{
		return $this->jump;
	}
	public ?Vector3 $eyes = null;
	public ?Vector3 $direction = null;

	public function isSpectator() : bool{
		return $this->spectator;
	}

	public function isCreative(bool $literal = false) : bool{
		return $this->creative;
	}

	public function getEyePos() : Vector3{
		return $this->eyes ?? new Vector3(0, 65.62, 0);
	}

	public function getDirectionVector() : Vector3{
		return $this->direction ?? new Vector3(0, 0, 1);
	}

	public function __construct(private string $testName, private ?World $testWorld = null){
		$this->feet = new Vector3(0, 64, 0);
	}

	public function __destruct(){
		//NOOP
	}

	public function getId() : int{
		return spl_object_id($this);
	}

	public function getName() : string{
		return $this->testName;
	}

	public function getServer() : Server{
		return $this->testServer ?? throw new \LogicException();
	}

	public function getPosition() : Position{
		return Position::fromObject($this->feet, $this->testWorld);
	}

	public function getSize() : EntitySizeInfo{
		return new EntitySizeInfo(1.8, 0.6);
	}

	public function getWorld() : World{
		return $this->testWorld ?? throw new \LogicException();
	}

	public function isConnected() : bool{
		return $this->kickReason === null;
	}

	public function isAlive() : bool{
		return true;
	}

	public function isSwimming() : bool{
		return $this->testSwimming;
	}

	public function isRiding() : bool{
		return $this->riding;
	}

	public function isOnGround() : bool{
		return $this->grounded;
	}

	public function hasPermission(Permission|string $name) : bool{
		return in_array($name, $this->grants, true);
	}

	public function sendMessage(Translatable|string $message) : void{
		$this->messages[] = is_string($message) ? $message : throw new \LogicException();
	}

	public function teleport(Vector3 $pos, ?float $yaw = null, ?float $pitch = null) : bool{
		if($this->onTeleport !== null && !($this->onTeleport)($pos)){
			return false;
		}
		$this->destination = $pos;
		$this->feet = $pos->asVector3();
		$this->resetFallDistance();
		return true;
	}

	public function kick(Translatable|string $reason = "", Translatable|string|null $quitMessage = null, Translatable|string|null $disconnectScreenMessage = null) : bool{
		$this->kickReason = is_string($reason) ? $reason : throw new \LogicException();
		return true;
	}
}
