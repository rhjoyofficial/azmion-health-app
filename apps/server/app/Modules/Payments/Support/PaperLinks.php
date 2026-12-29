<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaperKind;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use Illuminate\Support\Collection;

/**
 * The addresses of papers, for the pages that show a payment: signed and short-lived. This class asks no right: the page has asked it, and
 * the door behind the address asks it again. A paper whose file is not made yet has no address.
 *
 * @phpstan-type PaperLink array{kind: string, number: string, url: string}
 */
final class PaperLinks
{
    public function __construct(private readonly FileStore $files) {}

    /** @return list<PaperLink> */
    public function forPayer(string $checkoutId): array
    {
        return $this->ofBasket($checkoutId, 'app.payments.papers.show');
    }

    /** @return list<PaperLink> */
    public function forFinance(string $checkoutId): array
    {
        return $this->ofBasket($checkoutId, 'admin.money.papers.show');
    }

    /** A receipt or credit note of this basket has no file yet: it comes within some minutes. */
    public function isBeingMade(string $checkoutId): bool
    {
        $papers = Invoice::query()->where('checkout_id', $checkoutId)->get(['id', 'kind', 'pdf_file_id']);
        if ($papers->contains(static fn (Invoice $paper): bool => $paper->pdf_file_id === null)) {
            return true;
        }

        return ! $papers->contains('kind', PaperKind::Receipt->value) && Checkout::query()->whereKey($checkoutId)->where('money_paid_taka', '>', 0)
            ->whereIn('status', [CheckoutStatus::Paid->value, CheckoutStatus::PartiallyRefunded->value, CheckoutStatus::Refunded->value])->exists();
    }

    /**
     * @param  iterable<Invoice>  $papers  one question for all of them
     * @return array<string, string> paper id => address for finance, only where a file is
     */
    public function ofPapers(iterable $papers): array
    {
        return $this->addresses(collect($papers), 'admin.money.papers.show');
    }

    /** @return list<PaperLink> */
    private function ofBasket(string $checkoutId, string $route): array
    {
        $papers = Invoice::query()->where('checkout_id', $checkoutId)->whereNotNull('pdf_file_id')->orderBy('id')->get();
        $addresses = $this->addresses($papers, $route);

        return array_values($papers->filter(static fn (Invoice $paper): bool => isset($addresses[$paper->id]))
            ->map(static fn (Invoice $paper): array => ['kind' => $paper->kind, 'number' => $paper->number, 'url' => $addresses[$paper->id]])->all());
    }

    /**
     * @param  Collection<int, Invoice>  $papers
     * @return array<string, string>
     */
    private function addresses(Collection $papers, string $route): array
    {
        $files = StoredFile::query()->whereIn('id', $papers->pluck('pdf_file_id')->filter()->all())->whereNull('deleted_at')->get()->keyBy('id');
        $addresses = [];
        foreach ($papers as $paper) {
            $file = $files->get((string) $paper->pdf_file_id);
            if ($file !== null) {
                $addresses[$paper->id] = $this->files->link($file, $route, ['invoice' => $paper->id]);
            }
        }

        return $addresses;
    }
}
