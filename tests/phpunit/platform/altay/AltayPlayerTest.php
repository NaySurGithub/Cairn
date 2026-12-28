<?php

declare(strict_types=1);

namespace cairn\tests\platform\altay;

use cairn\core\state\Size;
use cairn\platform\altay\AltayPlayer;
use cairn\platform\altay\AltayWorld;
use cairn\tests\fixture\SimulatedPlayer;
use cairn\tests\fixture\SimulatedWorld;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\player\Player;

final class AltayPlayerTest extends TestCase{
	public function testPoseAndScaleChangesReplaceTheSize() : void{
		$player = new class extends Player{
			public function __construct(){
				$this->id = 1;
			}

			public function __destruct(){
				//NOOP
			}
		};
		$standing = new EntitySizeInfo(1.8, 0.6);
		$player->size = $standing;
		$view = new AltayPlayer($player);
		$size = $view->getSize();
		self::assertSame($size, AltayPlayer::actor($player)->size);
		$player->size = new EntitySizeInfo(0.6, 0.6);
		self::assertEquals(new Size(0.6, 0.6), $view->getSize());
		$player->size = $standing->scale(2);
		self::assertEquals(new Size(3.6, 1.2), AltayPlayer::actor($player)->size);
		self::assertEquals(new Size(1.8, 0.6), $size);
	}

	public function testLivePositionAndIndependentSnapshots() : void{
		$world = new SimulatedWorld();
		$player = new SimulatedPlayer("Tester", $world);
		$view = new AltayPlayer($player);
		$before = $view->getPosition();
		$player->feet->x = 5.25;
		$after = $view->getPosition();
		self::assertSame(5.25, $after->x);
		self::assertSame(AltayWorld::from($world), $after->world);
		$after->x = 0;
		self::assertSame(5.25, $view->getPosition()->x);
		self::assertTrue($view->teleport($before));
		self::assertEquals(0, $view->getPosition()->x);
	}

	public function testFallExemptionsFollowEffectChanges() : void{
		$player = new SimulatedPlayer("Tester");
		$view = new AltayPlayer($player);
		$effects = $player->getEffects();
		self::assertTrue($view->allowsFallObservation());
		$effects->add(new EffectInstance(VanillaEffects::NIGHT_VISION()));
		foreach([VanillaEffects::LEVITATION(), VanillaEffects::JUMP_BOOST(), VanillaEffects::RESISTANCE()] as $effect){
			$effects->add(new EffectInstance($effect));
			self::assertFalse($view->allowsFallObservation());
			$effects->remove($effect);
			self::assertTrue($view->allowsFallObservation());
		}
	}
}
