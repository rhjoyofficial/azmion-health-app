<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Modules\Payments\Http\Support\PaperFile;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Support\PaperLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Response as FileResponse;
use Inertia\Inertia;
use Inertia\Response;

/** All papers, the newest first, and one as a file. */
final class PapersController
{
    public function index(Request $request, PaperLinks $links): Response
    {
        $page = ListQuery::from($request)->defaultSort('-id')->cursor(Invoice::query());
        $addresses = $links->ofPapers($page->data);

        return Inertia::render('admin/money/papers', ['papers' => array_diff_key($page->through(static fn (Invoice $paper): array => [
            'number' => $paper->number,
            'kind' => $paper->kind,
            'totalTaka' => $paper->total_taka,
            'issuedAt' => $paper->issued_at->toIso8601ZuluString(),
            'url' => $addresses[$paper->id] ?? null,
        ])->toArray(), ['links' => true])]);
    }

    public function show(PaperFile $file, string $invoice): FileResponse
    {
        return $file->toFinance($invoice);
    }
}
