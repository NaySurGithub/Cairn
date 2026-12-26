<?php

declare(strict_types=1);

namespace cairn\platform\bedrock;

use BackedEnum;
use function is_int;

final class PacketValues{
	public static function number(mixed $value) : ?int{
		if($value instanceof BackedEnum){
			$value = $value->value;
		}
		return is_int($value) ? $value : null;
	}
}
