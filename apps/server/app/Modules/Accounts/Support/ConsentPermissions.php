<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/** The catalogue keys of the consent routes (spec/03 section 3, M02), named once. */
final class ConsentPermissions
{
    public const string MANAGE_OWN = 'accounts.consent.manage_own';

    public const string GIVE_FOR_DEPENDANT = 'accounts.consent.give_for_dependant';

    public const string AI_LISTENING = 'accounts.ai_listening.withdraw';

    public const string HISTORY = 'accounts.consent_history.read';

    /** Other people's consents (AD-57). HISTORY is the own one. */
    public const string LOG = 'accounts.consent_log.read';

    public const string PUBLISH_TEXTS = 'accounts.consent_texts.publish';
}
