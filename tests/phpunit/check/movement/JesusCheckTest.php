<?php

declare(strict_types=1);

namespace cairn\tests\check\movement;

use cairn\check\movement\JesusCheck;
use cairn\check\movement\MovementChecks;
use cairn\core\CairnConfig;
use cairn\core\network\LatencyTracker;
use cairn\core\state\EffectIds;
use cairn\platform\altay\AltayPlayer;
use cairn\tests\fixture\Environment;
use cairn\tests\fixture\SimulatedPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\block\Ice;
use pocketmine\block\Lava;
use pocketmine\block\Water;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class JesusCheckTest extends TestCase{
	private SimulatedPlayer $player;
	private MovementChecks $checks;
	private LatencyTracker $latency;
	private World&Stub $world;

	protected function setUp() : void{
		$this->world = $this->createStub(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$this->world->method("isChunkLoaded")->willReturn(true);
		$this->player = new SimulatedPlayer("Tester", $this->world);
		$this->player->grounded = false;
		$this->checks = new MovementChecks(true, true, true, true);
		$this->latency = new LatencyTracker();
	}

	/** @return iterable<string, array{string, bool}> */
	public static function traces() : iterable{
		foreach(["water", "lava", "small oscillations", "grounded", "batched"] as $case){
			yield $case => [$case, true];
		}
		foreach(["shore", "ice", "obstruction", "submerged", "bobbing", "swimming", "vehicle", "flight", "creative",
			"stationary", "brief", "motion", "boost", "levitation", "unknown", "no reply", "unconfirmed", "disabled"] as $case){
			yield $case => [$case, false];
		}
	}

	#[DataProvider("traces")]
	public function testSurfaceWithTwoSecondRtt(string $case, bool $expected) : void{
		$liquid = $case === "lava" ? $this->createStub(Lava::class) : $this->createStub(Water::class);
		$air = (new \ReflectionClass(Air::class))->newInstanceWithoutConstructor();
		$solid = $this->createStub(Ice::class);
		$this->world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use ($case, $liquid, $air, $solid) : Block{
			if($y >= 64){
				return $case === "obstruction" && $y === 64 ? $solid : $air;
			}
			return ($case === "shore" && $z < 0) || $case === "ice" ? $solid : $liquid;
		});
		if($case === "disabled"){
			$this->checks = new MovementChecks(true, true, true, false);
		}
		$this->player->grounded = $case === "grounded" || $case === "ice";
		$this->player->riding = $case === "vehicle";
		$this->player->allowTestFlight = $case === "flight";
		$this->player->creative = $case === "creative";
		$this->player->testSwimming = $case === "swimming";
		$queue = $this->latency->getTransactions();
		if($case === "levitation"){
			$queue->changes()->effects[EffectIds::LEVITATION] = ["amplifier" => 0, "expires" => null];
		}
		$id = $this->latency->beginProbe(0);
		self::assertNotNull($id);
		if($case !== "no reply"){
			self::assertTrue($this->latency->acknowledge($id, 2_000_000_000));
		}
		if($case === "boost"){
			$this->checks->boost(-1, 25);
		}elseif($case === "motion"){
			$this->checks->recordMotion(new Vector3(0.1, 0.4, 0), 2_000_000_000);
		}elseif($case === "unconfirmed"){
			for($x = -2; $x < 6; ++$x){
				$queue->changes()->setBlock($x, 63, 0, 1, 2);
			}
			$this->latency->beginProbe(2_000_000_000);
		}elseif($case === "unknown"){
			$queue->changes()->clearBlocks = true;
		}
		$alerts = [];
		$view = new AltayPlayer($this->player);
		for($tick = 0; $tick <= 19; ++$tick){
			$this->player->feet->x = $case === "stationary" ? 0.0 : $tick * 0.21;
			$this->player->feet->y = match($case){
				"submerged" => 63.7,
				"brief" => $tick < 12 ? 63.7 : 64.0,
				"bobbing" => 63.95 + ($tick % 4) * 0.03,
				"small oscillations" => 63.98 + ($tick % 2) * 0.02,
				default => 64.0
			};
			$now = 2_000_000_000 + ($case === "batched" ? 0 : $tick * 50_000_000);
			$result = $this->checks->recordInput($view, $this->latency, $tick, $now);
			if($result !== null){
				$alerts[] = $result;
			}
		}
		self::assertSame($expected ? [JesusCheck::NAME] : [], $alerts);
		if($expected){
			self::assertStringContainsString("blocks over liquid", $this->checks->getMeasurement(JesusCheck::NAME));
		}
	}

	public function testOlderConfigDefaultsToObservation() : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		unset($checks["jesus-a"]);
		$data["checks"] = $checks;
		$config = CairnConfig::fromArray($data);
		self::assertTrue($config->jesusEnabled);
		self::assertSame(1, $config->jesus->alert);
		self::assertSame(0, $config->jesus->setback);
		self::assertSame(0, $config->jesus->cancel);
		self::assertSame(0, $config->jesus->kick);
	}
}
