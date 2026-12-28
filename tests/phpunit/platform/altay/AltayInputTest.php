<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\combat\AttackFrame;
use cairn\platform\altay\AltayInput;
use cairn\platform\bedrock\InputPacket;
use cairn\state\InputMode;
use cairn\state\InteractionMode;
use cairn\tests\fixture\SimulatedInput;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector2;

final class AltayInputTest extends TestCase{
	public function testFallContactIsIndependentOfVelocity() : void{
		$packet = new SimulatedInput(17, InputMode::TOUCHSCREEN, moveX: 1.0, jump: true,
			interactionRotation: new Vector2(10, 20), verticalCollision: true);
		self::assertEquals(InputPacket::read($packet), AltayInput::read($packet, true, false));
		self::assertEquals(InputPacket::read($packet, readMovementFlags: false), AltayInput::read($packet, false, false));
		$fall = AltayInput::read($packet, false, true);
		self::assertTrue($fall->verticalContact);
		self::assertFalse($fall->jumping);
		self::assertFalse($fall->steering);
		self::assertSame(20.0, $fall->interactionYaw);
		self::assertSame(10.0, $fall->interactionPitch);
	}

	public function testHitboxRayMatchesFullDecoder() : void{
		foreach([InputMode::MOUSE_KEYBOARD, InputMode::GAME_PAD, InputMode::TOUCHSCREEN] as $mode){
			foreach([InteractionMode::CROSSHAIR, InteractionMode::CLASSIC] as $interaction){
				$packet = new SimulatedInput(8, $mode, 5, 6, interactionRotation: new Vector2(10, 20), interaction: $interaction);
				$full = InputPacket::read($packet);
				$fast = AltayInput::read($packet, false, false);
				$ray = AttackFrame::fromInput(1, $full, 0)?->forHitbox($full);
				self::assertNotNull($ray);
				self::assertEquals($ray, AttackFrame::fromInput(1, $fast, 0)?->forHitbox($fast));
			}
		}
	}
}
