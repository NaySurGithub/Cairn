<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\command\builder\CommandBuilder;
use aquarelay\command\builder\CommandParam;
use aquarelay\command\Command;
use aquarelay\command\sender\CommandSender;
use aquarelay\player\Player;
use cairn\utils\Profiler;
use function array_shift;
use function hrtime;
use function implode;
use function in_array;
use function sprintf;
use function strcasecmp;
use function strtolower;

final class RelayCommand extends Command{
	private const ACTIONS = ["alerts", "info", "profile", "reload"];
	private const PERMISSIONS = ["cairn.command.alerts", "cairn.command.info", "cairn.command.profile", "cairn.command.reload"];

	private RelayListener $listener;
	private Profiler $profiler;
	/** @var \Closure() : void */
	private \Closure $reload;

	/** @param \Closure() : void $reload */
	public static function create(RelayListener $listener, Profiler $profiler, \Closure $reload) : self{
		$command = new self();
		$command->listener = $listener;
		$command->profiler = $profiler;
		$command->reload = $reload;
		return $command;
	}

	public function getBuilder() : CommandBuilder{
		return (new CommandBuilder("cairn", "Inspect Cairn sessions and timings", "/cairn <alerts|info|profile|reload>", permission: self::PERMISSIONS))
			->addOverload(CommandParam::enum("action", ["alerts", "reload"], enumName: "CairnAction"))
			->addOverload(CommandParam::enum("action", ["info"], enumName: "CairnInfo"), CommandParam::rawText("player"))
			->addOverload(CommandParam::enum("action", ["profile"], enumName: "CairnProfile"), CommandParam::enum("mode", ["on", "off", "reset"], true, "CairnProfileMode"));
	}

	/** @param list<string> $args */
	public function execute(CommandSender $sender, string $label, array $args) : bool{
		$action = strtolower(array_shift($args) ?? "");
		if(!in_array($action, self::ACTIONS, true)){
			$sender->sendMessage("/cairn alerts | info <player> | profile [on|off|reset] | reload");
			return true;
		}
		if(!$sender->hasPermission("cairn.command." . $action)){
			$sender->sendMessage("You don't have permission to use this command.");
			return true;
		}
		switch($action){
			case "alerts":
				$session = $sender instanceof Player ? $this->listener->getSession($sender) : null;
				$sender->sendMessage($session === null ? "Join a backend first." : ($session->core->toggleAlerts() ? "Cairn alerts on" : "Cairn alerts off"));
				break;
			case "info":
				$this->info($sender, implode(" ", $args));
				break;
			case "profile":
				$mode = strtolower($args[0] ?? "");
				if($mode === "on" || $mode === "off"){
					$this->profiler->setEnabled($mode === "on");
				}elseif($mode === "reset"){
					$this->profiler->reset();
				}
				$sender->sendMessage("Cairn profiler " . ($this->profiler->isEnabled() ? "on" : "off"));
				foreach($this->profiler->getReport() as $name => $line){
					$sender->sendMessage("$name | $line");
				}
				break;
			case "reload":
				try{
					($this->reload)();
					$sender->sendMessage("Cairn settings reloaded.");
				}catch(\InvalidArgumentException|\RuntimeException $e){
					$sender->sendMessage("Cairn reload failed. " . $e->getMessage());
				}
				break;
		}
		return true;
	}

	private function info(CommandSender $sender, string $name) : void{
		foreach($sender->getServer()->getOnlinePlayers() as $player){
			if(!$player instanceof Player || strcasecmp($name, $player->getName()) !== 0 || ($session = $this->listener->getSession($player)) === null){
				continue;
			}
			$core = $session->core;
			$now = hrtime(true);
			$rtt = $core->getLatency()->getRttNs($now);
			$sender->sendMessage($player->getName() . " | " . $session->backend->getName() . " | " .
				($rtt === null ? "Awaiting ACK" : sprintf("%.1f ms RTT", $rtt / 1_000_000)));
			foreach($core->getLevels($now) as $check => $level){
				$sender->sendMessage("$check | VL $level");
			}
			return;
		}
		$sender->sendMessage("No active Cairn session for that player.");
	}
}
