<?php

declare(strict_types=1);

namespace cairn\check\combat;

use cairn\combat\aim\TargetBox;
use cairn\math\Angle;
use cairn\math\ViewRay;
use cairn\network\LatencyTracker;
use pocketmine\entity\Living;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\player\Player;

final class HitboxCheck{
	public const NAME = "hitbox-a";

	private const MAX_AGE_NS = 150_000_000;
	private const MAX_GAP_NS = 2_000_000_000;
	private const MAX_TURN = 20.0;
	private const EPSILON = 0.0001;

	private ?Vector3 $input = null;
	private ?Vector3 $previous = null;
	private int $sequence = 0;
	private int $clientTick = 0;
	private int $inputNs = 0;
	private int $mode = 0;
	private int $interaction = -1;
	private float $yaw = 0.0;
	private float $pitch = 0.0;
	private float $turn = 0.0;
	private bool $direct = false;
	private float $range = 0.0;
	private ?AxisAlignedBB $pending = null;
	private ?int $targetId = null;
	private int $lastMissNs = 0;
	private int $evidence = 0;
	private int $measured = 0;
	private int $misses = 0;
	private int $uncertain = 0;
	private float $excess = 0.0;

	public function reset() : void{
		if($this->pending !== null){
			++$this->uncertain;
		}
		$this->previous = $this->input = null;
		$this->pending = null;
		$this->targetId = null;
		$this->evidence = 0;
	}

	public function recordInput(int $sequence, PlayerAuthInputPacket $packet, int $nowNs) : bool{
		$position = $packet->getPosition();
		$mode = $packet->getInputMode();
		$interaction = $packet->getInteractionMode();
		$direct = $mode === InputMode::TOUCHSCREEN && $interaction !== InteractionMode::CROSSHAIR;
		$yaw = $packet->getYaw();
		$pitch = $packet->getPitch();
		if($direct){
			//a direct tap can land anywhere on screen. a missing interaction ray tells us nothing
			$rotation = $packet->getInteractRotation();
			if(($rotation->x === 0.0 && $rotation->y === 0.0) ||
				(Angle::distance($rotation->y, $yaw) < 0.001 && abs($rotation->x - $pitch) < 0.001)){
				$this->reset();
				return false;
			}
			$yaw = $rotation->y;
			$pitch = $rotation->x;
		}
		if(!is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z) ||
			!is_finite($yaw) || !is_finite($pitch) || abs($pitch) > 90.0){
			$this->reset();
			return false;
		}

		$failed = false;
		$turn = 0.0;
		if($this->input !== null){
			if($sequence !== $this->sequence + 1 || $packet->getTick() !== $this->clientTick + 1 ||
				$this->mode !== $mode || $interaction !== $this->interaction || $nowNs - $this->inputNs > self::MAX_AGE_NS ||
				$this->input->distanceSquared($position) > 2.25){
				$this->reset();
			}else{
				$turn = hypot(Angle::distance($this->yaw, $yaw), $pitch - $this->pitch);
				if($this->pending !== null){
					$failed = $this->confirm($this->pending, $this->input, $position, $turn, $nowNs);
				}
			}
		}
		$this->pending = null;
		$this->targetId = null;
		$this->previous = $this->input;
		$this->input = $position;
		$this->yaw = $yaw;
		$this->pitch = $pitch;
		$this->sequence = $sequence;
		$this->clientTick = $packet->getTick();
		$this->turn = $turn;
		$this->inputNs = $nowNs;
		$this->mode = $mode;
		$this->interaction = $interaction;
		$this->direct = $direct;
		return $failed;
	}

	public function recordAttack(Player $player, Living $target, LatencyTracker $latency, int $nowNs) : bool{
		$id = $target->getId();
		if($this->targetId !== null){
			if($id !== $this->targetId && $this->pending !== null){
				//the next rotation can't be attributed to either tap
				$this->pending = null;
				++$this->uncertain;
			}
			return false;
		}
		$this->targetId = $id;
		++$this->uncertain;
		$input = $this->input;
		$previous = $this->previous;
		$probe = $latency->getLastConfirmedSendNs($nowNs);
		if($input === null || $previous === null || $this->turn > self::MAX_TURN || $nowNs - $this->inputNs > self::MAX_AGE_NS ||
			$probe === null || $nowNs - $probe > 3_000_000_000 || $latency->getReachWindowNs($nowNs) === null ||
			$player === $target || $player->isSpectator() || $player->isRiding()){
			return false;
		}

		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$mode = $state->getGameMode();
		$creative = $player->isCreative(true);
		if($mode === GameMode::SPECTATOR || $mode === GameMode::SURVIVAL_VIEWER || $mode === GameMode::CREATIVE_VIEWER ||
			($mode !== null && $mode !== GameMode::DEFAULT && ($mode === GameMode::CREATIVE) !== $creative)){
			return false;
		}
		$margin = match($this->mode){
			InputMode::MOUSE_KEYBOARD => 0.10,
			InputMode::GAME_PAD => 0.12,
			InputMode::TOUCHSCREEN => $this->direct ? 0.18 : 0.12,
			default => null
		};
		$eyes = $player->getEyePos();
		$point = $state->getActorPosition($id);
		if($margin === null || $point === null || $queue->getSentActor($id) === null ||
			$eyes->distanceSquared($input) > 1.0 || $eyes->distanceSquared($previous) > 4.0){
			return false;
		}
		$this->range = ($creative ? 7.0 : 3.0) + $margin;
		$box = TargetBox::relative($target, $point, $eyes, $previous, $input, $margin);
		$allowance = self::EPSILON + deg2rad($this->turn) * $this->range;
		if(ViewRay::expansion($box, $this->yaw, $this->pitch) > $allowance){
			if(!TargetBox::includeHistory($box, $point, $queue, $id, $nowNs)){
				return false;
			}
			$distanceSquared = max(0.0, $box->minX, -$box->maxX) ** 2 + max(0.0, $box->minY, -$box->maxY) ** 2 +
				max(0.0, $box->minZ, -$box->maxZ) ** 2;
			if($distanceSquared < 0.1225 || $distanceSquared > $this->range ** 2 || !ViewRay::isForward($box, $this->yaw, $this->pitch)){
				return false;
			}
			if(ViewRay::expansion($box, $this->yaw, $this->pitch) > $allowance){
				--$this->uncertain;
				$this->pending = $box;
				return true;
			}
		}
		--$this->uncertain;
		++$this->measured;
		$this->evidence = max(0, $this->evidence - 1);
		return false;
	}

	private function confirm(AxisAlignedBB $box, Vector3 $from, Vector3 $to, float $turn, int $nowNs) : bool{
		if($turn > self::MAX_TURN){
			++$this->uncertain;
			return false;
		}
		if(!$from->equals($to)){
			$box = $box->addCoord($from->x - $to->x, $from->y - $to->y, $from->z - $to->z);
		}
		//the arc length bounds displacement of any point along a ray within interaction range
		$excess = ViewRay::expansion($box, $this->yaw, $this->pitch) - deg2rad(max($turn, $this->turn)) * $this->range;
		++$this->measured;
		if($excess <= self::EPSILON){
			$this->evidence = max(0, $this->evidence - 1);
			return false;
		}
		if($nowNs - $this->lastMissNs > self::MAX_GAP_NS){
			$this->evidence = 0;
		}
		$this->lastMissNs = $nowNs;
		$this->excess = $excess;
		++$this->misses;
		$this->evidence += $excess >= 0.1 ? 2 : 1;
		if($this->evidence < 6){
			return false;
		}
		$this->evidence = 0;
		return true;
	}

	public function getMeasurement() : string{
		return sprintf("%.5f blocks outside", $this->excess);
	}

	public function getReport() : string{
		return sprintf("%d measured, %d misses, %d uncertain, %d/6 evidence, last %.5f blocks",
			$this->measured, $this->misses, $this->uncertain, $this->evidence, $this->excess);
	}
}
