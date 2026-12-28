<?php

declare(strict_types=1);

namespace cairn\core\movement;

/** @internal */
enum FallTerrain{
	case CLEAR;
	case NEAR_CONTACT;
	case SUPPORTED;
	case UNKNOWN;
}
