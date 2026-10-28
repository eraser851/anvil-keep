<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One of the household's settings that travel with its finances (see
 * App\Settings\HouseholdSettings).
 *
 * @property int $id
 * @property string $name
 * @property string|null $value
 */
#[Unguarded]
class KeepSetting extends Model {}
