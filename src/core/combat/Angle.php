<?php

declare(strict_types=1);

namespace cairn\core\combat;

use function abs;
use function fmod;

final class Angle{
	private function __construct(){}

	public static function distance(float $a, float $b) : float{
		$delta = abs($a - $b);
		if($delta > 360.0){
			$delta = fmod($delta, 360.0);
		}
		return $delta > 180.0 ? 360.0 - $delta : $delta;
	}
}
