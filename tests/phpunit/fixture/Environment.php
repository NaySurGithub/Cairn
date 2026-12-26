<?php

declare(strict_types=1);

namespace cairn\tests\fixture;

use cairn\Cairn;
use pocketmine\event\HandlerListManager;
use pocketmine\plugin\PluginBase;
use pocketmine\plugin\PluginDescription;
use pocketmine\plugin\PluginLogger;
use pocketmine\plugin\PluginManager;
use pocketmine\scheduler\TaskScheduler;
use pocketmine\Server;
use pocketmine\utils\Config;
use Symfony\Component\Yaml\Yaml;

final class Environment{
	public const ROOT = __DIR__ . "/../../..";

	/** @return array<string, mixed> */
	public static function settings() : array{
		/** @var array<string, mixed> $data */
		$data = Yaml::parseFile(self::ROOT . "/resources/config.yml");
		return $data;
	}

	/** @param array<string, mixed> $settings */
	public static function enable(array $settings) : Cairn{
		$server = new class extends Server{
			private PluginManager $manager;

			public function __construct(){
				$this->manager = new PluginManager($this, null);
			}

			public function getPluginManager() : PluginManager{
				return $this->manager;
			}

			public function getOnlinePlayers() : array{
				return [];
			}
		};
		$config = new class($settings) extends Config{
			/** @param array<string, mixed> $values */
			public function __construct(private array $values){}

			public function getAll(bool $keys = false) : array{
				return $this->values;
			}
		};
		//skip server startup and supply only the dependencies used by the plugin
		$plugin = (new \ReflectionClass(Cairn::class))->newInstanceWithoutConstructor();
		/** @var array<string, mixed> $manifest */
		$manifest = Yaml::parseFile(self::ROOT . "/plugin.yml");
		foreach([
			"server" => $server,
			"scheduler" => new TaskScheduler("Cairn"),
			"description" => new PluginDescription($manifest),
			"config" => $config,
			"logger" => new PluginLogger(new \SimpleLogger(), "Cairn")
		] as $property => $value){
			(new \ReflectionProperty(PluginBase::class, $property))->setValue($plugin, $value);
		}
		$plugin->onEnableStateChange(true);
		return $plugin;
	}

	public static function disable(Cairn $plugin) : void{
		HandlerListManager::global()->unregisterAll($plugin);
		$plugin->getScheduler()->shutdown();
		$plugin->onEnableStateChange(false);
	}
}
