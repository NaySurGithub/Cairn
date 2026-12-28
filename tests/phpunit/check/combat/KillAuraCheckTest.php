<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\KillAuraCheck;
use cairn\core\combat\AttackFrame;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\entity\Zombie;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\InputMode;
use function cos;
use function deg2rad;
use function sin;
use function spl_object_id;

final class KillAuraCheckTest extends TestCase{
	private SimulatedPlayer $player;
	private Living $target;
	private SimulatedConnection $connection;
	private LatencyTracker $latency;
	private KillAuraCheck $check;
	private int $sequence = 0;
	private int $now = 3_000_000_000;
	private int $mode = InputMode::MOUSE_KEYBOARD;

	protected function setUp() : void{
		$this->player = new SimulatedPlayer("Tester");
		$this->target = new SimulatedPlayer("Target");
		$this->connection = new SimulatedConnection($this->player);
		$this->latency = new LatencyTracker();
		$this->check = new KillAuraCheck();
	}

	private function confirm(Vector3 $position) : void{
		$this->latency->getTransactions()->recordActor($this->target->getId(), $position);
		$this->latency->probe($this->connection->sendProbe(...), $this->now - 2_000_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->now));
	}

	private function input(float $yaw = 0.0, float $pitch = 0.0, ?Vector3 $eyes = null) : bool{
		$this->now += 50_000_000;
		++$this->sequence;
		$packet = new SimulatedInput($this->sequence, $this->mode, $yaw, $pitch, $eyes ?? $this->player->getEyePos());
		return $this->check->recordInput(AttackFrame::fromInput($this->sequence, InputPacket::read($packet), $this->now));
	}

	private function attack() : bool{
		return $this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now);
	}

	public function testFirstAttackAfterIdleInputGapIsUncertain() : void{
		$this->confirm(new Vector3(0, 65.621, -2.5));
		$this->input();
		++$this->sequence;
		$this->input();
		self::assertFalse($this->attack());
		self::assertFalse($this->input());
		self::assertTrue($this->attack());
	}

	public function testGapAfterAlignedAttackDoesNotCarryThePreviousTarget() : void{
		$this->confirm(new Vector3(0, 65.621, 2.5));
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		++$this->sequence;
		self::assertFalse($this->input(180));
		self::assertFalse($this->attack());
		self::assertFalse($this->input(180));
		self::assertTrue($this->attack());
		self::assertStringContainsString("1 measured, 0 outside view, 1 uncertain", $this->check->getReport());
	}

	/** @return iterable<string, array{int, bool}> */
	public static function targets() : iterable{
		foreach([InputMode::MOUSE_KEYBOARD, InputMode::GAME_PAD, InputMode::TOUCHSCREEN] as $mode){
			yield "player mode $mode" => [$mode, true];
			yield "mob mode $mode" => [$mode, false];
		}
	}

	#[DataProvider("targets")]
	public function testBehindRequiresFourDistinctFramesAtTwoSecondsRtt(int $mode, bool $player) : void{
		$this->mode = $mode;
		if(!$player){
			$this->target = new class extends Zombie{
				public function __construct(){}
				public function __destruct(){}
				public function getId() : int{ return spl_object_id($this); }
				public function getSize() : EntitySizeInfo{ return new EntitySizeInfo(1.9, 0.6); }
			};
		}
		$this->confirm(new Vector3(0, $player ? 65.621 : 64, -2.5));
		$this->input();
		$this->input();
		for($i = 1; $i <= 8; ++$i){
			self::assertTrue($this->attack());
			self::assertFalse($this->attack());
			self::assertSame($i % 4 === 0, $this->input());
		}
		self::assertStringContainsString("8 measured, 8 outside view", $this->check->getReport());
		self::assertStringContainsString("deg off target", $this->check->getMeasurement());
	}

	public function testSeparatedTargetsInEitherOrderWithDuplicatePackets() : void{
		$second = new SimulatedPlayer("Second");
		$this->latency->getTransactions()->recordActor($second->getId(), new Vector3(0, 65.621, 2.5));
		$this->confirm(new Vector3(0, 65.621, -2.5));
		$this->input();
		$this->input();
		for($i = 1; $i <= 6; ++$i){
			$order = $i % 2 === 0 ? [$second, $this->target] : [$this->target, $second];
			foreach($order as $target){
				$this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor($target), $this->latency, $this->now);
				self::assertFalse($this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor($target), $this->latency, $this->now));
			}
			self::assertSame($i % 3 === 0, $this->input());
		}
		self::assertStringContainsString("2 targets", $this->check->getMeasurement());
		self::assertStringContainsString("6 multi", $this->check->getReport());
	}

	public function testAdjacentTargetsAndRealSwipes() : void{
		$second = new SimulatedPlayer("Second");
		$this->latency->getTransactions()->recordActor($second->getId(), new Vector3(-0.4, 65.621, 2.4));
		$this->confirm(new Vector3(0.4, 65.621, 2.4));
		$this->input();
		$this->input();
		for($i = 0; $i < 6; ++$i){
			$this->attack();
			$this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor($second), $this->latency, $this->now);
			self::assertFalse($this->input());
		}
		$this->latency = new LatencyTracker();
		$this->latency->getTransactions()->recordActor($second->getId(), new Vector3(0, 65.621, -2.4));
		$this->confirm(new Vector3(0, 65.621, 2.4));
		for($i = 0; $i < 6; ++$i){
			$yaw = $i % 2 === 0 ? 0.0 : 180.0;
			$this->input($yaw);
			$this->attack();
			$this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor($second), $this->latency, $this->now);
			self::assertFalse($this->input(180.0 - $yaw));
		}
		self::assertStringContainsString("0 multi", $this->check->getReport());
	}

	public function testGrazingRaysAtDifferentYawAndPitchAngles() : void{
		foreach([-180, -135, -90, -45, 0, 45, 90, 135, 180] as $yaw){
			foreach([-90, -65, -15, 0, 15, 65, 90] as $pitch){
				$this->check->reset();
				$this->latency = new LatencyTracker();
				$distance = 2.7 * cos(deg2rad($pitch));
				$point = $this->player->getEyePos()->add(-$distance * sin(deg2rad($yaw)), -2.7 * sin(deg2rad($pitch)), $distance * cos(deg2rad($yaw)));
				//the view ray hits a corner of the actual box, not its centre
				$this->confirm($point->add(0.3, 1.621 - 1.8, -0.3));
				$this->input($yaw, $pitch);
				$this->input($yaw, $pitch);
				self::assertFalse($this->attack());
			}
		}
		self::assertStringContainsString("63 measured, 0 outside view", $this->check->getReport());
	}

	public function testPointBlankAndSpectatorAreNotEvidence() : void{
		$this->confirm(new Vector3(0, 65.621, -0.7));
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		$this->input();
		$this->player->spectator = true;
		self::assertFalse($this->attack());
		self::assertStringContainsString("1 measured, 0 outside view, 1 uncertain", $this->check->getReport());
	}

	public function testPitchAndEyeHeight() : void{
		$this->confirm(new Vector3(0, 68.7, 1));
		$this->input();
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input(0, -60));
		$this->input(0, -60);
		self::assertFalse($this->attack());
		self::assertStringContainsString("0 outside view", $this->check->getReport());
	}

	public function testTurnAcrossYawWrapAndThroughTarget() : void{
		$this->confirm(new Vector3(0, 65.621, -2.5));
		$this->input(179);
		$this->input(-179);
		self::assertFalse($this->attack());
		$this->input(0);
		self::assertFalse($this->attack());
		$this->input(0);
		self::assertTrue($this->attack());
		self::assertFalse($this->input(180));
		self::assertStringContainsString("0 outside view", $this->check->getReport());
	}

	public function testSmallTurnAfterAttackCanExplainMiss() : void{
		$this->confirm(new Vector3(1.35, 65.621, 2.0));
		$this->input();
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input(-25));
		self::assertStringContainsString("0 outside view", $this->check->getReport());
		$this->input(-25);
		self::assertFalse($this->attack());
	}

	public function testAllowEyeMovementBeforeAndAfterHit() : void{
		$this->confirm(new Vector3(1.15, 65.621, 2.0));
		$shifted = new Vector3(0.65, 65.62, 0.0);
		$this->input(eyes: $shifted);
		$this->input();
		self::assertFalse($this->attack());
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input(eyes: $shifted));
		self::assertStringContainsString("0 outside view", $this->check->getReport());
	}

	public function testDirectTouchAllowsOffCentreTarget() : void{
		$this->mode = InputMode::TOUCHSCREEN;
		$this->confirm(new Vector3(2.5, 65.621, 0.5));
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		$this->mode = InputMode::GAME_PAD;
		$this->input();
		self::assertFalse($this->attack());
		$this->input();
		self::assertTrue($this->attack());
	}

	public function testPendingAndRecentMovementCoverCrossingTarget() : void{
		$this->confirm(new Vector3(0, 65.621, -2.5));
		$this->input();
		$this->input();
		$queue = $this->latency->getTransactions();
		$queue->recordActor($this->target->getId(), new Vector3(0, 65.621, 2.5));
		$queue->recordActor($this->target->getId(), new Vector3(0, 65.621, -2.5));
		self::assertFalse($this->attack());
		$this->confirm(new Vector3(0, 65.621, -2.5));
		$this->input();
		self::assertFalse($this->attack());
		$this->input();
		$queue->recordActor($this->target->getId(), null);
		self::assertFalse($this->attack());
		self::assertStringContainsString("2 measured, 0 outside view, 1 uncertain", $this->check->getReport());
	}

	public function testNoReplyLateReplyAndCorrection() : void{
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		$this->confirm(new Vector3(0, 65.621, -2.5));
		self::assertTrue($this->attack());
		$this->check->reset();
		self::assertFalse($this->input());
		for($i = 0; $i < 21; ++$i){
			$this->input();
		}
		self::assertFalse($this->attack());
		self::assertStringContainsString("0 outside view", $this->check->getReport());
	}

	public function testGapAndModeChangeDropPartialEvidence() : void{
		$this->confirm(new Vector3(0, 65.621, -2.5));
		$this->input();
		$this->input();
		for($i = 0; $i < 3; ++$i){
			self::assertTrue($this->attack());
			self::assertFalse($this->input());
		}
		self::assertTrue($this->attack());
		++$this->sequence;
		self::assertFalse($this->input());
		self::assertFalse($this->attack());
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input());
		self::assertStringContainsString("1/4 evidence", $this->check->getReport());
		$this->mode = InputMode::TOUCHSCREEN;
		$this->input();
		self::assertStringContainsString("0/4 evidence", $this->check->getReport());
	}
}
