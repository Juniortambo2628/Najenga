<?php

namespace App\Policies;

use App\Traits\BelongsToProjectPolicy;

/** A floor plan is its project's: members see it, owners and editors change it. */
class FloorPlanPolicy
{
    use BelongsToProjectPolicy;
}
