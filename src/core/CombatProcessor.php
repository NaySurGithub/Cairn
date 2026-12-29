<?php

declare(strict_types=1);

namespace cairn\core;

use cairn\check\combat\AimAssistCheck;
use cairn\check\combat\AutoClickerCheck;
use cairn\check\combat\HitboxCheck;
use cairn\check\combat\KillAuraCheck;
use cairn\check\combat\ReachCheck;
use cairn\core\state\Actor;
use cairn\core\state\PlayerView;
use pocketmine\math\Vector3;
use function hrtime;

final class CombatProcessor{
	/** @param \Closure(string) : void $debug */
	public function __construct(private ViolationPolicy $violations, private Profiler $profiler, private \Closure $debug){}

	/** @param (\Closure() : Vector3)|null $currentTarget */
	public function attack(PlayerView $attacker, PlayerSession $session, Actor $target, ?\Closure $currentTarget, CairnConfig $config, int $nowNs, bool $alreadyCancelled = false) : bool{
		if($session->getMovementChecks()?->getSetback()->awaitsPosition()){
			return true;
		}
		$cancel = false;
		//a hit during damage immunity is still a click. synthetic damage has no matching transaction
		$clientAttack = $session->consumeAttack($target->id, $nowNs) && !$attacker->isSpectator() && !$attacker->isRiding();
		if($clientAttack){
			$clicks = $session->getAutoClicker();
			$previous = $clicks?->getLastBlock();
			if($clicks !== null && $clicks->recordAttack($target->id, $nowNs) &&
				$this->violations->handle($attacker, $session, AutoClickerCheck::NAME, $config->autoClicker, $nowNs, $clicks->getMeasurement())){
				$cancel = true;
			}
			$aura = $session->getKillAura();
			if($aura !== null && $aura->recordAttack($attacker, $target, $session->getLatency(), $nowNs) &&
				$config->killAura->cancel > 0 && $session->getViolations(KillAuraCheck::NAME, $config->killAura->decayIntervalNs)->getLevel($nowNs) >= $config->killAura->cancel){
				$cancel = true;
			}
			$hitbox = $session->getHitbox();
			if($hitbox !== null && $hitbox->recordAttack($attacker, $target, $session->getLatency(), $nowNs) &&
				$config->hitbox->cancel > 0 && $session->getViolations(HitboxCheck::NAME, $config->hitbox->decayIntervalNs)->getLevel($nowNs) >= $config->hitbox->cancel){
				$cancel = true;
			}
			if($this->profiler->isEnabled()){
				$this->profiler->record("combat-input", hrtime(true) - $nowNs);
				if($clicks !== null && ($block = $clicks->getLastBlock()) !== null && $previous !== $block){
					($this->debug)($attacker->getName() . " click intervals [" . $block->getTrace() . "] " . $clicks->getReport());
				}
			}
		}
		$reach = $session->getReach();
		if($reach !== null && $reach->check($attacker, $target, $session->getLatency(), $nowNs) &&
			$this->violations->handle($attacker, $session, ReachCheck::NAME, $config->reach, $nowNs, $reach->getMeasurement())){
			$cancel = true;
		}
		if($alreadyCancelled && !$clientAttack){
			return $cancel;
		}
		if(!$alreadyCancelled){
			$session->recordAttack($target->id, $nowNs);
		}
		$aim = $session->getAimAssist();
		if($aim !== null){
			$probeNs = $session->getLatency()->getLastConfirmedSendNs($nowNs);
			$position = null;
			if($probeNs !== null && $nowNs - $probeNs <= 3_000_000_000){
				$state = $session->getTransactions()->getConfirmed();
				$position = $state->getActorPosition($target->id, $probeNs - 500_000_000);
				if($position === null){
					//stationary mobs may not send another position for several seconds
					$last = $state->getActorPosition($target->id);
					if($last !== null && $currentTarget !== null && $last->distanceSquared($currentTarget()) < 0.0001){
						$position = $last;
					}
				}
			}
			$flag = $aim->recordAttack($target, $position, $nowNs);
			if($this->profiler->isEnabled()){
				($this->debug)($attacker->getName() . " aim target=" . $target->id . ($position === null ? " unconfirmed " : " confirmed ") .
					$aim->getResponseReport() . " tick/error/turn" . $aim->takeResponseTrace());
			}
			$preview = $aim->takePreview();
			if(!$flag && $preview !== null && $config->aimAssist->alert === 1){
				$this->violations->preview($attacker, AimAssistCheck::NAME, $preview);
			}
			if($flag &&
				$this->violations->handle($attacker, $session, AimAssistCheck::NAME, $config->aimAssist, $nowNs, $aim->getMeasurement())){
				$cancel = true;
			}
		}
		if($this->profiler->isEnabled()){
			$this->profiler->record("attack", hrtime(true) - $nowNs);
		}
		return $cancel;
	}
}
