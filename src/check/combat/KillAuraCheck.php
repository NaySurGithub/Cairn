<?php

declare(strict_types=1);

namespace cairn\check\combat;

use cairn\combat\aim\TargetBox;
use cairn\math\Angle;
use cairn\network\LatencyTracker;
use pocketmine\entity\Living;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\player\Player;
use function abs;
use function array_key_first;
use function asin;
use function atan2;
use function cos;
use function count;
use function deg2rad;
use function hypot;
use function is_finite;
use function max;
use function rad2deg;
use function sin;
use function sprintf;

final class KillAuraCheck{
	public const NAME = "kill-aura-a";

	private const MAX_INPUT_AGE_NS = 150_000_000;
	private const MAX_ATTACK_GAP_NS = 2_000_000_000;
	private const REQUIRED_HITS = 4;
	private const MAX_TURN = 30.0;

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
	private float $margin = 0.0;
	private ?AxisAlignedBB $pending = null;
	/** @var array<int, AxisAlignedBB> */
	private array $targets = [];
	private ?Vector3 $confirmed = null;
	private float $angle = 0.0;
	private int $multi = 0;
	private int $multiEvidence = 0;
	private float $separation = 0.0;
	private int $targetCount = 0;
	private int $lastEvidenceNs = 0;
	private int $evidence = 0;
	private int $measured = 0;
	private int $outside = 0;
	private int $uncertain = 0;

	public function reset() : void{
		if($this->pending !== null){
			++$this->uncertain;
		}
		$this->input = $this->previous = null;
		$this->pending = null;
		$this->targets = [];
		$this->confirmed = null;
		$this->multiEvidence = $this->evidence = 0;
	}

	public function recordInput(int $sequence, PlayerAuthInputPacket $packet, int $nowNs) : bool{
		$position = $packet->getPosition();
		$yaw = $packet->getYaw();
		$pitch = $packet->getPitch();
		$mode = $packet->getInputMode();
		$interaction = $packet->getInteractionMode();
		$tick = $packet->getTick();
		if(!is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z) ||
			!is_finite($yaw) || !is_finite($pitch) || abs($pitch) > 90.0){
			$this->reset();
			return false;
		}

		if($this->evidence !== 0 && $nowNs - $this->lastEvidenceNs > self::MAX_ATTACK_GAP_NS){
			$this->evidence = $this->multiEvidence = 0;
		}
		$failed = false;
		$turn = 0.0;
		if($this->input !== null){
			if($sequence !== $this->sequence + 1 || $tick !== $this->clientTick + 1 || $mode !== $this->mode ||
				$interaction !== $this->interaction || $nowNs - $this->inputNs > self::MAX_INPUT_AGE_NS ||
				$this->input->distanceSquared($position) > 2.25){
				$this->reset();
			}else{
				$turn = hypot(Angle::distance($yaw, $this->yaw), $pitch - $this->pitch);
				if($this->pending !== null){
					$failed = $this->confirm($this->pending, $this->input, $position, $turn, $nowNs);
					$this->pending = null;
				}elseif($this->targets !== []){
					$this->decay();
				}
			}
		}
		$this->targets = [];
		$this->confirmed = null;
		$this->previous = $this->input;
		$this->input = $position;
		$this->sequence = $sequence;
		$this->clientTick = $tick;
		$this->inputNs = $nowNs;
		$this->mode = $mode;
		$this->interaction = $interaction;
		$this->yaw = $yaw;
		$this->pitch = $pitch;
		$this->turn = $turn;
		return $failed;
	}

	/** A candidate still needs the rotation after the attack. */
	public function recordAttack(Player $player, Living $target, LatencyTracker $latency, int $nowNs) : bool{
		//several transactions between the same two inputs only give us one pair of rotations
		$id = $target->getId();
		if(isset($this->targets[$id]) || count($this->targets) >= 4){
			return false;
		}
		++$this->uncertain;
		$input = $this->input;
		$previous = $this->previous;
		$probe = $latency->getLastConfirmedSendNs($nowNs);
		if($input === null || $previous === null || $this->turn > self::MAX_TURN || $nowNs - $this->inputNs > self::MAX_INPUT_AGE_NS ||
			$probe === null || $nowNs - $probe > 3_000_000_000 || $latency->getReachWindowNs($nowNs) === null ||
			$player->isSpectator() || $player->isRiding() || $player === $target){
			return false;
		}
		$queue = $latency->getTransactions();
		$gameMode = $queue->getConfirmed()->getGameMode();
		if($gameMode === GameMode::SPECTATOR || $gameMode === GameMode::SURVIVAL_VIEWER || $gameMode === GameMode::CREATIVE_VIEWER ||
			($gameMode !== null && $gameMode !== GameMode::DEFAULT && ($gameMode === GameMode::CREATIVE) !== $player->isCreative(true))){
			return false;
		}
		$this->margin = match($this->mode){
			InputMode::MOUSE_KEYBOARD => 12.0,
			InputMode::GAME_PAD => 18.0,
			//a tap can select a target anywhere on the screen
			InputMode::TOUCHSCREEN => $this->interaction === InteractionMode::CROSSHAIR ? 18.0 : 90.0,
			default => 180.0
		};
		$eyes = $player->getEyePos();
		if($this->margin >= 180.0 || $input->distanceSquared($eyes) > 1.0 || $previous->distanceSquared($eyes) > 4.0){
			return false;
		}
		//an aligned hit needs no history scan unless another target shares this frame
		$first = array_key_first($this->targets);
		if($first !== null && $this->confirmed !== null){
			if(!TargetBox::includeHistory($this->targets[$first], $this->confirmed, $queue, $first, $nowNs)){
				unset($this->targets[$first]);
			}
			$this->confirmed = null;
		}
		$point = $queue->getConfirmed()->getActorPosition($id);
		if($point === null || $queue->getSentActor($id) === null){
			return false;
		}
		$box = TargetBox::relative($target, $point, $eyes, $previous, $input, 0.15);
		$angle = $this->minimumAngle($box);
		if($first === null && $angle <= $this->margin + $this->turn){
			$this->confirmed = $point;
		}else{
			if(!TargetBox::includeHistory($box, $point, $queue, $id, $nowNs)){
				return false;
			}
			$angle = $this->minimumAngle($box);
		}
		if(!is_finite($angle)){
			return false;
		}
		--$this->uncertain;
		$this->targets[$id] = $box;
		if($angle <= $this->margin + $this->turn){
			++$this->measured;
			return false;
		}
		if($this->pending === null || $angle > $this->angle){
			$this->pending = $box;
			$this->angle = $angle;
		}
		return true;
	}

	private function decay() : void{
		$this->evidence = max(0, $this->evidence - 1);
		$this->multiEvidence = max(0, $this->multiEvidence - 1);
	}

	private function confirm(AxisAlignedBB $box, Vector3 $from, Vector3 $to, float $turn, int $nowNs) : bool{
		if($turn > self::MAX_TURN){
			++$this->uncertain;
			return false;
		}
		$moved = !$from->equals($to);
		if($moved){
			$box = $box->addCoord($from->x - $to->x, $from->y - $to->y, $from->z - $to->z);
			$this->angle = $this->minimumAngle($box);
		}
		++$this->measured;
		//either adjacent turn could have crossed the target between the two reported angles
		if($this->angle <= $this->margin + max($turn, $this->turn)){
			$this->decay();
			return false;
		}
		++$this->outside;
		$this->lastEvidenceNs = $nowNs;
		$this->targetCount = count($this->targets);
		$this->separation = 0.0;
		foreach($this->targets as $other){
			if($other === $this->pending){
				continue;
			}
			if($moved){
				$other = $other->addCoord($from->x - $to->x, $from->y - $to->y, $from->z - $to->z);
			}
			$this->separation = max($this->separation, self::separation($box, $other));
		}
		if($this->separation > 30.0 + $turn + $this->turn){
			++$this->multi;
			++$this->multiEvidence;
		}else{
			$this->multiEvidence = 0;
			$this->separation = 0.0;
		}
		if(++$this->evidence < self::REQUIRED_HITS && $this->multiEvidence < 3){
			return false;
		}
		$this->evidence = $this->multiEvidence = 0;
		return true;
	}

	//bound the horizontal gap between the two boxes using their circumscribed discs
	private static function separation(AxisAlignedBB $a, AxisAlignedBB $b) : float{
		$ax = $a->minX + $a->maxX;
		$az = $a->minZ + $a->maxZ;
		$bx = $b->minX + $b->maxX;
		$bz = $b->minZ + $b->maxZ;
		$ar = hypot($a->maxX - $a->minX, $a->maxZ - $a->minZ);
		$br = hypot($b->maxX - $b->minX, $b->maxZ - $b->minZ);
		$ad = hypot($ax, $az);
		$bd = hypot($bx, $bz);
		if($ad <= $ar || $bd <= $br){
			return 0.0;
		}
		$angle = atan2(abs($ax * $bz - $az * $bx), $ax * $bx + $az * $bz);
		return rad2deg($angle - asin($ar / $ad) - asin($br / $bd));
	}

	/** Lower bound on the angle from the view ray to any point in the box. */
	private function minimumAngle(AxisAlignedBB $box) : float{
		//a small step can carry the eyes through the target at point blank range
		if(max($box->minX, -$box->maxX, $box->minY, -$box->maxY, $box->minZ, -$box->maxZ) <= 0.35){
			return 0.0;
		}
		$x = ($box->minX + $box->maxX) * 0.5;
		$y = ($box->minY + $box->maxY) * 0.5;
		$z = ($box->minZ + $box->maxZ) * 0.5;
		$rx = ($box->maxX - $box->minX) * 0.5;
		$ry = ($box->maxY - $box->minY) * 0.5;
		$rz = ($box->maxZ - $box->minZ) * 0.5;
		$yaw = deg2rad($this->yaw);
		$pitch = deg2rad($this->pitch);
		$sy = sin($yaw);
		$cy = cos($yaw);
		$sp = sin($pitch);
		$cp = cos($pitch);

		//project the centre and half extents onto the camera axes
		$side = abs($x * $cy + $z * $sy);
		$sideRadius = $rx * abs($cy) + $rz * abs($sy);
		$flat = $z * $cy - $x * $sy;
		$flatRadius = $rz * abs($cy) + $rx * abs($sy);
		$up = abs($flat * $sp + $y * $cp);
		$upRadius = $flatRadius * abs($sp) + $ry * $cp;
		$far = ($flat + $flatRadius) * $cp - $y * $sp + $ry * abs($sp);
		//behind the eyes, the widest corner gives the smallest possible angle
		if($far < 0.0){
			return rad2deg(atan2(hypot($side + $sideRadius, $up + $upRadius), $far));
		}
		return rad2deg(atan2(hypot(max(0.0, $side - $sideRadius), max(0.0, $up - $upRadius)), $far));
	}

	public function getMeasurement() : string{
		return $this->separation > 0.0 ?
			sprintf("%d targets | %.1f deg apart | %.1f deg off target", $this->targetCount, $this->separation, $this->angle) :
			sprintf("%.1f deg off target | %d hits", $this->angle, self::REQUIRED_HITS);
	}

	public function getReport() : string{
		return sprintf("%d measured, %d outside view, %d uncertain, %d multi, %d/%d evidence", $this->measured, $this->outside,
			$this->uncertain, $this->multi, $this->evidence, self::REQUIRED_HITS);
	}
}
