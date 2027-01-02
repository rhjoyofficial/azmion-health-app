<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Closure;

/**
 * What one module has to say on the home page of a patient (PA-15, WP-26). Foundation, whose page it is, may not name the modules above it.
 * A module answers for its own data with the question of the page behind it, and registers with:
 * $this->app->tag(MyHome::class, HomePart::TAG);
 */
interface HomePart
{
    public const string TAG = 'core.ui.home_part';

    /** string|null: the page with help in danger for this person. Without a database read of its own. */
    public const string EMERGENCY = 'emergency';

    /** HomeNext|null: the consult that runs, and the next ones. */
    public const string NEXT = 'next';

    /** HomeDoctor|null: a doctor now, and a doctor later. */
    public const string DOCTOR = 'doctor';

    /** list<HomeLine>: what waits for the person. */
    public const string WAITS = 'waits';

    /** array<string, string>: the ways on, key => address. Rights and switches only, without a database read of its own. */
    public const string WAYS = 'ways';

    /**
     * Only what this login may see of this person. for() itself reads nothing: each closure is asked on its own, and one that fails takes
     * nothing with it.
     *
     * @return array<self::*, Closure(): mixed>
     */
    public function for(HomeAsk $ask): array;
}
