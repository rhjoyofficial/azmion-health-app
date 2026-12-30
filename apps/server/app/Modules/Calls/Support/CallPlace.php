<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

/** What a browser needs to come in: where the call server is, the token of this one place, and whose place it is. */
final readonly class CallPlace
{
    public function __construct(
        public string $url,
        #[\SensitiveParameter] public string $token,
        public string $place,
        public string $session,
    ) {}

    /** @return array{url: string, token: string, place: string, session: string} */
    public function toArray(): array
    {
        return ['url' => $this->url, 'token' => $this->token, 'place' => $this->place, 'session' => $this->session];
    }
}
