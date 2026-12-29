<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\core\Profiler;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat as F;
use function array_shift;
use function count;
use function hrtime;
use function implode;
use function in_array;
use function sprintf;
use function strtolower;

final class CairnCommand{
	/** @param \Closure() : void $reload */
	public function __construct(
		private SessionManager $sessions,
		private Profiler $profiler,
		private \Closure $reload
	){}

	private function usage(CommandSender $sender) : bool{
		Chat::send($sender, Chat::heading("Commands"));
		Chat::send($sender, Chat::row("/cairn alerts", "Toggle staff alerts", F::GOLD));
		Chat::send($sender, Chat::row("/cairn info <player>", "Inspect a session", F::AQUA));
		Chat::send($sender, Chat::row("/cairn profile [on|off|reset]", "Handler timings", F::LIGHT_PURPLE));
		Chat::send($sender, Chat::row("/cairn reload", "Apply settings", F::GREEN));
		return true;
	}

	/** @param string[] $args */
	public function execute(CommandSender $sender, array $args) : bool{
		$action = strtolower(array_shift($args) ?? "");
		if(!in_array($action, ["alerts", "info", "profile", "reload"], true)){
			return $this->usage($sender);
		}
		if(!$sender->hasPermission("cairn.command." . $action)){
			Chat::send($sender, Chat::error("You don't have permission to use this command."));
			return true;
		}

		switch($action){
			case "alerts":
				if($args !== []){
					return $this->usage($sender);
				}
				if(!$sender instanceof Player || ($session = $this->sessions->get($sender)) === null){
					Chat::send($sender, Chat::error("Run this command in game."));
					return true;
				}
				Chat::send($sender, Chat::toggle("Staff alerts", $session->toggleAlerts()));
				break;
			case "info":
				if($args === []){
					return $this->usage($sender);
				}
				$player = $sender->getServer()->getPlayerExact(implode(" ", $args));
				if($player === null || ($session = $this->sessions->get($player)) === null){
					Chat::send($sender, Chat::error("Player not found."));
					return true;
				}
				$nowNs = hrtime(true);
				$levels = $session->getLevels($nowNs);
				Chat::send($sender, Chat::heading($player->getName() . ($levels === [] ? F::GREEN . "  [Clean]" : "")));
				foreach($levels as $name => $level){
					Chat::send($sender, Chat::row(Chat::check($name), Chat::level($level)));
				}
				$latency = $session->getLatency();
				$rttNs = $latency->getRttNs($nowNs);
				$queue = $session->getTransactions();
				$ping = $rttNs === null ? F::GOLD . "No recent ACK" :
					sprintf("%.1f ms RTT, %.1f ms jitter", $rttNs / 1_000_000, $latency->getJitterNs($nowNs) / 1_000_000);
				Chat::send($sender, Chat::row("Network", $ping, F::MATERIAL_DIAMOND));
				Chat::send($sender, Chat::row("ACK", sprintf("%d pending, %d expired", $queue->getPendingCount(), $queue->getExpiredCount()), F::MATERIAL_DIAMOND));
				if(($aim = $session->getAimAssist()) !== null){
					Chat::send($sender, Chat::row("Aim", $aim->getReport(), F::LIGHT_PURPLE));
					Chat::send($sender, Chat::row("Tracking", $aim->getTrackingReport(), F::LIGHT_PURPLE));
					Chat::send($sender, Chat::row("Response", $aim->getResponseReport(), F::LIGHT_PURPLE));
				}
				if(($aura = $session->getKillAura()) !== null){
					Chat::send($sender, Chat::row("KillAura A", $aura->getReport(), F::MATERIAL_RESIN));
				}
				if(($hitbox = $session->getHitbox()) !== null){
					Chat::send($sender, Chat::row("Hitbox A", $hitbox->getReport(), F::MATERIAL_GOLD));
				}
				if(($clicks = $session->getAutoClicker()) !== null){
					Chat::send($sender, Chat::row("AutoClicker A", $clicks->getReport(), F::MATERIAL_EMERALD));
				}
				if(($reach = $session->getReach()) !== null){
					Chat::send($sender, Chat::row("Reach A", $reach->getReport(), F::RED));
				}
				if(($movement = $session->getMovementChecks()) !== null){
					Chat::send($sender, Chat::row("Movement", $movement->getReport() . ", " . $session->getIrregularInputs() . " irregular inputs", F::AQUA));
					Chat::send($sender, Chat::row("Corrections", $movement->getSetback()->getReport(), F::GOLD));
				}
				if(($velocity = $session->getVelocityChecks()) !== null){
					Chat::send($sender, Chat::row("Velocity", $velocity->getReport(), F::MATERIAL_DIAMOND));
				}
				break;
			case "profile":
				if(count($args) > 1){
					return $this->usage($sender);
				}
				switch(strtolower($args[0] ?? "")){
					case "on":
						$this->profiler->setEnabled(true);
						break;
					case "off":
						$this->profiler->setEnabled(false);
						break;
					case "reset":
						$this->profiler->reset();
						break;
					case "":
						break;
					default:
						return $this->usage($sender);
				}
				Chat::send($sender, Chat::toggle("Profiler", $this->profiler->isEnabled()));
				foreach($this->profiler->getReport() as $name => $line){
					Chat::send($sender, Chat::row(Chat::check($name), $line));
				}
				break;
			case "reload":
				if($args !== []){
					return $this->usage($sender);
				}
				try{
					($this->reload)();
					Chat::send($sender, Chat::heading(F::GREEN . "Reloaded" . F::GRAY . " / Violation levels cleared"));
				}catch(\InvalidArgumentException|\RuntimeException $e){
					Chat::send($sender, Chat::error("Reload failed. " . F::GRAY . "Kept previous settings. " . $e->getMessage()));
				}
				break;
		}
		return true;
	}
}
