<?php

namespace App\Support;

use DomainException;

/**
 * Something Keep refuses to do, or cannot read, with the reason written for
 * the person using it. The message is meant to be shown as it is, so it is
 * plain English with no technical terms.
 */
class KeepException extends DomainException {}
