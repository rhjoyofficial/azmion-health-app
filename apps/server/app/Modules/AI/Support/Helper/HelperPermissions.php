<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

/** The keys of the permission matrix that the routes of the helper ask (M12). Whose talk it is, is asked by Talks. */
final class HelperPermissions
{
    public const string USE = 'ai.helper.use';

    public const string SEND = 'ai.helper.send_to_doctor';
}
