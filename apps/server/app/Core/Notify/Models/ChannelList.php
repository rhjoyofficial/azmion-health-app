<?php

declare(strict_types=1);

namespace App\Core\Notify\Models;

use App\Core\Notify\NotifyChannel;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A PostgreSQL text[] of channel names, read as a list of NotifyChannel. Channel names are fixed words without
 * commas, quotes or spaces, so the array text '{in_app,push}' needs no quoting.
 *
 * @implements CastsAttributes<list<NotifyChannel>, mixed>
 */
final class ChannelList implements CastsAttributes
{
    /** @return list<NotifyChannel> */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException("{$key} is not a text array");
        }

        $inner = trim($value, '{}');

        return $inner === '' ? [] : array_map(NotifyChannel::from(...), explode(',', $inner));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if (! is_iterable($value)) {
            throw new InvalidArgumentException("{$key} takes a list of channels");
        }

        $names = [];
        foreach ($value as $channel) {
            if (! $channel instanceof NotifyChannel) {
                throw new InvalidArgumentException("{$key} takes a list of channels");
            }
            $names[] = $channel->value;
        }

        return '{'.implode(',', $names).'}';
    }
}
