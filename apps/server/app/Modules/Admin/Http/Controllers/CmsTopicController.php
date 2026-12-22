<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

/**
 * Blog topics (plan-WP-10 decision 22a). Stub of round 1: the five routes stand with their guards, and every one
 * answers 404 until group T builds them.
 */
final class CmsTopicController
{
    public function index(): never
    {
        abort(404);
    }

    public function store(): never
    {
        abort(404);
    }

    public function update(): never
    {
        abort(404);
    }

    public function destroy(): never
    {
        abort(404);
    }

    /** PUT /admin/cms/entries/{entry}/topics: the topics of one post. */
    public function setForEntry(): never
    {
        abort(404);
    }
}
