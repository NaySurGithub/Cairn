<?php

declare(strict_types=1);

namespace cairn\tests\fixture;

use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\player\Player;

final class SimulatedConnection extends NetworkSession{
	public ?int $probeId = null;
	public int $probes = 0;
	public bool $canSend = true;

	/** @var list<Vector3> */
	public array $resets = [];

	public function getResetCount() : int{
		return count($this->resets);
	}

	public function sendProbe(int $id) : bool{
		return $this->sendDataPacket(NetworkStackLatencyPacket::request($id));
	}

	public function syncMovement(Vector3 $pos, ?float $yaw = null, ?float $pitch = null, int $mode = MovePlayerPacket::MODE_NORMAL) : void{
		if($mode !== MovePlayerPacket::MODE_RESET){
			throw new \LogicException("Expected a movement reset");
		}
		$this->resets[] = $pos;
	}

	public function sendDataPacket(ClientboundPacket $packet, bool $immediate = false) : bool{
		if(!$packet instanceof NetworkStackLatencyPacket || !$packet->needResponse){
			throw new \LogicException("Expected a latency probe");
		}
		$this->probeId = $packet->timestamp;
		++$this->probes;
		return $this->canSend;
	}

	public function __construct(private Player $testPlayer){}

	public function getPlayer() : Player{
		return $this->testPlayer;
	}
}
