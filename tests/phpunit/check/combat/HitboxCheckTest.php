<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\HitboxCheck;
use cairn\core\combat\AttackFrame;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;

final class HitboxCheckTest extends TestCase{
	private HitboxCheck $check;
	private SimulatedPlayer $player;
	private SimulatedPlayer $target;
	private LatencyTracker $latency;
	private SimulatedConnection $connection;
	private int $now = 3_000_000_000;
	private int $tick = 0;
	private int $mode = InputMode::MOUSE_KEYBOARD;
	private ?int $interaction = null;
	private ?Vector2 $tap = null;

	protected function setUp() : void{
		$this->check = new HitboxCheck();
		$this->player = new SimulatedPlayer("Tester");
		$this->target = new SimulatedPlayer("Target");
		$this->latency = new LatencyTracker();
		$this->connection = new SimulatedConnection($this->player);
	}

	private function confirm(float $x, float $y = 65.621, float $z = 2.5) : void{
		$this->latency->getTransactions()->recordActor($this->target->getId(), new Vector3($x, $y, $z));
		$this->latency->probe($this->connection->sendProbe(...), $this->now - 2_000_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->now));
	}

	private function input(float $yaw = 0.0, float $pitch = 0.0, ?Vector3 $eyes = null) : bool{
		$this->now += 50_000_000;
		++$this->tick;
		$packet = new SimulatedInput($this->tick, $this->mode, $yaw, $pitch, $eyes ?? $this->player->getEyePos(), interactionRotation: $this->tap, interaction: $this->interaction);
		return $this->check->recordInput(AttackFrame::fromInput($this->tick, InputPacket::read($packet), $this->now)?->forHitbox(InputPacket::read($packet)));
	}

	private function attack() : bool{
		return $this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now);
	}

	public function testFirstAttackAfterIdleInputGapIsUncertain() : void{
		$this->confirm(0.7);
		$this->input();
		++$this->tick;
		$this->input();
		self::assertFalse($this->attack());
		self::assertFalse($this->input());
		self::assertTrue($this->attack());
	}

	/** @return iterable<string, array{int, float, bool}> */
	public static function edges() : iterable{
		foreach([InputMode::MOUSE_KEYBOARD, InputMode::GAME_PAD, InputMode::TOUCHSCREEN] as $mode){
			$edge = $mode === InputMode::MOUSE_KEYBOARD ? 0.4 : 0.42;
			yield "grazing $mode" => [$mode, $edge, false];
			yield "outside $mode" => [$mode, -$edge - 0.02, true];
		}
	}

	#[DataProvider("edges")]
	public function testCrosshairEdgesAtTwoSecondsRtt(int $mode, float $x, bool $outside) : void{
		$this->mode = $mode;
		$this->interaction = InteractionMode::CROSSHAIR;
		$this->confirm($x);
		$this->input();
		$this->input();
		for($i = 1; $i <= 6; ++$i){
			self::assertSame($outside, $this->attack());
			self::assertFalse($this->attack());
			self::assertSame($outside && $i === 6, $this->input());
		}
		self::assertStringContainsString("6 measured", $this->check->getReport());
	}

	public function testVerticalAndCreativeAtDistance() : void{
		$this->player->creative = true;
		$this->confirm(0.0, 65.0, 6.0);
		$this->input();
		$this->input();
		for($i = 1; $i <= 3; ++$i){
			self::assertTrue($this->attack());
			self::assertSame($i === 3, $this->input());
		}
		self::assertStringContainsString("blocks outside", $this->check->getMeasurement());
	}

	public function testOffCentreTapAndMissingRay() : void{
		$this->mode = InputMode::TOUCHSCREEN;
		$this->confirm(1.0);
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		$this->tap = new Vector2(0, -22);
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		$this->tap = new Vector2(0, 8);
		$this->input();
		$this->input();
		for($i = 1; $i <= 3; ++$i){
			self::assertTrue($this->attack());
			self::assertSame($i === 3, $this->input());
		}
	}

	public function testSweepWrapAndChangingOrigin() : void{
		$this->confirm(0.65);
		$this->input(359);
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input(-13));
		self::assertFalse($this->attack());
		$this->input();
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input(eyes: new Vector3(0.35, 65.62, 0)));
		$this->input();
		self::assertFalse($this->attack());
		self::assertStringContainsString("0 misses", $this->check->getReport());
	}

	public function testVisibleHistoryCorrectionsAndInvalidation() : void{
		$this->confirm(1.0);
		$this->input();
		$this->input();
		$queue = $this->latency->getTransactions();
		$queue->recordActor($this->target->getId(), new Vector3(-1, 65.621, 2.5));
		self::assertFalse($this->attack());
		$this->input();
		$this->confirm(1.0);
		self::assertFalse($this->attack());
		$this->input();
		$queue->changes()->invalidateActor($this->target->getId());
		self::assertFalse($this->attack());
		$this->input();
		$queue->recordActor($this->target->getId(), null);
		self::assertFalse($this->attack());
		self::assertStringContainsString("0 misses", $this->check->getReport());
	}

	public function testStationaryConfirmationUsesTheHistoricalBox() : void{
		$this->confirm(1.0);
		$this->latency->getTransactions()->recordActor($this->target->getId(), new Vector3(0.45, 65.621, 2.5));
		$this->input();
		$this->input();
		self::assertTrue($this->attack());
		self::assertFalse($this->input());
		self::assertStringContainsString("1/6 evidence", $this->check->getReport());
		self::assertSame("0.04998 blocks outside", $this->check->getMeasurement());
	}

	public function testAmbiguousFramesNeverAddEvidence() : void{
		$this->input();
		$this->input();
		self::assertFalse($this->attack());
		$this->confirm(0.8);
		$this->input();
		self::assertTrue($this->attack());
		$this->check->recordAttack(new AltayPlayer($this->player), AltayPlayer::actor(new SimulatedPlayer("Other")), $this->latency, $this->now);
		self::assertFalse($this->input());
		self::assertTrue($this->attack());
		++$this->tick;
		self::assertFalse($this->input());
		$this->input();
		self::assertTrue($this->attack());
		$this->mode = InputMode::GAME_PAD;
		self::assertFalse($this->input());
		$this->input();
		self::assertTrue($this->attack());
		$this->check->reset();
		self::assertFalse($this->input());
		$this->now += 2_000_000_000;
		$this->input();
		self::assertFalse($this->attack());
		self::assertStringContainsString("0 misses", $this->check->getReport());
	}

	public function testBehindPointBlankAndOutOfReach() : void{
		foreach([-2.5, 0.15, 5.0] as $z){
			$this->latency = new LatencyTracker();
			$this->confirm(0.6, z: $z);
			$this->input();
			$this->input();
			self::assertFalse($this->attack());
		}
	}
}
