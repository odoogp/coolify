<?php

namespace App\Traits;

use App\Models\Scopes\VisibleEnvironmentScope;

trait LimitedToVisibleEnvironments
{
    protected static function bootLimitedToVisibleEnvironments(): void
    {
        static::addGlobalScope(new VisibleEnvironmentScope);
    }
}
