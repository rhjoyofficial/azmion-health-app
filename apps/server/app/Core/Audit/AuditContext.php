<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who is acting, for whom, from where: read by AuditLogger and AccessLogger. One instance per request or job
 * (bound "scoped"). The actor and ip come from the request; the role used, the person acted for and the device
 * session are set by the modules that know them (auth, family, devices) through the setters.
 */
final class AuditContext
{
    private ?string $actorRole = null;

    private ?string $actingForPersonId = null;

    private ?string $deviceSessionId = null;

    private ?string $requestId = null;

    public function __construct(private readonly Request $request, private readonly AuthFactory $auth) {}

    /** The signed-in user's id, or null for a system job. */
    public function actorUserId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }

    public function actorRole(): ?string
    {
        return $this->actorRole;
    }

    public function setActorRole(?string $role): self
    {
        $this->actorRole = $role;

        return $this;
    }

    public function actingForPersonId(): ?string
    {
        return $this->actingForPersonId;
    }

    public function setActingForPersonId(?string $personId): self
    {
        $this->actingForPersonId = self::uuidOrNull($personId, 'acting-for person id');

        return $this;
    }

    public function deviceSessionId(): ?string
    {
        return $this->deviceSessionId;
    }

    public function setDeviceSessionId(?string $deviceSessionId): self
    {
        $this->deviceSessionId = self::uuidOrNull($deviceSessionId, 'device session id');

        return $this;
    }

    /** X-Request-Id when the caller (or the proxy) sent a uuid; otherwise one made once for this request or job. */
    public function requestId(): string
    {
        if ($this->requestId === null) {
            $header = $this->request->header('X-Request-Id');
            $this->requestId = is_string($header) && Str::isUuid($header) ? strtolower($header) : (string) Str::uuid7();
        }

        return $this->requestId;
    }

    public function setRequestId(string $requestId): self
    {
        $this->requestId = self::uuidOrNull($requestId, 'request id');

        return $this;
    }

    public function ip(): ?string
    {
        $ip = $this->request->ip();

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private static function uuidOrNull(?string $value, string $what): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! Str::isUuid($value)) {
            throw new AuditException("{$what} must be a uuid");
        }

        return strtolower($value);
    }
}
