<?php

namespace App\Imports;

use App\Support\KeepException;

/**
 * A statement file that cannot be read at all, with the reason in plain
 * words and, where there is one, what to do about it.
 */
class ImportFileException extends KeepException {}
