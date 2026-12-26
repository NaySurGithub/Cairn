<?php

declare(strict_types=1);

namespace cairn\violation;

use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\SpeedCheck;
use cairn\check\movement\VelocityAxisCheck;
use cairn\command\Chat;
use cairn\config\CheckConfig;
use cairn\player\PlayerSession;
use cairn\player\SessionManager;
use pocketmine\math\AxisAlignedBB;
use pocketmine\player\Player;
use pocketmine\world\Position;

final class ViolationHandler{
	public function __construct(
		private SessionManager $sessions,
		private \Logger $logger
	){}

	/** Returns whether the caller should cancel the action. */
	public function handle(Player $player, PlayerSession $session, string $check, CheckConfig $rules, int $nowNs, string $detail = "") : bool{
		$config = $this->sessions->getConfig();
		$tracker = $session->getViolations($check, $rules->decayIntervalNs);
		$level = $tracker->record($nowNs);

		if($rules->alert > 0 && $level >= $rules->alert && $tracker->shouldAlert($nowNs, $config->alertCooldownNs)){
			$message = $player->getName() . " failed $check (VL $level)";
			if($detail !== ""){
				$message .= " " . $detail;
			}
			$this->logger->debug($message);
			$this->sessions->broadcastAlert(Chat::alert($player->getName(), $check, $level, $detail));
		}
		if($rules->kick > 0 && $level >= $rules->kick && $player->kick($config->kickMessage)){
			return true;
		}
		if($rules->setback > 0 && $level >= $rules->setback){
			$corrected = match($check){
				SpeedCheck::NAME, FlyCheck::NAME, AirJumpCheck::NAME, VelocityAxisCheck::HORIZONTAL, VelocityAxisCheck::VERTICAL =>
					$session->getMovementChecks()?->correct($player, $session->getLatency(), $check, $nowNs),
				default => $this->setBack($player, $session->getSetbackPosition())
			};
			if($corrected){
				$this->logger->debug("Set back " . $player->getName() . " for $check (VL $level)");
				return true;
			}
		}
		return $rules->cancel > 0 && $level >= $rules->cancel;
	}

	private function setBack(Player $player, ?Position $position) : bool{
		if($position === null || !$position->isValid() || !$player->isConnected() || !$player->isAlive() || $player->isRiding()){
			return false;
		}
		$world = $position->getWorld();
		if($world !== $player->getWorld() || !$world->isInLoadedTerrain($position)){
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
