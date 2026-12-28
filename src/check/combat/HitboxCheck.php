<?php

declare(strict_types=1);

namespace cairn\check\combat;

use cairn\core\combat\AttackFrame;
use cairn\core\combat\TargetBox;
use cairn\core\combat\ViewRay;
use cairn\core\network\LatencyTracker;
use cairn\core\state\Actor;
use cairn\core\state\GameMode;
use cairn\core\state\Input;
use cairn\core\state\PlayerView;
use pocketmine\math\AxisAlignedBB;
use function deg2rad;
use function max;
use function sprintf;

final class HitboxCheck{
	public const NAME = "hitbox-a";

	private const MAX_GAP_NS = 2_000_000_000;
	private const MAX_TURN = 20.0;
	private const EPSILON = 0.0001;

	private ?AttackFrame $input = null;
	private ?AttackFrame $previous = null;
	private float $turn = 0.0;
	private float $range = 0.0;
	private float $expansion = 0.0;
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

	public function recordInput(?AttackFrame $frame) : bool{
		if($frame === null){
			$this->reset();
			return false;
		}
		//without evidence to invalidate, continuity only matters when an attack arrives
		$failed = false;
		$last = $this->input;
		if($last !== null && ($this->pending !== null || $this->evidence !== 0)){
			if(!$frame->follows($last)){
				$this->reset();
			}elseif($this->pending !== null){
				$failed = $this->confirm($this->pending, $last, $frame);
				$this->pending = null;
			}
		}
		$this->targetId = null;
		$this->previous = $this->input;
		$this->input = $frame;
		return $failed;
	}

	public function recordAttack(PlayerView $player, Actor $target, LatencyTracker $latency, int $nowNs) : bool{
		$id = $target->id;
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
		$frame = $this->input;
		$last = $this->previous;
		$probe = $latency->getLastConfirmedSendNs($nowNs);
		if($frame === null || $last === null || !$frame->follows($last) || $nowNs - $frame->timeNs > AttackFrame::MAX_AGE_NS ||
			$probe === null || $nowNs - $probe > 3_000_000_000 || $latency->getReachWindowNs($nowNs) === null ||
			$player->getId() === $target->id || $player->isSpectator() || $player->isRiding()){
			return false;
		}

		$turn = $frame->turnFrom($last);
		if($turn > self::MAX_TURN){
			return false;
		}
		$input = $frame->position;
		$previous = $last->position;
		$queue = $latency->getTransactions();
		$state = $queue->getConfirmed();
		$mode = $state->getGameMode();
		$creative = $player->isCreative(true);
		if($mode === GameMode::SPECTATOR || $mode === GameMode::SURVIVAL_VIEWER || $mode === GameMode::CREATIVE_VIEWER ||
			($mode !== null && $mode !== GameMode::DEFAULT && ($mode === GameMode::CREATIVE) !== $creative)){
			return false;
		}
		$margin = match($frame->mode){
			Input::MODE_MOUSE_KEYBOARD => 0.10,
			Input::MODE_GAME_PAD => 0.12,
			Input::MODE_TOUCHSCREEN => $frame->interaction === Input::INTERACTION_CROSSHAIR ? 0.12 : 0.18,
			default => null
		};
		$eyes = $player->getEyePos();
		$point = $state->getActorPosition($id);
		if($margin === null || $point === null || $queue->getSentActor($id) === null ||
			$eyes->distanceSquared($input) > 1.0 || $eyes->distanceSquared($previous) > 4.0){
			return false;
		}
		$range = ($creative ? 7.0 : 3.0) + $margin;
		$box = TargetBox::relative($target, $point, $eyes, $previous, $input, $margin);
		$allowance = self::EPSILON + deg2rad($turn) * $range;
		if(ViewRay::expansion($box, $frame->yaw, $frame->pitch) > $allowance){
			if(!TargetBox::includeHistory($box, $point, $queue, $id, $nowNs)){
				return false;
			}
			$distanceSquared = max(0.0, $box->minX, -$box->maxX) ** 2 + max(0.0, $box->minY, -$box->maxY) ** 2 +
				max(0.0, $box->minZ, -$box->maxZ) ** 2;
			if($distanceSquared < 0.1225 || $distanceSquared > $range ** 2 || !ViewRay::isForward($box, $frame->yaw, $frame->pitch)){
				return false;
			}
			$expansion = ViewRay::expansion($box, $frame->yaw, $frame->pitch);
			if($expansion > $allowance){
				--$this->uncertain;
				$this->pending = $box;
				$this->turn = $turn;
				$this->range = $range;
				$this->expansion = $expansion;
				return true;
			}
		}
		--$this->uncertain;
		++$this->measured;
		if($this->evidence > 0){
			--$this->evidence;
		}
		return false;
	}

	private function confirm(AxisAlignedBB $box, AttackFrame $last, AttackFrame $frame) : bool{
		$turn = $frame->turnFrom($last);
		if($turn > self::MAX_TURN){
			++$this->uncertain;
			return false;
		}
		$from = $last->position;
		$to = $frame->position;
		$expansion = $this->expansion;
		if(!$from->equals($to)){
			$box = $box->addCoord($from->x - $to->x, $from->y - $to->y, $from->z - $to->z);
			$expansion = ViewRay::expansion($box, $last->yaw, $last->pitch);
		}
		//the arc length bounds displacement of any point along a ray within interaction range
		$excess = $expansion - deg2rad(max($turn, $this->turn)) * $this->range;
		++$this->measured;
		if($excess <= self::EPSILON){
			$this->evidence = max(0, $this->evidence - 1);
			return false;
		}
		if($frame->timeNs - $this->lastMissNs > self::MAX_GAP_NS){
			$this->evidence = 0;
		}
		$this->lastMissNs = $frame->timeNs;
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
