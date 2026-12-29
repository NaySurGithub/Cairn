<?php

declare(strict_types=1);

namespace cairn\core;

use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\JesusCheck;
use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\check\movement\NoSlowCheck;
use cairn\check\movement\PhaseCheck;
use cairn\check\movement\SpeedCheck;
use cairn\check\movement\VelocityAxisCheck;
use cairn\core\state\CorrectablePlayer;
use cairn\core\state\PlayerView;
use cairn\core\state\Position;
use pocketmine\math\AxisAlignedBB;

final class ViolationPolicy{
	/**
	 * @param \Closure() : CairnConfig $config
	 * @param \Closure(string, string, int, string) : void $alert
	 * @param \Closure(string) : void $debug
	 */
	public function __construct(
		private \Closure $config,
		private \Closure $alert,
		private \Closure $debug
	){}

	public function preview(PlayerView $player, string $check, string $detail) : void{
		($this->debug)($player->getName() . " preliminary $check " . $detail);
		($this->alert)($player->getName(), $check, 0, $detail);
	}

	/** Returns whether the caller should cancel the action. */
	public function handle(PlayerView $player, PlayerSession $session, string $check, CheckConfig $rules, int $nowNs, string $detail = "") : bool{
		$config = ($this->config)();
		$tracker = $session->getViolations($check, $rules->decayIntervalNs);
		$level = $tracker->record($nowNs);

		if($rules->alert > 0 && $level >= $rules->alert && $tracker->shouldAlert($nowNs, $config->alertCooldownNs)){
			$message = $player->getName() . " failed $check (VL $level)";
			if($detail !== ""){
				$message .= " " . $detail;
			}
			($this->debug)($message);
			($this->alert)($player->getName(), $check, $level, $detail);
		}
		if($rules->kick > 0 && $level >= $rules->kick && $player->kick($config->kickMessage)){
			return true;
		}
		if($check === NoFallCheck::NAME || $check === NoFallMotionCheck::NAME){
			return false;
		}
		if($player instanceof CorrectablePlayer && $rules->setback > 0 && $level >= $rules->setback){
			$corrected = match($check){
				SpeedCheck::NAME, FlyCheck::NAME, AirJumpCheck::NAME, JesusCheck::NAME, PhaseCheck::NAME, NoSlowCheck::NAME,
				VelocityAxisCheck::HORIZONTAL, VelocityAxisCheck::VERTICAL =>
					$session->getMovementChecks()?->correct($player, $session->getLatency(), $check, $nowNs),
				default => $this->setBack($player, $session->getSetbackPosition())
			};
			if($corrected){
				($this->debug)("Set back " . $player->getName() . " for $check (VL $level)");
				return true;
			}
		}
		return $rules->cancel > 0 && $level >= $rules->cancel;
	}

	private function setBack(CorrectablePlayer $player, ?Position $position) : bool{
		if($position === null || !$position->isValid() || !$player->isConnected() || !$player->isAlive() || $player->isRiding()){
			return false;
		}
		$world = $position->getWorld();
		if($world !== $player->getPosition()->world || !$world->isInLoadedTerrain($position)){
			return false;
		}

		//blocks may have changed since we recorded the position
		$size = $player->getSize();
		$radius = $size->getWidth() / 2;
		$body = new AxisAlignedBB(
			$position->x - $radius, $position->y, $position->z - $radius,
			$position->x + $radius, $position->y + $size->getHeight(), $position->z + $radius
		);
		if($world->getBlockCollisionBoxes($body) !== [] || $world->getBlockCollisionBoxes($body->offsetCopy(0, -0.05, 0)) === []){
			return false;
		}
		return $player->teleport($position);
	}
}
