<?php

declare(strict_types=1);

namespace cairn;

use cairn\movement\velocity\VelocityMeasurement;
use cairn\network\TransactionTask;
use cairn\player\SessionManager;
use cairn\player\ViolationHandler;
use cairn\plugin\CairnCommand;
use cairn\plugin\CairnConfig;
use cairn\plugin\listener\BlockListener;
use cairn\plugin\listener\CombatListener;
use cairn\plugin\listener\PacketListener;
use cairn\plugin\listener\PlayerListener;
use cairn\plugin\listener\TransactionListener;
use cairn\utils\Profiler;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;

final class Cairn extends PluginBase{
	private CairnCommand $command;
	private SessionManager $sessions;

	protected function onEnable() : void{
		$config = CairnConfig::fromArray($this->getConfig()->getAll());
		$this->sessions = $sessions = new SessionManager($config);
		$profiler = new Profiler($config->profiling);
		$violations = new ViolationHandler($sessions, $this->getLogger());
		$this->command = new CairnCommand($sessions, $profiler, function() use ($sessions, $profiler) : void{
			$this->reloadConfig();
			$config = CairnConfig::fromArray($this->getConfig()->getAll());
			$sessions->reconfigure($config);
			$profiler->setEnabled($config->profiling);
			$profiler->reset();
		});

		$manager = $this->getServer()->getPluginManager();
		$transactions = new TransactionTask($sessions, $profiler);
		$this->getScheduler()->scheduleRepeatingTask($transactions, 1);
		$manager->registerEvents(new TransactionListener($sessions, $transactions, $profiler), $this);
		$manager->registerEvents(new PlayerListener($sessions, $profiler), $this);
		$manager->registerEvents(new PacketListener($sessions, $violations, $profiler), $this);
		$manager->registerEvents(new CombatListener($sessions, $violations, $profiler, $this->getLogger()), $this);
		$manager->registerEvents(new BlockListener($sessions, $profiler, $violations), $this);
		foreach($this->getServer()->getOnlinePlayers() as $player){
			$sessions->add($player);
		}
	}

	protected function onDisable() : void{
		unset($this->command, $this->sessions);
	}

	public function getLastVelocityMeasurement(Player $player) : ?VelocityMeasurement{
		return $this->sessions->get($player)?->getVelocityChecks()?->getLastMeasurement();
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		return $this->command->execute($sender, $args);
	}
}
