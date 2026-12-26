<?php

namespace App\Support;

use InvalidArgumentException;

/** A document dated in a locked month was about to be created, changed or removed (Settings > Period Lock). */
class PeriodLockedException extends InvalidArgumentException {}
