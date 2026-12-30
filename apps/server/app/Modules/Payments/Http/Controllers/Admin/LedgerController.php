<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Http\Support\BankPages;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The books: one account of the company, line by line. Read only; a mistake is put right by a new entry, never here. */
final class LedgerController
{
    public function index(Request $request, BankPages $pages): Response
    {
        return Inertia::render('admin/money/ledger', $pages->ledger($request));
    }
}
