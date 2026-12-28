<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\core\CheckConfig;
use cairn\core\PlayerSession;
use cairn\core\ViolationPolicy;
use pocketmine\player\Player;

final class ViolationHandler{
	private ViolationPolicy $policy;

	public function __construct(SessionManager $sessions, \Logger $logger){
		$this->policy = new ViolationPolicy(
			$sessions->getConfig(...),
			static function(string $name, string $check, int $level, string $detail) use ($sessions) : void{
				$sessions->broadcastAlert(Chat::alert($name, $check, $level, $detail));
			},
			$logger->debug(...)
		);
	}

	public function getPolicy() : ViolationPolicy{
		return $this->policy;
	}

	public function handle(Player $player, PlayerSession $session, string $check, CheckConfig $rules, int $nowNs, string $detail = "") : bool{
		return $this->policy->handle(new AltayPlayer($player), $session, $check, $rules, $nowNs, $detail);
	}
}
