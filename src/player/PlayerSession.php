<?php

declare(strict_types=1);

namespace cairn\player;

use cairn\check\combat\AimAssistCheck;
use cairn\check\combat\AutoClickerCheck;
use cairn\check\combat\HitboxCheck;
use cairn\check\combat\KillAuraCheck;
use cairn\check\combat\ReachCheck;
use cairn\check\movement\MovementChecks;
use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\check\movement\VelocityChecks;
use cairn\check\network\InputRateCheck;
use cairn\check\world\NukerCheck;
use cairn\movement\FallObservation;
use cairn\movement\MovementHistory;
use cairn\movement\PositionHistory;
use cairn\movement\velocity\VelocityTracker;
use cairn\network\LatencyTracker;
use cairn\network\TransactionQueue;
use cairn\plugin\CairnConfig;
use cairn\state\Position;
use cairn\state\WorldView;
use pocketmine\math\Vector3;

final class PlayerSession{
	private const ACTOR_RADIUS = 24.0;

	private CairnConfig $config;
	private TransactionQueue $transactions;
	private MovementHistory $movements;
	private PositionHistory $positions;
	private VelocityTracker $velocity;
	private ?VelocityChecks $velocityChecks;
	private ?MovementChecks $movementChecks;
	private ?FallObservation $fall = null;
	private ?InputRateCheck $inputRate;
	private ?ReachCheck $reach;
	private ?NukerCheck $nuker;
	private ?KillAuraCheck $killAura;
	private ?HitboxCheck $hitbox;
	private ?AutoClickerCheck $autoClicker;
	private ?int $attackTarget = null;
	private int $attackNs = 0;
	private ?AimAssistCheck $aimAssist = null;
	private bool $cameraAssist = false;
	private bool $customCamera = false;
	private bool $cameraAttached = false;
	private bool $cameraTarget = false;
	private ?int $lastInputTick = null;
	private int $inputSequence = 0;
	private int $irregularInputs = 0;
	private ?int $lastGapNs = null;
	private ?int $lastAttackNs = null;
	private ?int $lastTargetId = null;
	private ?int $lastBreakNs = null;
	private ?int $lastPlaceNs = null;
	private bool $alerts = false;
	private bool $loading = false;

	private Position $position;
	private ?int $uniqueId = null;
	private ?Position $lastGrounded = null;
	/** @var array<string, ViolationTracker> */
	private array $violations = [];

	public function __construct(
		CairnConfig $config,
		Position $position,
		int $nowNs,
		bool $grounded,
		public readonly int $actorId,
		private LatencyTracker $latency = new LatencyTracker()
	){
		$this->transactions = $this->latency->getTransactions();
		$this->reconfigure($config);
		$this->reset($position, $nowNs, $grounded);
	}

	public function setUniqueId(int $id) : void{
		$this->uniqueId = $id;
	}

	public function getUniqueId() : int{
		return $this->uniqueId ?? $this->actorId;
	}

	public function setLoading(bool $loading) : void{
		$this->loading = $loading;
	}

	public function isLoading() : bool{
		return $this->loading;
	}

	public function getFallObservation() : ?FallObservation{
		return $this->fall;
	}

	public function getMovementChecks() : ?MovementChecks{
		return $this->movementChecks;
	}

	public function getNuker() : ?NukerCheck{
		return $this->nuker;
	}

	public function getReach() : ?ReachCheck{
		return $this->reach;
	}

	public function getKillAura() : ?KillAuraCheck{
		return $this->killAura;
	}

	public function hasCustomCamera() : bool{
		return $this->customCamera || $this->cameraAttached || $this->cameraTarget;
	}

	public function getHitbox() : ?HitboxCheck{
		return $this->hasCustomCamera() ? null : $this->hitbox;
	}

	public function getAutoClicker() : ?AutoClickerCheck{
		return $this->autoClicker;
	}

	public function expectAttack(int $target, int $nowNs) : void{
		$this->attackTarget = $target;
		$this->attackNs = $nowNs;
	}

	public function consumeAttack(int $target, int $nowNs) : bool{
		if($target !== $this->attackTarget || $nowNs - $this->attackNs > 150_000_000){
			return false;
		}
		$this->attackTarget = null;
		return true;
	}

	public function resetCombat() : void{
		$this->attackTarget = null;
		$this->aimAssist?->reset();
		$this->reach?->reset();
		$this->killAura?->reset();
		$this->hitbox?->reset();
		$this->autoClicker?->reset();
	}

	public function getAimAssist() : ?AimAssistCheck{
		return $this->aimAssist;
	}

	public function updateCamera(?bool $custom, ?bool $attached, ?bool $target) : void{
		$this->customCamera = $custom ?? $this->customCamera;
		$this->cameraAttached = $attached ?? $this->cameraAttached;
		$this->cameraTarget = $target ?? $this->cameraTarget;
		$this->hitbox?->reset();
	}

	public function setCameraAssist(bool $enabled) : void{
		$this->cameraAssist = $enabled;
		$this->killAura = $this->config->killAuraEnabled && !$enabled ? new KillAuraCheck() : null;
		$this->hitbox = $this->config->hitboxEnabled && !$enabled ? new HitboxCheck() : null;
		$this->aimAssist = $this->config->aimAssistEnabled && !$enabled ? new AimAssistCheck() : null;
	}

	public function getLatency() : LatencyTracker{
		return $this->latency;
	}

	public function getTransactions() : TransactionQueue{
		return $this->transactions;
	}

	public function recordActor(int $id, Vector3 $position) : bool{
		$dx = $this->position->x - $position->x;
		$dy = $this->position->y - $position->y;
		$dz = $this->position->z - $position->z;
		$nearby = $dx * $dx + $dy * $dy + $dz * $dz <= self::ACTOR_RADIUS ** 2;
		return $this->transactions->recordActor($id, $nearby ? $position : null);
	}

	public function isNearby(float $x, float $y, float $z, float $radius) : bool{
		$dx = $this->position->x - $x;
		$dy = $this->position->y - $y;
		$dz = $this->position->z - $z;
		return $dx * $dx + $dy * $dy + $dz * $dz <= $radius * $radius;
	}

	public function getMovements() : MovementHistory{
		return $this->movements;
	}

	public function getPositions() : PositionHistory{
		return $this->positions;
	}

	public function getPositionAtLastAcknowledgedProbe(int $nowNs) : ?Position{
		$sentNs = $this->latency->getLastConfirmedSendNs($nowNs);
		if($sentNs === null || $nowNs - $sentNs > 3_000_000_000){
			return null;
		}
		return $this->positions->getAtOrBefore($sentNs);
	}

	public function getVelocityChecks() : ?VelocityChecks{
		return $this->velocityChecks;
	}

	public function getActiveVelocityChecks() : ?VelocityChecks{
		return $this->velocityChecks?->isTracking() ? $this->velocityChecks : null;
	}

	public function getVelocity() : VelocityTracker{
		return $this->velocity;
	}

	public function getLastInputTick() : ?int{
		return $this->lastInputTick;
	}

	public function getInputSequence() : int{
		return $this->inputSequence;
	}

	public function getIrregularInputs() : int{
		return $this->irregularInputs;
	}

	public function getLastAttackNs() : ?int{
		return $this->lastAttackNs;
	}

	public function getLastTargetId() : ?int{
		return $this->lastTargetId;
	}

	public function getLastBreakNs() : ?int{
		return $this->lastBreakNs;
	}

	public function getLastPlaceNs() : ?int{
		return $this->lastPlaceNs;
	}

	public function hasAlerts() : bool{
		return $this->alerts;
	}

	public function toggleAlerts() : bool{
		return $this->alerts = !$this->alerts;
	}

	public function reconfigure(CairnConfig $config) : void{
		$this->config = $config;
		$this->fall = $config->noFallAEnabled || $config->noFallBEnabled ? new FallObservation(
			$config->noFallAEnabled ? new NoFallCheck() : null,
			$config->noFallBEnabled ? new NoFallMotionCheck() : null
		) : null;
		$this->velocityChecks = $config->velocityAEnabled || $config->velocityBEnabled ?
			new VelocityChecks($config->velocityAEnabled, $config->velocityBEnabled) : null;
		$this->movementChecks = $config->speedEnabled || $config->flyEnabled || $config->airJumpEnabled || $config->jesusEnabled ||
			$config->phaseEnabled || $config->noSlowEnabled ||
			($config->velocityAEnabled && $config->velocityA->setback > 0) || ($config->velocityBEnabled && $config->velocityB->setback > 0) ?
			new MovementChecks($config->speedEnabled, $config->flyEnabled, $config->airJumpEnabled, $config->jesusEnabled,
				$config->phaseEnabled, $config->noSlowEnabled) : null;
		$this->attackTarget = null;
		$this->autoClicker = $config->autoClickerEnabled ? new AutoClickerCheck() : null;
		$this->nuker = $config->nukerEnabled ? new NukerCheck() : null;
		$this->reach = $config->reachEnabled ? new ReachCheck() : null;
		$this->setCameraAssist($this->cameraAssist);
		$this->inputRate = $config->inputRateEnabled ? new InputRateCheck($config->maxInputsPerSecond) : null;
		$this->violations = [];
	}

	public function reset(Position $position, int $nowNs, bool $grounded = false, bool $respawn = false) : void{
		if(isset($this->position)){
			$this->getTransactions()->reset($respawn || $position->world !== $this->position->world);
		}
		$this->resetCombat();
		$this->nuker?->reset();
		$this->fall?->reset();
		$this->movementChecks?->reset();
		$this->velocityChecks?->discard();
		$this->movements = new MovementHistory();
		$this->positions = new PositionHistory();
		$this->position = $this->positions->record($position, $nowNs);
		$this->velocity = new VelocityTracker();
		$this->lastGrounded = $grounded ? $position->asPosition() : null;
		$this->lastGapNs = null;
		$this->lastInputTick = $this->lastAttackNs = $this->lastTargetId = $this->lastBreakNs = $this->lastPlaceNs = null;
	}

	public function recordMovement(Position $from, Position $to, int $nowNs, bool $grounded) : void{
		if($from->world !== $to->world){
			$this->reset($to, $nowNs, $grounded);
			return;
		}
		$this->recordDisplacement($from, $to, $to->world, $nowNs, $grounded);
	}

	public function recordDisplacement(Vector3 $from, Vector3 $to, ?WorldView $world, int $nowNs, bool $grounded) : void{
		if($from->x == $to->x && $from->y == $to->y && $from->z == $to->z){
			return;
		}
		$this->movements->record($from, $to);
		$this->position = $this->positions->recordPoint($to, $world, $nowNs);
		if($grounded){
			$this->lastGrounded = $this->position;
		}
	}

	public function getSetbackPosition() : ?Position{
		return $this->lastGrounded !== null ? clone $this->lastGrounded : null;
	}

	public function recordInput(int $tick, int $nowNs) : bool{
		//the client clock can stall or restart. only a single forward gap may interrupt a sample window
		$this->attackTarget = null;
		++$this->inputSequence;
		if($this->lastInputTick !== null && $tick !== $this->lastInputTick + 1){
			++$this->irregularInputs;
			$this->autoClicker?->reset();
			if($tick > $this->lastInputTick && ($this->lastGapNs === null || $nowNs - $this->lastGapNs >= 2_000_000_000)){
				++$this->inputSequence;
			}
			$this->lastGapNs = $nowNs;
		}
		$this->lastInputTick = $tick;
		return $this->inputRate?->recordInput($nowNs, $this->latency->getJitterAllowanceNs($nowNs)) ?? false;
	}

	public function shouldCancelInput(int $nowNs) : bool{
		$threshold = $this->config->inputRate->cancel;
		return $threshold > 0 && $this->inputRate?->isExcess() &&
			isset($this->violations[InputRateCheck::NAME]) &&
			$this->violations[InputRateCheck::NAME]->getLevel($nowNs) >= $threshold;
	}

	public function recordAttack(int $targetId, int $nowNs) : void{
		$this->lastTargetId = $targetId;
		$this->lastAttackNs = $nowNs;
	}

	public function recordBreak(int $nowNs) : void{
		$this->lastBreakNs = $nowNs;
	}

	public function recordPlace(int $nowNs) : void{
		$this->lastPlaceNs = $nowNs;
	}

	public function getViolations(string $check, int $decayIntervalNs) : ViolationTracker{
		return $this->violations[$check] ??= new ViolationTracker($decayIntervalNs);
	}

	/** @return array<string, int> */
	public function getLevels(int $nowNs) : array{
		$levels = [];
		foreach($this->violations as $name => $tracker){
			$level = $tracker->getLevel($nowNs);
			if($level > 0){
				$levels[$name] = $level;
			}
		}
		return $levels;
	}
}
