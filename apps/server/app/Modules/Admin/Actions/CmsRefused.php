<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A CMS write refused by the state of a picture (plan-WP-09 decision 44): a publish whose version names a picture that
 * is no longer a live original (422 image_deleted, on `versionId`), or the delete of a picture a published or scheduled
 * version shows (409 image_in_use, on `file`). JSON callers get the problem with its code and the field's words; an
 * Inertia form goes back to its page with the words on the field.
 */
final class CmsRefused extends RuntimeException implements ShouldntReport
{
    private function __construct(
        public readonly int $status,
        public readonly string $problem,
        public readonly string $field,
        public readonly string $words,
    ) {
        parent::__construct($problem);
    }

    public static function imageDeleted(): self
    {
        return new self(422, 'image_deleted', 'versionId', 'admin_cms.error.image_deleted');
    }

    public static function imageInUse(): self
    {
        return new self(409, 'image_in_use', 'file', 'admin_cms.error.image_in_use');
    }

    public function render(Request $request): Response
    {
        $words = Words::get($this->words);
        if ($request->hasHeader('X-Inertia')) {
            return back(303)->withErrors([$this->field => $words]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $words, extensions: ['errors' => [$this->field => [$words]]]);
    }
}
