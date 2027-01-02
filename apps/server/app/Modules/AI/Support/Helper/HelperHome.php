<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;

/** The way to the AI helper, on the home page (PA-15, WP-26): only while it takes questions, and only for whom Talks lets in. */
final readonly class HelperHome implements HomePart
{
    public function __construct(private PersonGuard $guard, private DangerInTalk $danger) {}

    public function for(HomeAsk $ask): array
    {
        return [self::WAYS => fn (): array => $ask->viewer->can(HelperPermissions::USE)
            && ! in_array($this->guard->basisOf($ask->viewer, $ask->personId, Scope::ActFor), [null, PersonBasis::Shared], true) && $this->danger->isReady()
            ? ['helper' => "/app/helper?person={$ask->personId}"] : []];
    }
}
