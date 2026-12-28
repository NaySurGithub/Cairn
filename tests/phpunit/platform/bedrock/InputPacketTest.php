<?php

declare(strict_types=1);

namespace cairn\tests\platform\bedrock;

use cairn\platform\bedrock\InputPacket;
use cairn\tests\fixture\SimulatedInput;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector2;
use pocketmine\network\mcpe\protocol\types\InputMode;

final class InputPacketTest extends TestCase{
	public function testSkippingMovementFlagsPreservesTapAndSubsequentReads() : void{
		$packet = new SimulatedInput(17, InputMode::TOUCHSCREEN, moveX: 1.0, jump: true,
			interactionRotation: new Vector2(10, 20), verticalCollision: true);
		$input = InputPacket::read($packet, readMovementFlags: false);
		self::assertNull($input->verticalContact);
		self::assertFalse($input->jumping);
		self::assertFalse($input->steering);
		self::assertSame(20.0, $input->interactionYaw);
		self::assertSame(10.0, $input->interactionPitch);

		$full = InputPacket::read($packet);
		self::assertTrue($full->verticalContact);
		self::assertTrue($full->jumping);
		self::assertTrue($full->steering);
	}
}
