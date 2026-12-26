<?php

declare(strict_types=1);

namespace cairn\tests\plugin;

use cairn\plugin\CairnConfig;
use cairn\tests\fixture\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CairnConfigTest extends TestCase{
	public function testFallDamageRestorationRequiresExplicitOptInOnUpgrade() : void{
		$data = Environment::settings();
		self::assertTrue(CairnConfig::fromArray($data)->restoreFallDamage);
		unset($data["restore-fall-damage"]);
		self::assertFalse(CairnConfig::fromArray($data)->restoreFallDamage);
		$data["restore-fall-damage"] = "true";
		$this->expectException(\InvalidArgumentException::class);
		CairnConfig::fromArray($data);
	}

	public function testNoFallBSettings() : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$defaults = CairnConfig::fromArray($data);
		self::assertTrue($defaults->noFallBEnabled);
		self::assertSame(1, $defaults->noFallB->alert);
		self::assertSame(0, $defaults->noFallB->cancel);
		self::assertSame(0, $defaults->noFallB->setback);
		self::assertSame(0, $defaults->noFallB->kick);

		$checks["no-fall-b"]["enabled"] = false;
		$data["checks"] = $checks;
		self::assertFalse(CairnConfig::fromArray($data)->noFallBEnabled);
		unset($checks["no-fall-b"]);
		$data["checks"] = $checks;
		self::assertEquals($defaults, CairnConfig::fromArray($data));
	}

	public function testDefaultMovementThresholds() : void{
		$config = CairnConfig::fromArray(Environment::settings());
		self::assertSame(2, $config->speed->setback);
		self::assertSame(1, $config->fly->setback);
		self::assertSame(1, $config->airJump->setback);
		self::assertSame(1, $config->jesus->setback);
		self::assertTrue($config->velocityAEnabled);
		self::assertTrue($config->velocityBEnabled);
		self::assertSame(0, $config->velocityA->setback);
		self::assertSame(0, $config->velocityB->setback);
		self::assertSame(0, $config->reach->setback);
		self::assertSame(0, $config->aimAssist->setback);
		self::assertFalse($config->profiling);
		self::assertTrue($config->inputRateEnabled);
		self::assertSame(0, $config->inputRate->cancel);
		self::assertSame(0, $config->inputRate->setback);
		self::assertSame(0, $config->inputRate->kick);
	}

	/** @return iterable<string, array{string, mixed}> */
	public static function invalidOptions() : iterable{
		yield "mistyped boolean" => ["enabled", "false"];
		yield "negative threshold" => ["kick", -1];
		yield "zero decay" => ["decay-interval", 0];
		yield "unknown option" => ["kik", 1];
		yield "fractional rate" => ["max-inputs-per-second", 1.1];
	}

	#[DataProvider("invalidOptions")]
	public function testInvalidSettings(string $name, mixed $value) : void{
		$data = Environment::settings();
		/** @var array<string, array<string, mixed>> $checks */
		$checks = $data["checks"];
		$checks["input-rate"][$name] = $value;
		$data["checks"] = $checks;
		$this->expectException(\InvalidArgumentException::class);
		CairnConfig::fromArray($data);
	}
}
