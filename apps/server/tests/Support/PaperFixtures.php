<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Documents\PrintPage;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Papers of WP-13a, for the tests of group D. A class, so that no two test files declare the same helper function. */
final class PaperFixtures
{
    /**
     * A bought basket as the database wants it, without a booking behind it: its lines, and one payment for the part of the bank.
     *
     * @param  array<string, mixed>  $basket
     * @param  list<array{0: string, 1: int, 2: string}>|null  $lines  kind, taka, VAT class; null: one consult for the whole
     */
    public static function bought(int $taka = 500, int $fromWallet = 0, ?array $lines = null, array $basket = [], string $gateway = 'practice'): Checkout
    {
        $paid = Checkout::factory()->paid()->create(['subtotal_taka' => $taka, 'wallet_used_taka' => $fromWallet, 'total_taka' => $taka - $fromWallet, ...$basket]);
        $lines ??= [['doctor_service', $taka, 'exempt'], ...($fromWallet > 0 ? [['wallet', -$fromWallet, 'none']] : [])];
        foreach ($lines as [$kind, $amount, $vat]) {
            CheckoutLine::factory()->create(['checkout_id' => $paid->id, 'kind' => $kind, 'amount_taka' => $amount, 'vat_class' => $vat,
                'payee_type' => 'platform', 'payee_id' => null]);
        }
        if ($taka > $fromWallet) {
            Payment::factory()->paid()->create(['checkout_id' => $paid->id, 'amount_taka' => $taka - $fromWallet, 'gateway' => $gateway]);
        }

        return $paid->refresh();
    }

    /**
     * Money of this basket goes back, decided and booked.
     *
     * @param  array<string, mixed>  $values
     */
    public static function back(string $basketId, int $taka = 500, array $values = []): Refund
    {
        $refund = Refund::factory()->create(['checkout_id' => $basketId, 'payment_id' => Payment::query()->where('checkout_id', $basketId)->sole()->id,
            'amount_taka' => $taka, 'cash_taka' => $taka, 'debt_entry_id' => $values['debt_entry_id'] ?? PatientDueFactory::sampleEntryId(EntryKind::Refund), ...$values]);
        $refund->forceFill(['status' => 'approved'])->save();

        return $refund->refresh();
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: list<array{0: string, 1: int, 2: string}>}> every paper: number, kind, total, lines */
    public static function papers(): array
    {
        return array_values(Invoice::query()->orderBy('id')->get()->map(static fn (Invoice $paper): array => [$paper->number, $paper->kind, $paper->total_taka,
            InvoiceLine::query()->where('invoice_id', $paper->id)->orderBy('sort')->get()
                ->map(static fn (InvoiceLine $line): array => [$line->description, $line->amount_taka, $line->vat_class])->all()])->all());
    }

    /** @return array<string, int> "receipt 2027" => last number */
    public static function counters(): array
    {
        return DB::table('invoice_number_counters')->orderBy('kind')->orderBy('year')->get()
            ->mapWithKeys(static fn (object $row): array => ["{$row->kind} {$row->year}" => (int) $row->last_no])->all();
    }

    /** A PDF maker that keeps what it was given and answers with a small real PDF, or does not answer at all. */
    public static function maker(?PdfNotMade $refusal = null): object
    {
        $maker = new class($refusal) implements PdfMaker
        {
            /** @var list<PrintPage> */
            public array $pages = [];

            public function __construct(public ?PdfNotMade $refusal) {}

            public function make(PrintPage $page): string
            {
                $this->pages[] = $page;

                return $this->refusal === null ? PaperFixtures::pdf('paper '.count($this->pages)) : throw $this->refusal;
            }
        };
        app()->instance(PdfMaker::class, $maker);

        return $maker;
    }

    /** A right PDF of so many pages; $mark makes its bytes its own. */
    public static function pdf(string $mark = '', int $pages = 1): string
    {
        $kids = implode(' ', array_map(static fn (int $n): string => "{$n} 0 R", range(3, $pages + 2)));
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', "<< /Type /Pages /Kids [ {$kids} ] /Count {$pages} >>",
            ...array_fill(0, $pages, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>'), "({$mark})"];
        $pdf = "%PDF-1.7\n";
        $xref = 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf('%010d 00000 n ', strlen($pdf))."\n";
            $pdf .= ($index + 1)." 0 obj {$object} endobj\n";
        }

        return $pdf.$xref."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }

    /** What the storage really holds of this file. */
    public static function stored(StoredFile $file): string
    {
        return (string) self::bucket()->get($file->object_key);
    }

    public static function bucket(): Filesystem
    {
        return Storage::build(['bucket' => Bucket::ClinicalDocs->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));
    }

    /** Takes away what this test put into the storage; the bucket is shared by all test databases. */
    public static function cleanBucket(): void
    {
        self::bucket()->delete(StoredFile::query()->where('bucket', Bucket::ClinicalDocs->value)->pluck('object_key')->all());
    }

    public static function payer(Checkout $basket): User
    {
        return User::query()->findOrFail($basket->payer_user_id);
    }

    public static function speaks(User $user, string $locale, ?string $digits = null): void
    {
        $user->forceFill(['locale' => $locale, 'ui_chosen' => $digits === null ? ['locale'] : ['locale', 'digits'], ...($digits === null ? [] : ['digits' => $digits])])->save();
    }
}
