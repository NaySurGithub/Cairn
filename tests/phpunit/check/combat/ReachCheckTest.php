<?php

declare(strict_types=1);

namespace cairn\tests\check\combat;

use cairn\check\combat\ReachCheck;
use cairn\core\combat\AttackFrame;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use function pack;
use function unpack;

final class ReachCheckTest extends TestCase{
	private SimulatedPlayer $player;
	private SimulatedPlayer $target;
	private SimulatedConnection $connection;
	private LatencyTracker $latency;
	private ReachCheck $reach;
	private int $id;
	private int $now = 2_000_000_000;

	private function input(int $tick, int $mode, Vector3 $eyes, int $now, ?int $interaction = null) : void{
		$packet = new SimulatedInput($tick, $mode, testPosition: $eyes, interaction: $interaction);
		$this->reach->recordInput(AttackFrame::fromInput($tick, InputPacket::read($packet), $now));
	}

	protected function setUp() : void{
		$this->player = new SimulatedPlayer("Tester");
		$this->target = new SimulatedPlayer("Target");
		$this->id = $this->target->getId();
		$this->connection = new SimulatedConnection($this->player);
		$this->latency = new LatencyTracker();
		$this->reach = new ReachCheck();
	}

	private function confirm(Vector3 $position) : void{
		$this->latency->getTransactions()->recordActor($this->id, $position);
		$this->latency->probe($this->connection->sendProbe(...), $this->now - 2_000_000_000);
		self::assertTrue($this->latency->acknowledge(($this->connection->probeId ?? 0) * 1000, $this->now));
		self::assertSame(2_000_000_000, $this->latency->getRttNs($this->now));
	}

	private function attack(int $mode = InputMode::MOUSE_KEYBOARD, ?Vector3 $previous = null, ?Vector3 $origin = null) : bool{
		$this->reach->reset();
		$eyes = $this->player->getEyePos();
		$this->input(10, $mode, $previous ?? $eyes, $this->now - 50_000_000);
		$this->input(11, $mode, $eyes, $this->now);
		$this->reach->recordAttack($this->id, $origin ?? $eyes, $this->now);
		return $this->reach->check(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now);
	}

	/** @return iterable<string, array{int, bool, float, bool}> */
	public static function boundaries() : iterable{
		foreach([InputMode::MOUSE_KEYBOARD, InputMode::TOUCHSCREEN, InputMode::GAME_PAD] as $mode){
			foreach([true, false] as $creative){
				$name = ($creative ? "creative" : "survival") . " mode $mode";
				yield "$name edge" => [$mode, $creative, 0.0, false];
				yield "$name inside" => [$mode, $creative, -0.0001, false];
				yield "$name outside" => [$mode, $creative, 0.0001, true];
			}
		}
	}

	#[DataProvider("boundaries")]
	public function testFloatBoundaryAtTwoSecondsRtt(int $mode, bool $creative, float $extra, bool $expected) : void{
		$this->player->creative = $creative;
		$wire = unpack("gpos", pack("g", ($creative ? 7.3 : 3.3) + $extra));
		if($wire === false || !is_float($wire["pos"])){
			self::fail();
		}
		$this->confirm(new Vector3(0, 65.621, $wire["pos"]));
		self::assertSame($expected, $this->attack($mode));
		self::assertStringContainsString("1 measured, 0 uncertain", $this->reach->getReport());
		self::assertFalse($this->reach->check(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now));
	}

	public function testRayAndTouchCanReachDifferentPoints() : void{
		$this->confirm(new Vector3(1.7, 65.621, 2.70008));
		$this->player->direction = new Vector3(0.6, 0, 0.8);
		self::assertTrue($this->attack());
		self::assertFalse($this->attack(InputMode::TOUCHSCREEN));
		$this->player->direction = new Vector3(0, 0, 1);
		self::assertFalse($this->attack());
	}

	public function testStationaryRayWithNegativeDirectionAndInvalidOrigin() : void{
		$this->confirm(new Vector3(-1.7, 65.621, -2.70008));
		$this->player->direction = new Vector3(-0.6, 1.0e-11, -0.8);
		self::assertTrue($this->attack());
		self::assertTrue($this->attack(origin: new Vector3(NAN, 65.62, 0)));
		self::assertTrue($this->attack(origin: new Vector3(0, 65.62, INF)));
		$this->player->direction = new Vector3(-1.0e-11, 0, -1.0);
		self::assertFalse($this->attack());
	}

	public function testEyeHeightAndHumanNetworkOffset() : void{
		$this->confirm(new Vector3(0, 65.621 + 1.62 + 3.0001, 0));
		self::assertTrue($this->attack());
		$this->player->eyes = new Vector3(0, 65.6201, 0);
		self::assertFalse($this->attack());
	}

	public function testCoordinatePrecisionFarFromSpawn() : void{
		$this->player->eyes = new Vector3(0, 65.62, 100000);
		$this->confirm(new Vector3(0, 65.621, 100003.3046875));
		self::assertFalse($this->attack());
		$this->player->eyes = new Vector3(0, 65.62, 99999.5);
		self::assertTrue($this->attack());
	}

	public function testIntermediateMovementAndAckInterpolation() : void{
		$far = new Vector3(0, 65.621, 4.5);
		$this->confirm($far);
		self::assertTrue($this->attack());
		$queue = $this->latency->getTransactions();
		$queue->recordActor($this->id, new Vector3(0, 65.621, 3.25));
		$queue->recordActor($this->id, $far);
		self::assertFalse($this->attack());
		$this->latency->probe($this->connection->sendProbe(...), $this->now);
		$probe = $this->connection->probeId ?? 0;
		$this->latency->probe($this->connection->sendProbe(...), $this->now + 500_000_000);
		self::assertFalse($this->attack());
		$this->now += 2_000_000_000;
		self::assertTrue($this->latency->acknowledge($probe * 1000, $this->now));
		self::assertFalse($this->attack());
		$this->now += 300_000_000;
		self::assertFalse($this->attack());
		$this->now += 200_000_000;
		self::assertTrue($this->latency->acknowledge(($this->connection->probeId ?? 0) * 1000, $this->now));
		$this->now += 300_000_000;
		self::assertTrue($this->attack());
	}

	public function testRecedingTargetAndMovementBetweenInputs() : void{
		$this->confirm(new Vector3(0, 65.621, 3.5));
		self::assertFalse($this->attack(previous: new Vector3(0, 65.62, 0.25)));
		self::assertFalse($this->attack(origin: new Vector3(0, 65.62, 0.25)));
		self::assertTrue($this->attack(origin: new Vector3(0, 65.62, 3.5)));
		$this->latency->getTransactions()->recordActor($this->id, new Vector3(0, 65.621, 4.6));
		self::assertTrue($this->attack());
	}

	/** @return iterable<string, array{int, int, float, bool}> */
	public static function delayedHits() : iterable{
		yield "500 ms round trip with retreat in flight" => [500, -50, 3.2, false];
		yield "500 ms round trip with late rendering" => [500, 500, 3.2, false];
		yield "200 ms round trip with late rendering" => [200, 500, 3.2, false];
		yield "fast replies with late rendering" => [40, 500, 3.2, false];
		yield "end of interpolation" => [40, 750, 3.2, false];
		yield "expired retreat" => [40, 751, 3.2, true];
		yield "always out of range" => [500, 500, 3.3001, true];
	}

	#[DataProvider("delayedHits")]
	public function testDelayedRetreat(int $rttMs, int $afterAckMs, float $firstZ, bool $flag) : void{
		$queue = $this->latency->getTransactions();
		$replies = [];
		$attackMs = 1000 + $rttMs + $afterAckMs;
		for($ms = 0; $ms <= $attackMs; $ms += 10){
			if(isset($replies[$ms])){
				self::assertTrue($this->latency->acknowledge($replies[$ms], $ms * 1_000_000));
			}
			if($ms % 100 === 0){
				$queue->recordActor($this->id, new Vector3(0, 65.621, $ms < 1000 ? $firstZ : 4.1));
				$this->latency->probe($this->connection->sendProbe(...), $ms * 1_000_000);
				$replies[$ms + $rttMs] = $this->connection->probeId ?? 0;
			}
		}
		$this->now = $attackMs * 1_000_000;
		self::assertSame($rttMs * 1_000_000, $this->latency->getRttNs($this->now));
		self::assertSame($flag, $this->attack());
		if(!$flag && $afterAckMs >= 500){
			self::assertStringContainsString("1 delayed", $this->reach->getReport());
		}
	}

	/** @return iterable<string, array{int, int, bool}> */
	public static function delivery() : iterable{
		yield "steady low latency" => [40_000_000, 40_000_000, true];
		yield "steady two seconds" => [2_000_000_000, 2_000_000_000, false];
		yield "sudden delay" => [40_000_000, 450_000_000, false];
	}

	#[DataProvider("delivery")]
	public function testSameRetreatUnderDifferentNetworkConditions(int $firstRtt, int $nextRtt, bool $flag) : void{
		$queue = $this->latency->getTransactions();
		$queue->recordActor($this->id, new Vector3(0, 65.621, 3.2));
		$this->latency->probe($this->connection->sendProbe(...), 0);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $firstRtt));
		$queue->recordActor($this->id, new Vector3(0, 65.621, 4.1));
		$this->latency->probe($this->connection->sendProbe(...), $firstRtt + 200_000_000);
		$this->now = $firstRtt + 200_000_000 + $nextRtt;
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->now));
		$this->now += 350_000_000;
		self::assertFalse($this->attack());
		self::assertStringContainsString($flag ? "1 delayed" : "0 delayed", $this->reach->getReport());
		$this->now += 450_000_000;
		self::assertSame($flag, $this->attack());
		self::assertStringContainsString($flag ? "1 measured, 1 uncertain" : "0 measured, 2 uncertain", $this->reach->getReport());
	}

	public function testDelayedPositionsDoNotCrossAHitboxChange() : void{
		$queue = $this->latency->getTransactions();
		$queue->recordActor($this->id, new Vector3(0, 65.621, 3.2));
		$queue->recordActor($this->id, new Vector3(0, 65.621, 4.1));
		$this->latency->probe($this->connection->sendProbe(...), 0);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 40_000_000));
		$queue->changes()->invalidateActor($this->id);
		$this->latency->probe($this->connection->sendProbe(...), 100_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 140_000_000));
		$this->now = 540_000_000;
		self::assertTrue($this->attack());
	}

	public function testInputBurstAfterStallKeepsTheLastOrigin() : void{
		$this->confirm(new Vector3(0, 65.621, 3.7));
		$eye = $this->player->getEyePos();
		$this->input(0, InputMode::MOUSE_KEYBOARD, $eye->add(0, 0, 0.6), $this->now - 450_000_000);
		for($tick = 1; $tick <= 8; ++$tick){
			$this->input($tick, InputMode::MOUSE_KEYBOARD, $eye, $this->now);
		}
		$this->reach->recordAttack($this->id, $eye, $this->now);
		self::assertFalse($this->reach->check(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now));
		self::assertStringContainsString("1000 ms history", $this->reach->getReport());
	}

	public function testStaleReplyWithNewInputsIsUncertain() : void{
		$this->now = 40_000_000;
		$this->latency->getTransactions()->recordActor($this->id, new Vector3(0, 65.621, 5));
		$this->latency->probe($this->connection->sendProbe(...), 0);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, $this->now));
		$this->now += 1_100_000_000;
		self::assertFalse($this->attack());
		self::assertStringContainsString("0 measured, 1 uncertain", $this->reach->getReport());
	}

	public function testMissingOrStaleState() : void{
		self::assertFalse($this->attack());
		$this->confirm(new Vector3(0, 65.621, 5));
		self::assertTrue($this->attack());
		$this->now += 1_000_000_001;
		self::assertFalse($this->attack());
		$this->latency->getTransactions()->reset(true);
		self::assertFalse($this->attack());
	}

	public function testDelayedRetreatCanMatchAnyOneOfTheReportedPositions() : void{
		$queue = $this->latency->getTransactions();
		$queue->recordActor($this->id, new Vector3(0, 65.621, 3.45));
		$this->latency->probe($this->connection->sendProbe(...), 0);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 40_000_000));
		$queue->recordActor($this->id, new Vector3(0, 65.621, 4.2));
		$this->latency->probe($this->connection->sendProbe(...), 100_000_000);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 140_000_000));
		$this->now = 540_000_000;
		$eyes = $this->player->getEyePos();
		$near = $eyes->add(0, 0, 0.25);
		foreach([[$eyes, $eyes, $eyes], [$near, $eyes, $eyes], [$eyes, $near, $eyes], [$eyes, $eyes, $near]] as $i => [$last, $input, $origin]){
			$this->reach->reset();
			$this->input(10, InputMode::MOUSE_KEYBOARD, $last, $this->now - 50_000_000);
			$this->input(11, InputMode::MOUSE_KEYBOARD, $input, $this->now);
			$this->reach->recordAttack($this->id, $origin, $this->now);
			self::assertSame($i === 0, $this->reach->check(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now));
		}
		self::assertStringContainsString("1 measured, 3 uncertain, 3 delayed", $this->reach->getReport());
	}

	public function testNoFlagAcrossModeChangeOrRemoval() : void{
		$this->confirm(new Vector3(0, 65.621, 5));
		$queue = $this->latency->getTransactions();
		$queue->changes()->gameMode = GameMode::CREATIVE;
		self::assertFalse($this->attack());
		$this->latency->probe($this->connection->sendProbe(...), $this->now);
		$this->now += 2_000_000_000;
		self::assertTrue($this->latency->acknowledge(($this->connection->probeId ?? 0) * 1000, $this->now));
		$this->now += 800_000_000;
		self::assertFalse($this->attack());
		$queue->recordActor($this->id, null);
		self::assertNull($queue->getActorBounds($this->id, $this->now));
	}

	public function testCorrectionOrHitboxChangeIsUncertain() : void{
		$this->confirm(new Vector3(0, 65.621, 5));
		$this->latency->getTransactions()->changes()->invalidateActor($this->id);
		self::assertFalse($this->attack());
		$this->reach->recordAttack($this->id, $this->player->getEyePos(), $this->now);
		$this->reach->reset();
		self::assertFalse($this->reach->check(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now));
	}

	public function testCreativeInteractionModeChangesAndDirectTouch() : void{
		$this->player->creative = true;
		$this->confirm(new Vector3(4.4, 65.621, 5.9001));
		$this->player->direction = new Vector3(0.6, 0, 0.8);
		$eyes = $this->player->getEyePos();
		$tick = 0;
		foreach([InputMode::MOUSE_KEYBOARD, InputMode::GAME_PAD, InputMode::TOUCHSCREEN] as $mode){
			foreach([InteractionMode::TOUCH, InteractionMode::CROSSHAIR] as $interaction){
				for($i = 0; $i < 2; ++$i){
					$this->input(++$tick, $mode, $eyes, $this->now, $interaction);
					$this->reach->recordAttack($this->id, $eyes, $this->now);
					self::assertSame($i === 1 && $interaction === InteractionMode::CROSSHAIR,
						$this->reach->check(new AltayPlayer($this->player), AltayPlayer::actor($this->target), $this->latency, $this->now));
				}
			}
		}
	}

	public function testModeMismatchAndSpectatorAreUncertain() : void{
		$this->latency->getTransactions()->changes()->gameMode = GameMode::SURVIVAL;
		$this->confirm(new Vector3(0, 65.621, 8.0));
		$this->latency->probe($this->connection->sendProbe(...), $this->now);
		$this->now += 2_000_000_000;
		self::assertTrue($this->latency->acknowledge(($this->connection->probeId ?? 0) * 1000, $this->now));
		$this->player->creative = true;
		self::assertFalse($this->attack());
		$this->player->creative = false;
		$this->player->spectator = true;
		self::assertFalse($this->attack());
		$this->player->spectator = false;
		self::assertTrue($this->attack());
	}
}
