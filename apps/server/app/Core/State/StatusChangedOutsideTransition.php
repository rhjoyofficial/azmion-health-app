<?php

declare(strict_types=1);

namespace App\Core\State;

use LogicException;

/**
 * Code tried to save a status by assignment ($model->status = ..., update([...]), fill) instead of
 * transitionTo(), or created a record in a status it may not start in. A programming error: fail loudly.
 */
final class StatusChangedOutsideTransition extends LogicException
{
    public static function onUpdate(string $model): self
    {
        return new self("{$model}: change the status only through transitionTo(), never by assignment.");
    }

    public static function onCreate(string $model, string $status): self
    {
        return new self("{$model}: a new record may not start in status [{$status}].");
    }
}
