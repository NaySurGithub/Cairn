<?php

declare(strict_types=1);

namespace cairn\platform\altay;

use cairn\check\combat\AimAssistCheck;
use cairn\check\combat\AutoClickerCheck;
use cairn\check\combat\HitboxCheck;
use cairn\check\combat\KillAuraCheck;
use cairn\check\combat\ReachCheck;
use cairn\check\InputRateCheck;
use cairn\check\movement\AirJumpCheck;
use cairn\check\movement\FlyCheck;
use cairn\check\movement\JesusCheck;
use cairn\check\movement\NoFallCheck;
use cairn\check\movement\NoFallMotionCheck;
use cairn\check\movement\NoSlowCheck;
use cairn\check\movement\PhaseCheck;
use cairn\check\movement\SpeedCheck;
use cairn\check\movement\VelocityAxisCheck;
use cairn\check\NukerCheck;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat as F;
use function str_replace;
use function ucwords;

final class Chat{
	private const BRAND = F::MATERIAL_COPPER . F::BOLD . "CAIRN" . F::RESET;
	private const DIVIDER = F::DARK_GRAY . " | ";
	private const SEPARATOR = F::DARK_GRAY . " / ";

	private function __construct(){}

	public static function send(CommandSender $sender, string $text) : void{
		$sender->sendMessage($sender instanceof Player ? $text . F::RESET : F::clean($text));
	}

	public static function heading(string $text) : string{
		return self::BRAND . self::DIVIDER . F::WHITE . $text;
	}

	public static function toggle(string $name, bool $enabled) : string{
		return self::heading($name . self::SEPARATOR . ($enabled ? F::GREEN . "ON" : F::RED . "OFF"));
	}

	public static function error(string $message) : string{
		return self::heading(F::RED . $message);
	}

	public static function row(string $label, string $value, string $colour = F::MATERIAL_IRON) : string{
		return "  " . $colour . $label . self::SEPARATOR . F::GRAY .
			str_replace(", ", self::SEPARATOR . F::GRAY, $value);
	}

	public static function check(string $name) : string{
		return match($name){
			KillAuraCheck::NAME => F::MATERIAL_RESIN . "KillAura A",
			HitboxCheck::NAME => F::MATERIAL_GOLD . "Hitbox A",
			AutoClickerCheck::NAME => F::MATERIAL_EMERALD . "AutoClicker A",
			ReachCheck::NAME => F::RED . "Reach A",
			AimAssistCheck::NAME => F::LIGHT_PURPLE . "Aim Assist",
			NukerCheck::NAME => F::MATERIAL_COPPER . "Nuker A",
			SpeedCheck::NAME => F::GOLD . "Speed A",
			FlyCheck::NAME => F::AQUA . "Fly A",
			AirJumpCheck::NAME => F::GREEN . "AirJump A",
			JesusCheck::NAME => F::MATERIAL_LAPIS . "Jesus A",
			PhaseCheck::NAME => F::MATERIAL_AMETHYST . "Phase A",
			NoSlowCheck::NAME => F::YELLOW . "NoSlow A",
			NoFallCheck::NAME => F::GREEN . "NoFall A",
			NoFallMotionCheck::NAME => F::MATERIAL_COPPER . "NoFall B",
			VelocityAxisCheck::HORIZONTAL => F::MATERIAL_DIAMOND . "Velocity A",
			VelocityAxisCheck::VERTICAL => F::MATERIAL_AMETHYST . "Velocity B",
			InputRateCheck::NAME => F::YELLOW . "Input Rate",
			default => F::MATERIAL_IRON . ucwords(str_replace("-", " ", $name))
		};
	}

	public static function level(int $level) : string{
		$colour = $level >= 8 ? F::RED : ($level >= 3 ? F::GOLD : F::YELLOW);
		return $colour . F::BOLD . "VL " . $level . F::RESET;
	}

	public static function alert(string $player, string $check, int $level, string $detail) : string{
		return self::heading($player) . "  " . self::check($check) . "  " . ($level === 0 ? F::YELLOW . "Preliminary" : self::level($level)) .
			($detail === "" ? "" : self::DIVIDER . F::GRAY . $detail) . F::RESET;
	}
}
