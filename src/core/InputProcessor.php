<?php

declare(strict_types=1);

namespace cairn\core;

use cairn\check\combat\AimAssistCheck;
use cairn\check\combat\HitboxCheck;
use cairn\check\combat\KillAuraCheck;
use cairn\check\InputRateCheck;
use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\JesusCheck;
use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoSlowCheck;
use cairn\check\movement\PhaseCheck;
use cairn\check\movement\SpeedCheck;
use cairn\check\movement\VelocityAxisCheck;
use cairn\core\combat\AttackFrame;
use cairn\core\state\CorrectablePlayer;
use cairn\core\state\Input;
use cairn\core\state\PlayerView;
use function hrtime;
use function sprintf;

final class InputProcessor{
	public function __construct(private ViolationPolicy $violations, private Profiler $profiler){}

	public function input(PlayerView $player, PlayerSession $session, Input $input, CairnConfig $config, int $nowNs, bool $movementKnown = true, bool $velocityKnown = true, bool $combat = true, bool $cancelMovement = true, bool $usingItemKnown = true, bool $fallKnown = true, bool $phaseOnly = false) : bool{
		$failed = $session->recordInput($input->tick, $nowNs);
		$movement = $session->getMovementChecks();
		if($movement !== null && !$movement->getSetback()->acceptsPosition($input->position)){
			$session->resetCombat();
			$session->getFallObservation()?->reset();
			return true;
		}
		$profile = $this->profiler->isEnabled();
		$latency = $session->getLatency();
		$sequence = $session->getInputSequence();
		if($profile){
			$this->profiler->record(InputRateCheck::NAME, hrtime(true) - $nowNs);
		}
		$cancel = ($failed && $this->violations->handle($player, $session, InputRateCheck::NAME, $config->inputRate, $nowNs)) ||
			$session->shouldCancelInput($nowNs);

		$velocity = $velocityKnown ? $session->getActiveVelocityChecks() : null;
		$feet = null;
		if($movement !== null && ($movementKnown || $phaseOnly)){
			if($cancel){
				$movement->discardInput();
			}else{
				if($profile){
					$startNs = hrtime(true);
				}
				if($velocity !== null){
					$feet = $player->getPosition();
				}
				$check = $movement->recordInput($player, $latency, $sequence, $nowNs, $usingItemKnown, $movementKnown, $feet);
				if($check !== null){
					//handling a violation may teleport the player or replace the session's checks
					$feet = null;
					$rules = match($check){
						SpeedCheck::NAME => $config->speed,
						AirJumpCheck::NAME => $config->airJump,
						FlyCheck::NAME => $config->fly,
						JesusCheck::NAME => $config->jesus,
						PhaseCheck::NAME => $config->phase,
						NoSlowCheck::NAME => $config->noSlow
					};
					if($this->violations->handle($player, $session, $check, $rules, $nowNs, $movement->getMeasurement($check)) && $cancelMovement){
						$cancel = true;
					}
					$velocity = $velocityKnown ? $session->getActiveVelocityChecks() : null;
				}
				if($profile){
					$this->profiler->record("movement-checks", hrtime(true) - $startNs);
				}
			}
		}

		if($velocity !== null){
			if($cancel){
				$velocity->discard();
			}else{
				if($profile){
					$startNs = hrtime(true);
				}
				foreach($velocity->recordInput($player, $input, $latency, $sequence, $nowNs, $feet) as $name => $detail){
					$rules = $name === VelocityAxisCheck::HORIZONTAL ? $config->velocityA : $config->velocityB;
					if($this->violations->handle($player, $session, $name, $rules, $nowNs, $detail) && $cancelMovement){
						$cancel = true;
					}
				}
				if($profile){
					$this->profiler->record("velocity-checks", hrtime(true) - $startNs);
				}
			}
		}

		$fall = $session->getFallObservation();
		if($cancel){
			$fall?->reset();
		}elseif(($result = $fall?->input($player, $latency, $input, $nowNs, $fallKnown)) !== null){
			[$check, $detail, $unreportedDrop] = $result;
			if($unreportedDrop !== null && $config->restoreFallDamage && $player instanceof CorrectablePlayer){
				$damage = $player->restoreFallDamage($unreportedDrop);
				if($damage !== null){
					$detail .= sprintf(", %.2f restored fall damage", $damage);
				}
			}
			$this->violations->handle($player, $session, $check, $check === NoFallCheck::NAME ? $config->noFallA : $config->noFallB, $nowNs, $detail);
		}

		if(!$movementKnown && !$phaseOnly){
			$movement?->discardInput();
		}

		if($cancel || !$combat || $player->isRiding()){
			$session->resetCombat();
			return $cancel;
		}
		$session->getAutoClicker()?->recordInput($sequence, $input->mode, $nowNs);
		$aura = $session->getKillAura();
		$hitbox = $session->getHitbox();
		$reach = $session->getReach();
		$frame = $aura !== null || $hitbox !== null || $reach !== null ? AttackFrame::fromInput($sequence, $input, $nowNs) : null;
		if($aura !== null && $aura->recordInput($frame)){
			//the attack was on the previous frame. never cancel the movement confirming it
			$this->violations->handle($player, $session, KillAuraCheck::NAME, $config->killAura, $nowNs, $aura->getMeasurement());
		}
		if($hitbox !== null && $hitbox->recordInput($frame?->forHitbox($input))){
			$this->violations->handle($player, $session, HitboxCheck::NAME, $config->hitbox, $nowNs, $hitbox->getMeasurement());
		}
		$reach?->recordInput($frame);
		$aim = $session->getAimAssist();
		if($aim !== null){
			if(!$usingItemKnown || $player->isUsingItem() || $session->hasCustomCamera()){
				$aim->reset();
				return $cancel;
			}
			if($profile){
				$startNs = hrtime(true);
			}
			$aim->recordInput($sequence, $input->mode, $input->yaw, $input->pitch, $input->position, $nowNs, $latency, $input->tick);
			if($profile){
				$this->profiler->record(AimAssistCheck::NAME, hrtime(true) - $startNs);
			}
		}
		return $cancel;
	}
}
