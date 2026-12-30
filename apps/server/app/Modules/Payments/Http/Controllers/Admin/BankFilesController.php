<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Bank\ImportBankFile;
use App\Modules\Payments\Http\Requests\BankFileRequest;
use App\Modules\Payments\Http\Support\BankPages;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** What the payment company says it paid us: its files, and a new one. */
final class BankFilesController
{
    public function index(Request $request, BankPages $pages): Response
    {
        return Inertia::render('admin/money/bank-files', $pages->files($request));
    }

    public function store(BankFileRequest $request, BankPages $pages, ImportBankFile $import): RedirectResponse
    {
        $file = $import->handle(MoneyToast::staff($request), $request->order($pages->gateway()));

        return MoneyToast::back($file->mismatch_count === 0 ? 'file_read' : 'file_read_differs', MoneyAddress::BANK_FILES);
    }
}
