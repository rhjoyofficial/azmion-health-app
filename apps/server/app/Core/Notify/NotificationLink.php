<?php

declare(strict_types=1);

namespace App\Core\Notify;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The deep link a notification opens (spec/02 notifications.data: type + id only). Never names, text or health data:
 * the app fetches the thing behind sign-in.
 */
final readonly class NotificationLink
{
    public function __construct(public string $type, public string $id)
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $type) !== 1) {
            throw new InvalidArgumentException("not a link type: {$type}");
        }
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('a link id is a uuid');
        }
    }

    /** @return array{type: string, id: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id];
    }
}
