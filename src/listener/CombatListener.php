<?php

declare(strict_types=1);

namespace cairn\listener;

use cairn\check\combat\AimAssistCheck;
use cairn\check\combat\AutoClickerCheck;
use cairn\check\combat\HitboxCheck;
use cairn\check\combat\KillAuraCheck;
use cairn\check\combat\ReachCheck;
use cairn\player\SessionManager;
use cairn\profiling\Profiler;
use cairn\violation\ViolationHandler;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityMotionEvent;
use pocketmine\event\Listener;
use pocketmine\player\Player;
use function hrtime;

final class CombatListener implements Listener{
	public function __construct(
		private SessionManager $sessions,
		private ViolationHandler $violations,
		private Profiler $profiler,
		private ?\Logger $logger = null
	){}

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
		if($session->getMovementChecks()?->getSetback()->awaitsPosition()){
			$event->cancel();
			return;
		}
		$cancelled = $event->isCancelled();
		//a hit during damage immunity is still a click. synthetic damage has no matching transaction
		if($session->consumeAttack($target->getId(), $nowNs) && !$attacker->isSpectator() && !$attacker->isRiding()){
			$config = $this->sessions->getConfig();
			$clicks = $session->getAutoClicker();
			$previous = $clicks?->getLastBlock();
			if($clicks !== null && $clicks->recordAttack($target->getId(), $nowNs) &&
				$this->violations->handle($attacker, $session, AutoClickerCheck::NAME, $config->autoClicker, $nowNs, $clicks->getMeasurement())){
				$event->cancel();
			}
			$aura = $session->getKillAura();
			if($aura !== null && $aura->recordAttack($attacker, $target, $session->getLatency(), $nowNs) &&
				$config->killAura->cancel > 0 && $session->getViolations(KillAuraCheck::NAME, $config->killAura->decayIntervalNs)->getLevel($nowNs) >= $config->killAura->cancel){
				$event->cancel();
			}
			$hitbox = $session->getHitbox();
			if($hitbox !== null && $hitbox->recordAttack($attacker, $target, $session->getLatency(), $nowNs) &&
				$config->hitbox->cancel > 0 && $session->getViolations(HitboxCheck::NAME, $config->hitbox->decayIntervalNs)->getLevel($nowNs) >= $config->hitbox->cancel){
				$event->cancel();
			}
			if($this->profiler->isEnabled()){
				$this->profiler->record("combat-input", hrtime(true) - $nowNs);
				if($clicks !== null && ($block = $clicks->getLastBlock()) !== null && $previous !== $block){
					$this->logger?->debug($attacker->getName() . " click intervals [" . $block->getTrace() . "] " . $clicks->getReport());
				}
			}
		}
		$reach = $session->getReach();
		if($reach !== null && $reach->check($attacker, $target, $session->getLatency(), $nowNs) &&
			$this->violations->handle($attacker, $session, ReachCheck::NAME, $this->sessions->getConfig()->reach, $nowNs, $reach->getMeasurement())){
			$event->cancel();
		}
		if($cancelled){
			return;
		}
		$session->recordAttack($target->getId(), $nowNs);
		$aim = $session->getAimAssist();
		if($aim !== null){
			$probeNs = $session->getLatency()->getLastConfirmedSendNs($nowNs);
			$position = null;
			if($probeNs !== null && $nowNs - $probeNs <= 3_000_000_000){
				$state = $session->getTransactions()->getConfirmed();
				$position = $state->getActorPosition($target->getId(), $probeNs - 500_000_000);
				if($position === null){
					//stationary mobs may not send another position for several seconds
					$last = $state->getActorPosition($target->getId());
					if($last !== null && $last->distanceSquared($target->getOffsetPosition($target->getPosition())) < 0.0001){
						$position = $last;
					}
				}
			}
			if($aim->recordAttack($target, $position, $nowNs) &&
				$this->violations->handle($attacker, $session, AimAssistCheck::NAME, $this->sessions->getConfig()->aimAssist, $nowNs)){
				$event->cancel();
			}
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("attack", hrtime(true) - $nowNs);
		}
	}

	/**
	 * @priority MONITOR
	 */
	public function onDamage(EntityDamageByEntityEvent $event) : void{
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
	 */
	public function onMotion(EntityMotionEvent $event) : void{
		$entity = $event->getEntity();
		if($entity instanceof Player){
			$nowNs = hrtime(true);
			$session = $this->sessions->get($entity);
			$session?->getVelocity()->record($event->getVector(), $nowNs);
			$session?->getMovementChecks()?->recordMotion($event->getVector(), $nowNs);
			if($this->profiler->isEnabled()){
				$this->profiler->record("velocity", hrtime(true) - $nowNs);
			}
		}
	}
}
