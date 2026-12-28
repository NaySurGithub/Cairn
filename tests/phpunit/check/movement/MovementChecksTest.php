<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\MovementChecks;
use cairn\check\movement\SpeedCheck;
use cairn\core\network\LatencyTracker;
use cairn\platform\altay\AltayPlayer;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedConnection;
use cairn\tests\fixture\SimulatedInput;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\block\Cobweb;
use pocketmine\block\Ladder;
use pocketmine\block\Slime;
use pocketmine\block\Water;
use pocketmine\data\bedrock\EffectIds;
use pocketmine\entity\Attribute;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\world\World;
use function max;

final class MovementChecksTest extends TestCase{
	private MovementChecks $checks;
	private LatencyTracker $latency;
	private SimulatedConnection $connection;
	private SimulatedPlayer $player;
	private Block $block;
	private bool $loaded = true;
	private bool $supported = false;

	protected function setUp() : void{
		$world = $this->createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturnCallback(fn() => $this->loaded);
		$world->method("isChunkLoaded")->willReturnCallback(fn() => $this->loaded);
		$this->block = $this->createStub(Air::class);
		$world->method("getBlockAt")->willReturnCallback(fn() => $this->block);
		$world->method("getCollisionBlocks")->willReturnCallback(fn() => $this->supported ? [$this->block] : []);
		$this->player = new SimulatedPlayer("Tester", $world);
		$this->connection = new SimulatedConnection($this->player);
		$this->checks = new MovementChecks(true, true, true);
		$this->latency = new LatencyTracker();
	}

	public function testStationaryPositionStillChecksSupportAndTiming() : void{
		$view = new AltayPlayer($this->player);
		$this->player->grounded = true;
		$feet = $view->getPosition();
		foreach([1, 2, 3, 4, 5, 6, 8] as $tick){
			$this->player->grounded = $tick !== 4;
			self::assertNull($this->checks->recordInput($view, $this->latency, $tick, $tick * 50_000_000, feet: $feet));
		}
		self::assertStringStartsWith("2 samples, 1 gaps,", $this->checks->getReport());
	}

	private function input(int $tick, float $dx, float $dy, bool $ground, ?int $nowNs = null) : ?string{
		$this->player->grounded = $ground;
		$this->player->feet->x += $dx;
		$this->player->feet->y += $dy;
		return $this->checks->recordInput(new AltayPlayer($this->player), $this->latency, $tick, $nowNs ?? $tick * 50_000_000);
	}

	/** @return iterable<string, array{float, float, bool, ?string}> */
	public static function traces() : iterable{
		yield "sprint" => [0.287, 0.0, true, null];
		yield "free fall" => [0.27, -1.0, false, null];
		yield "sustained ground speed" => [0.38, 0.0, true, SpeedCheck::NAME];
		yield "fast fall" => [0.55, -0.8, false, null];
		yield "fast horizontal flight" => [5.0196, 0.02, false, FlyCheck::NAME];
		yield "hover without movement events" => [0.0, 0.0, false, FlyCheck::NAME];
		yield "horizontal flight" => [0.25, 0.0, false, FlyCheck::NAME];
		yield "upward flight" => [0.1, 0.32, false, FlyCheck::NAME];
		yield "slow descent" => [0.27, -0.04, false, FlyCheck::NAME];
	}

	#[DataProvider("traces")]
	public function testTwoSecondRttAndBatchedInputs(float $dx, float $dy, bool $ground, ?string $expected) : void{
		foreach([false, true] as $burst){
			$this->checks->reset();
			$this->latency = new LatencyTracker();
			$replies = [];
			$results = [];
			for($tick = 0; $tick <= 160; ++$tick){
				$now = $tick * 50_000_000;
				if(isset($replies[$tick])){
					self::assertTrue($this->latency->acknowledge($replies[$tick], $now));
				}
				if($tick % 10 === 0){
					$this->latency->probe($this->connection->sendProbe(...), $now);
					$replies[$tick + 40] = ($this->connection->probeId ?? 0) * 1000;
				}
				//the connection stalls after tick 49, then 40 ordered inputs arrive at once
				$arrival = $burst && $tick >= 50 ? max($now, 4_450_000_000) : $now;
				$result = $this->input($tick, $dx, $dy, $ground, $arrival);
				if($result !== null && $tick >= 50){
					$results[$result] = true;
				}
			}
			self::assertSame(2_000_000_000, $this->latency->getRttNs($now));
			self::assertSame($expected === null ? [] : [$expected => true], $results);
		}
	}

	public function testSprintJumpChainsAndJumpBoost() : void{
		$tick = 0;
		foreach([0.42, 0.52, 0.72, 1.02] as $jump){
			$this->player->jump = $jump;
			for($i = 0; $i < 4; ++$i){
				self::assertNull($this->input($tick++, 0.29, 0, true));
				$y = 0.0;
				$dy = $jump;
				$dx = 0.49;
				while($y + $dy > 0.0){
					self::assertNull($this->input($tick++, $dx, $dy, false));
					$y += $dy;
					$dy = ($dy - 0.08) * 0.98;
					$dx = $dx * 0.91 + 0.026;
				}
				self::assertNull($this->input($tick++, $dx, -$y, true));
			}
		}
	}

	public function testJumpBoostRemovedDuringAscent() : void{
		$this->player->jump = 1.62;
		$dy = $this->player->jump;
		self::assertNull($this->input(0, 0, 0, true));
		for($tick = 1; $tick <= 40; ++$tick){
			if($tick === 2){
				$this->player->jump = 0.42;
				$this->checks->synchronize(80_000_000);
				$this->latency->probe($this->connection->sendProbe(...), 90_000_000);
				self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 100_000_000));
			}
			self::assertNull($this->input($tick, 0.31, $dy, false), "tick $tick");
			$dy = ($dy - 0.08) * 0.98;
		}
		self::assertNull($this->input($tick++, 0.25, 0, true));
		$results = [];
		for($i = 0; $i < 17; ++$i){
			$results[] = $this->input($tick++, 0, 0, false);
		}
		self::assertContains(FlyCheck::NAME, $results);
	}

	public function testShortEffectsInFlightAtTwoSecondsRtt() : void{
		foreach([EffectIds::LEVITATION, EffectIds::SLOW_FALLING, EffectIds::SPEED, EffectIds::JUMP_BOOST] as $id){
			$this->checks->reset();
			$this->latency = new LatencyTracker();
			$this->latency->getTransactions()->changes()->effects[$id] = ["amplifier" => 8, "expires" => 2_000_000_000];
			$this->latency->probe($this->connection->sendProbe(...), 0);
			self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_000_000_000));
			$dy = match($id){
				EffectIds::LEVITATION => 0.45,
				EffectIds::SLOW_FALLING => -0.07,
				EffectIds::JUMP_BOOST => 1.32,
				default => 0.0
			};
			for($tick = 40; $tick < 78; ++$tick){
				self::assertNull($this->input($tick, 0.56, $dy, $id === EffectIds::SPEED), "effect $id, tick $tick");
				if($id === EffectIds::JUMP_BOOST){
					$dy = ($dy - 0.08) * 0.98;
				}
			}
			$results = [];
			for(; $tick <= 125; ++$tick){
				$results[] = $this->input($tick, 0.56, 0, $id === EffectIds::SPEED);
			}
			self::assertContains($id === EffectIds::SPEED ? SpeedCheck::NAME : FlyCheck::NAME, $results);
		}
	}

	public function testGroundSupportAndSpecialBlocks() : void{
		$this->supported = true;
		for($tick = 0; $tick < 40; ++$tick){
			self::assertNull($this->input($tick, 0, 0, false));
		}
		$this->supported = false;
		$ladder = $this->createStub(Ladder::class);
		$ladder->method("canClimb")->willReturn(true);
		foreach([$ladder, (new \ReflectionClass(Slime::class))->newInstanceWithoutConstructor(), $this->createStub(Water::class), $this->createStub(Cobweb::class)] as $block){
			$this->block = $block;
			for($i = 0; $i < 80; ++$i){
				self::assertNull($this->input($tick++, 0.5, 0.2, false));
			}
		}
		$this->block = $this->createStub(Air::class);
		$this->block->method("getFrictionFactor")->willReturn(0.98);
		for($i = 0; $i < 30; ++$i){
			self::assertNull($this->input($tick++, 0.75, 0, true));
		}
	}

	public function testAuthorizedFlightVehiclesAndUnloadedChunks() : void{
		for($tick = 0; $tick <= 120; ++$tick){
			$this->player->creative = $tick < 40;
			$this->player->riding = $tick >= 40 && $tick < 80;
			$this->loaded = $tick < 80;
			self::assertNull($this->input($tick, 1.0, 0.6, false));
		}
	}

	public function testMotionAppliesAcrossAckAndEventuallyExpires() : void{
		$this->checks->recordMotion(new Vector3(0.7, 0.6, 0), 0);
		$this->latency->probe($this->connection->sendProbe(...), 1);
		for($tick = 0; $tick < 54; ++$tick){
			if($tick === 40){
				self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_000_000_001));
			}
			self::assertNull($this->input($tick, 0.65, 0.22, false));
		}
		$flags = [];
		for(; $tick < 100; ++$tick){
			$result = $this->input($tick, 0.65, 0.22, false);
			if($result !== null){
				$flags[$result] = true;
			}
		}
		self::assertSame([FlyCheck::NAME => true], $flags);
		for(; $tick < 110; ++$tick){
			$flags[] = $this->input($tick, 0.65, 0, true);
		}
		self::assertContains(SpeedCheck::NAME, $flags);
	}

	public function testCorrectionNeedsTheCoveringReply() : void{
		$this->latency->probe($this->connection->sendProbe(...), 0);
		$early = $this->connection->probeId ?? 0;
		$this->checks->synchronize(100_000_000);
		$this->latency->getTransactions()->changes()->correction = new Vector3(20, 85, 30);
		$this->latency->probe($this->connection->sendProbe(...), 500_000_000);
		self::assertTrue($this->latency->acknowledge($early, 2_000_000_000));
		for($tick = 40; $tick < 50; ++$tick){
			self::assertNull($this->input($tick, 2.0, 2.0, false));
		}
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_500_000_000));
		for(; $tick < 60; ++$tick){
			self::assertNull($this->input($tick, 0.28, 0, true));
		}
		self::assertStringContainsString("tracking", $this->checks->getReport());
	}

	public function testSlowFallingAndConfirmedMovementAttribute() : void{
		$batch = $this->latency->getTransactions()->changes();
		$batch->attributes[Attribute::MOVEMENT_SPEED] = 0.23;
		$batch->effects[EffectIds::SLOW_FALLING] = ["amplifier" => 0, "expires" => null];
		$this->latency->probe($this->connection->sendProbe(...), 0);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_000_000_000));
		for($tick = 40; $tick < 70; ++$tick){
			self::assertNull($this->input($tick, 0.49, 0, true));
		}
		for(; $tick < 100; ++$tick){
			self::assertNull($this->input($tick, 0.49, -0.08, false));
		}
	}

	public function testPacketListenerCancelsOnlyTheEnabledCheck() : void{
		foreach([SpeedCheck::NAME, FlyCheck::NAME, AirJumpCheck::NAME] as $name){
			$settings = Environment::settings();
			/** @var array<string, array<string, mixed>> $rules */
			$rules = $settings["checks"];
			$rules[$name]["cancel"] = 1;
			$rules[$name]["setback"] = 0;
			$rules[$name]["alert"] = 0;
			foreach([SpeedCheck::NAME, FlyCheck::NAME, AirJumpCheck::NAME] as $check){
				$rules[$check]["enabled"] = $name === $check;
			}
			$settings["checks"] = $rules;
			$plugin = Environment::enable($settings);
			try{
				(new PlayerJoinEvent($this->player, ""))->call();
				$this->player->grounded = false;
				$cancelled = 0;
				for($tick = 0; $tick < 32; ++$tick){
					$this->player->grounded = $name === SpeedCheck::NAME && $tick >= 16;
					$this->player->feet->x += 0.7;
					if($name === AirJumpCheck::NAME){
						$this->player->feet->y += [-0.2, -0.3, 0.42, 0.3332][$tick % 4];
					}
					$event = new DataPacketReceiveEvent($this->connection, new SimulatedInput($tick, InputMode::TOUCHSCREEN));
					$event->call();
					if($name === SpeedCheck::NAME && $tick < 16){
						self::assertFalse($event->isCancelled());
					}
					if($event->isCancelled()){
						++$cancelled;
					}
				}
				self::assertGreaterThan(0, $cancelled);
			}finally{
				Environment::disable($plugin);
			}
		}
	}

	public function testMomentumAfterLeavingIceAndLosingSpeed() : void{
		foreach([true, false] as $ice){
			$this->checks->reset();
			$this->block = $this->createStub(Air::class);
			$this->block->method("getFrictionFactor")->willReturn($ice ? 0.98 : 0.6);
			$this->player->speed = $ice ? 0.1 : 0.32;
			for($tick = 0; $tick < 12; ++$tick){
				self::assertNull($this->input($tick, 0.7, 0.0, true));
			}
			$this->block = $this->createStub(Air::class);
			$this->player->speed = 0.1;
			for($i = 0; $i < 25; ++$i){
				self::assertNull($this->input($tick++, 0.286 + 0.414 * 0.91 ** $i, -0.75, false));
			}
			$flags = [];
			for($i = 0; $i < 10; ++$i){
				$flags[] = $this->input($tick++, 0.65, 0, true);
			}
			self::assertContains(SpeedCheck::NAME, $flags);
		}
	}

	public function testMotionExpiresWhileStandingStill() : void{
		$this->checks->recordMotion(new Vector3(1.0, 0.5, 0), 0);
		$this->latency->probe($this->connection->sendProbe(...), 1);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_000_000_001));
		for($tick = 41; $tick < 66; ++$tick){
			self::assertNull($this->input($tick, 0, 0, true));
		}
		self::assertStringContainsString("tracking", $this->checks->getReport());
		for(; $tick < 69; ++$tick){
			self::assertNull($this->input($tick, 0.65, 0, true));
		}
		self::assertSame(SpeedCheck::NAME, $this->input($tick, 0.65, 0, true));
	}

	public function testTeleportAndMissingInputsDiscardPartialEvidence() : void{
		for($tick = 0; $tick < 4; ++$tick){
			self::assertNull($this->input($tick, 0.68, 0, true));
		}
		self::assertNull($this->input(40, 20, 10, false));
		self::assertNull($this->input(41, 5, 10, false));
		for($tick = 42; $tick < 45; ++$tick){
			self::assertNull($this->input($tick, 0.68, 0, true));
		}
		$this->checks->reset();
		self::assertNull($this->input(45, 80, 40, false));
		for($tick = 46; $tick < 65; ++$tick){
			self::assertNull($this->input($tick, 0.286, 0, true));
		}
		self::assertStringContainsString("1 gaps", $this->checks->getReport());
	}

	public function testFlightPermissionStillChecksGroundSpeed() : void{
		$this->player->allowTestFlight = true;
		for($tick = 0; $tick < 60; ++$tick){
			self::assertNull($this->input($tick, 0.25, 0.45, false));
		}
		$flags = [];
		for(; $tick < 70; ++$tick){
			$flags[] = $this->input($tick, 0.8, 0, true);
		}
		self::assertContains(SpeedCheck::NAME, $flags);
	}

	public function testTakeoffClearsGroundSpeedAndLandingDoesNotCount() : void{
		for($tick = 0; $tick < 4; ++$tick){
			self::assertNull($this->input($tick, 0.7, 0, true));
		}
		foreach([0.42, 0.3332, 0.248, 0.165, 0.083, 0.003, -0.075, -0.152, -0.228, -0.301, -0.374] as $dy){
			self::assertNull($this->input($tick++, 5.0, $dy, false));
		}
		//the landing segment, two settling inputs and three fresh ground samples
		for($i = 0; $i < 6; ++$i){
			self::assertNull($this->input($tick++, 0.7, $i === 0 ? -0.12 : 0, true));
		}
		self::assertSame(SpeedCheck::NAME, $this->input($tick, 0.7, 0, true));
	}

	public function testFloorChangeNeedsAcknowledgementBeforeHoverCanFlag() : void{
		$this->latency->getTransactions()->changes()->setBlock(-1, 63, 0, 0, 0);
		$this->latency->probe($this->connection->sendProbe(...), 0);
		for($tick = 0; $tick < 40; ++$tick){
			self::assertNull($this->input($tick, 0, 0, false));
		}
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_000_000_000));
		$this->latency->getTransactions()->changes()->setBlock(5, 63, 0, 0, 0);
		$results = [];
		for(; $tick < 70; ++$tick){
			$results[] = $this->input($tick, 0, 0, false);
		}
		self::assertContains(FlyCheck::NAME, $results);
	}

	public function testResumingFreeFallDoesNotTriggerFly() : void{
		$dy = 0.0;
		for($tick = 0; $tick < 24; ++$tick){
			if($tick === 12){
				$dy = 0.0;
			}
			self::assertNull($this->input($tick, 0.0, $dy, false));
			$dy = ($dy - 0.08) * 0.98;
		}

		//a sustained stop still belongs to fly
		for(; $tick < 30; ++$tick){
			self::assertNull($this->input($tick, 0.0, 0.0, false));
		}
		self::assertSame(FlyCheck::NAME, $this->input($tick, 0.0, 0.0, false));
	}

	public function testHigherJumpChangesTheApexForOnlyTheCurrentArc() : void{
		$fly = new FlyCheck();
		for($tick = 1; $tick <= 8; ++$tick){
			self::assertFalse($fly->record(0.42, $tick === 3 ? 0.9 : 0.42, false, 0.0));
		}
		$fly->reset();
		for($tick = 1; $tick <= 7; ++$tick){
			self::assertSame($tick === 7, $fly->record(0.42, 0.42, false, 0.0));
		}
	}

	public function testSpeedExcessCanOutlastTheConsecutiveSteps() : void{
		$speed = new SpeedCheck();
		self::assertFalse($speed->record(0.75 ** 2, 0.13, 0.0, 0.0));
		self::assertFalse($speed->record(0.29 ** 2, 0.13, 0.0, 0.0));
		self::assertFalse($speed->isWithinLimit());
		for($tick = 1; $tick <= 4; ++$tick){
			self::assertSame($tick === 4, $speed->record(0.31 ** 2, 0.13, 0.0, 0.0));
		}
	}

	public function testSpeedMomentumExpiresAfterSixteenLowerInputs() : void{
		$speed = new SpeedCheck();
		$speed->record(0.5 ** 2, 0.26, 0.0, 0.0);
		for($tick = 1; $tick <= 16; ++$tick){
			$speed->record(0.5 ** 2, 0.13, 0.0, 0.0);
			self::assertTrue($speed->isWithinLimit());
		}
		$speed->record(0.5 ** 2, 0.13, 0.0, 0.0);
		self::assertFalse($speed->isWithinLimit());
	}

	public function testRepeatedAirJumpsOnlyFlagAirJumpAfterTheGravityStep() : void{
		foreach([0.42, 0.52, 0.72] as $jump){
			$this->checks->reset();
			$this->player->jump = $jump;
			$tick = 0;
			self::assertNull($this->input($tick++, 0, 0, true));
			for($arc = 0; $arc < 8; ++$arc){
				$dy = $jump;
				for($i = 0; $i < ($arc % 2 === 0 ? 4 : 11); ++$i){
					$expected = $arc > 0 && $i === 1 ? AirJumpCheck::NAME : null;
					self::assertSame($expected, $this->input($tick++, 0.9, $dy, false));
					$dy = ($dy - 0.08) * 0.98;
				}
			}
			for($i = 0; $i < 25; ++$i){
				self::assertNull($this->input($tick++, 0.9, $dy, false));
				$dy = ($dy - 0.08) * 0.98;
			}
		}
	}

	public function testAirJumpClassificationIsIndependentOfEnforcement() : void{
		foreach([[true, false], [false, true], [true, true]] as [$fly, $airJump]){
			$this->checks = new MovementChecks(false, $fly, $airJump);
			for($tick = 0; $tick < 40; ++$tick){
				$dy = [0.42, 0.3332, 0.248136, 0.16477][$tick % 4];
				$result = $this->input($tick, 0, $dy, false);
				self::assertSame($airJump && $tick >= 5 && $tick % 4 === 1 ? AirJumpCheck::NAME : null, $result);
			}
			$flags = [];
			for(; $tick < 80; ++$tick){
				$flags[] = $this->input($tick, 0, 0, false);
			}
			self::assertSame($fly, in_array(FlyCheck::NAME, $flags, true));
			self::assertNotContains(AirJumpCheck::NAME, $flags);
		}
	}

	public function testAirJumpDuringBatchedFallAtTwoSecondsRtt() : void{
		$this->latency->probe($this->connection->sendProbe(...), 0);
		self::assertTrue($this->latency->acknowledge($this->connection->probeId ?? 0, 2_000_000_000));
		self::assertNull($this->input(40, 0, -0.5, false));
		for($tick = 41; $tick <= 80; ++$tick){
			$dy = match($tick){
				73 => 0.42,
				74 => 0.3332,
				default => -0.6
			};
			self::assertSame($tick === 74 ? AirJumpCheck::NAME : null, $this->input($tick, 0.2, $dy, false, 4_000_000_000));
		}
	}

	public function testAirJumpIsNotInferredFromAnIsolatedImpulse() : void{
		foreach(["ground", "support", "velocity", "correction", "pending floor", "water", "missed input", "unconfirmed"] as $case){
			$this->checks->reset();
			$this->latency = new LatencyTracker();
			$this->block = $this->createStub(Air::class);
			$this->supported = false;
			self::assertNull($this->input(0, 0, 0, true));
			self::assertNull($this->input(1, 0, -0.1, false));
			self::assertNull($this->input(2, 0, -0.2, $case === "ground"));
			if($case === "velocity"){
				$this->checks->recordMotion(new Vector3(0, 0.42, 0), 110_000_000);
			}elseif($case === "correction"){
				$this->checks->synchronize(110_000_000);
			}elseif($case === "support"){
				$this->supported = true;
			}elseif($case === "water"){
				$this->block = $this->createStub(Water::class);
			}elseif($case === "pending floor"){
				$this->latency->getTransactions()->changes()->setBlock(0, (int) $this->player->feet->y, 0, 0, 0);
			}
			self::assertNull($this->input(3, 0, 0.42, false));
			self::assertNull($this->input($case === "missed input" ? 5 : 4, 0, $case === "unconfirmed" ? 0.42 : 0.3332, false), $case);
		}
	}
}
