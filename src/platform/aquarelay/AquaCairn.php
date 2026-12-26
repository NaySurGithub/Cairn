<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use aquarelay\plugin\Plugin;
use cairn\plugin\CairnConfig;
use cairn\utils\Profiler;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use function is_array;
use function is_file;
use function is_string;

final class AquaCairn extends Plugin{
	private ?RelayListener $listener = null;
	private Profiler $profiler;

	public function onEnable() : void{
		$source = $this->getConfig() ?? throw new RuntimeException("Cairn config unavailable");
		$config = CairnConfig::fromArray($source->getAll());
		$this->profiler = new Profiler($config->profiling);
		$this->listener = $listener = new RelayListener($config, $this->profiler, $this->getServer()->getLogger(), $this->readPalettes());
		$this->registerEvent($listener);
		$this->registerCommand(RelayCommand::create($listener, $this->profiler, function() use ($source, $listener) : void{
			$source->reload();
			$config = CairnConfig::fromArray($source->getAll());
			$listener->reconfigure($config);
			$this->profiler->setEnabled($config->profiling);
			$this->profiler->reset();
		}));
		$this->getScheduler()->scheduleRepeating($listener->tick(...), 1);
	}

	public function onDisable() : void{
		if($this->listener !== null){
			$this->unregisterEvent($this->listener);
			$this->listener = null;
		}
	}

	/** @return array<string, BlockPalette> */
	private function readPalettes() : array{
		$file = $this->getDataFolder() . "/palettes.yml";
		if(!is_file($file)){
			return [];
		}
		$data = Yaml::parseFile($file);
		if(!is_array($data)){
			throw new InvalidArgumentException("Expected a mapping of backend names to block palettes");
		}
		$result = [];
		foreach($data as $name => $palette){
			if(!is_string($name) || !is_array($palette)){
				throw new InvalidArgumentException("Invalid backend palette entry");
			}
			$result[$name] = BlockPalette::fromArray($palette);
		}
		return $result;
	}
}
