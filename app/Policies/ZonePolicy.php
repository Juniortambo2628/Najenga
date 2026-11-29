<?php

namespace App\Policies;

use App\Traits\BelongsToProjectPolicy;

/** A zone is its project's: members see it, owners and editors change it. */
class ZonePolicy
{
    use BelongsToProjectPolicy;
}
