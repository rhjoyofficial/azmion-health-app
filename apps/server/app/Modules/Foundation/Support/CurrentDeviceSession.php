<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AuditContext;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The device session the signed-in person acts on now: the app's token carries it (`personal_access_tokens.
 * device_session_id`); a web request has it in the AuditContext, set by the device-session middleware (group C,
 * EnsureDeviceSessionActive). Null when neither is known: then nothing that needs a device session may pass.
 */
final class CurrentDeviceSession
{
    public function __construct(private readonly AuditContext $context) {}

    public function id(User $user): ?string
    {
        /** @var mixed $token a PersonalAccessToken on an API request, else null (or a TransientToken) */
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $id = $token->getAttribute('device_session_id');

            return is_string($id) && $id !== '' ? $id : null;
        }

        return $this->context->deviceSessionId();
    }
}
