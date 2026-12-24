<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * Where a signed-in account goes instead of the home page of a web surface (plan-WP-11 decision 4, CR-11-24). The home
 * page asks for a role; an account that has none yet, such as a doctor whose application is not approved, would meet a
 * refusal as its first page. The module that knows such an account registers one class with the tag:
 *
 *   $this->app->singleton(ApplicantLanding::class);
 *   $this->app->tag([ApplicantLanding::class], SurfaceLanding::TAG);
 *
 * Foundation's `landing` middleware asks each class in turn before the permission of the home page is checked, and
 * sends the person to the first address it gets. It gives no right: the page there checks its own.
 */
interface SurfaceLanding
{
    /** The container tag every landing is registered with. */
    public const string TAG = 'core.surface_landing';

    /**
     * @param  string  $surface  the web surface by its first path word: `app`, `console` or `admin`
     * @return string|null a path below that surface's home (`/console/application`), or null to leave the person here
     */
    public function landingFor(User $user, string $surface): ?string;
}
