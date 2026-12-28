<?php

declare(strict_types=1);

namespace cairn\plugin\listener;

use cairn\platform\altay\AltayPlayer;
use cairn\player\CombatProcessor;
use cairn\player\SessionManager;
use cairn\player\ViolationHandler;
use cairn\utils\Profiler;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityMotionEvent;
use pocketmine\event\Listener;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function constant;
use function defined;
use function hrtime;
use function is_int;

final class CombatListener implements Listener{
	private CombatProcessor $processor;

	public function __construct(
		private SessionManager $sessions,
		ViolationHandler $violations,
		private Profiler $profiler,
		?\Logger $logger = null
	){
		$this->processor = new CombatProcessor($violations->getPolicy(), $profiler, static function(string $message) use ($logger) : void{
			$logger?->debug($message);
		});
	}

	/**
	 * @priority HIGHEST
	 * @handleCancelled true
	 */
	public function onAttack(EntityDamageByEntityEvent $event) : void{
		if($event->getCause() !== EntityDamageEvent::CAUSE_ENTITY_ATTACK){
			return;
		}
		$nowNs = hrtime(true);
		$attacker = $event->getDamager();
		$target = $event->getEntity();
		if(!$attacker instanceof Player || !$target instanceof Living || $attacker === $target || ($session = $this->sessions->get($attacker)) === null){
			return;
		}
		if($this->processor->attack(
			new AltayPlayer($attacker), $session, AltayPlayer::actor($target), static fn() : Vector3 => $target->getOffsetPosition($target->getPosition()),
			$this->sessions->getConfig(), $nowNs, $event->isCancelled()
		)){
			$event->cancel();
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onDamage(EntityDamageByEntityEvent $event) : void{
		//a successful smash spends the attacker's fall distance
		if($event->getCause() === EntityDamageEvent::CAUSE_ENTITY_ATTACK && defined(EntityDamageEvent::class . "::MODIFIER_MACE_SMASH")){
			$modifier = constant(EntityDamageEvent::class . "::MODIFIER_MACE_SMASH");
			if(is_int($modifier) && $event->getModifier($modifier) > 0.0 && ($attacker = $event->getDamager()) instanceof Player){
				$this->sessions->get($attacker)?->getFallObservation()?->reset();
			}
		}

		$victim = $event->getEntity();
		if($victim instanceof Player && $event->getKnockBack() > 0.0 &&
			($event->getCause() === EntityDamageEvent::CAUSE_ENTITY_ATTACK || $event->getCause() === EntityDamageEvent::CAUSE_PROJECTILE)){
			$session = $this->sessions->get($victim);
			if($session !== null && !$session->isLoading()){
				$session->getVelocityChecks()?->expectHit($session->getInputSequence(), hrtime(true));
			}
		}
	}

	/**
	 * @priority MONITOR
	 * @handleCancelled true
	 */
	public function onFallDamage(EntityDamageEvent $event) : void{
		$player = $event->getEntity();
		if($event->getCause() === EntityDamageEvent::CAUSE_FALL && $player instanceof Player){
			$this->sessions->get($player)?->getFallObservation()?->damage(new AltayPlayer($player), $event->getFinalDamage(), $event->isCancelled());
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onMotion(EntityMotionEvent $event) : void{
		$entity = $event->getEntity();
		if($entity instanceof Player){
			$nowNs = hrtime(true);
			$session = $this->sessions->get($entity);
			$session?->getMovements()->recordMotion($event->getVector(), $nowNs);
			if($event->getVector()->lengthSquared() > 0.000001){
				$session?->getFallObservation()?->exempt($nowNs + 4_000_000_000);
			}
			$session?->getMovementChecks()?->recordMotion($event->getVector(), $nowNs);
			if($this->profiler->isEnabled()){
				$this->profiler->record("velocity", hrtime(true) - $nowNs);
			}
		}
	}
}
