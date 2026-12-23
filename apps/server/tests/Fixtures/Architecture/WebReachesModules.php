<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use App\Modules\Accounts\Actions\Anything;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Admin\Models\CmsEntry; // BAD
use App\Modules\Admin\Support\CmsTransaction; // BAD
use App\Modules\Web\Models\AppVersion;

/**
 * Planted violations for the rule "the Web module reads another module through its Actions or Events only"
 * (tests/Architecture/RulesTest.php). Never run and never loaded by the app: the rule's own test reads this file.
 */
final class WebReachesModules
{
    /** A comment may name \App\Modules\Vault\Models\VaultItem. @return list<string> */
    public function bad(): array
    {
        return [
            ReadLiveCms::class,
            CmsEntry::class,
            CmsTransaction::class,
            AppVersion::class,
            Anything::class,
            \App\Modules\Accounts\Models\CmsEntry::class, // BAD
            \App\Modules\Accounts\Events\Anything::class,
        ];
    }
}
