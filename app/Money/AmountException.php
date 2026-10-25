<?php

namespace App\Money;

use App\Support\KeepException;

/**
 * An amount that cannot be read or used, with the reason in plain words.
 */
class AmountException extends KeepException {}
