<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Documents\PrintPage;
use App\Core\Money\Money;
use App\Core\Money\MoneyFormat;
use App\Core\Money\NumberGrouping;
use App\Core\Money\TakaInWords;
use App\Core\Settings\SettingsService;
use App\Core\Time\DateFormat;
use App\Core\Time\DigitStyle;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Enums\PaperKind;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Traits\Localizable;

/**
 * What stands on a paper about money (plan-WP-13 decision 35), in the language of the login that paid. It names the booking by its number
 * and nothing else about it: no patient, no doctor, no speciality and no reason, because a receipt is shown to an employer or a bank.
 */
final class PaperPage
{
    use Localizable;

    public function __construct(private readonly SettingsService $settings, private readonly Purposes $purposes) {}

    public function of(Invoice $paper): PrintPage
    {
        $basket = Checkout::query()->findOrFail($paper->checkout_id);
        $payer = User::query()->findOrFail($basket->payer_user_id);
        $locale = $payer->locale === 'en' ? 'en' : 'bn';

        return $this->withLocale($locale, fn (): PrintPage => new PrintPage(
            view('documents.money-paper', $this->values($paper, $basket, $this->digitsOf($payer), $locale))->render(),
        ));
    }

    /** @return array<string, mixed> */
    private function values(Invoice $paper, Checkout $basket, DigitStyle $digits, string $locale): array
    {
        $grouping = NumberGrouping::from($this->settings->enum('lang.number_grouping'));
        $money = static fn (int $taka): string => MoneyFormat::short(Money::of($taka), $digits, $grouping);
        $isBack = $paper->kind === PaperKind::CreditNote->value;
        $what = Words::get("papers.purpose.{$basket->purpose_type}");
        $number = $this->purposes->of($basket->purpose_type)->number($basket->purpose_id);

        return [
            'locale' => $locale,
            'isTest' => $this->isTest($basket),
            'issuer' => $this->issuer(),
            'kind' => Words::get("papers.kind.{$paper->kind}"),
            'number' => $paper->number,
            'facts' => array_filter([
                'papers.number' => $paper->number,
                'papers.date' => DateFormat::dateTime($paper->issued_at, $digits),
                'papers.of_receipt' => $isBack ? Invoice::query()->where('checkout_id', $basket->id)->where('kind', PaperKind::Receipt->value)->value('number') : null,
                'papers.for' => $number === null ? $what : Words::get($basket->purpose_type === 'service_order' ? 'papers.with_order' : 'papers.with_booking', ['what' => $what, 'number' => $number]),
            ]),
            'lines' => InvoiceLine::query()->where('invoice_id', $paper->id)->orderBy('sort')->get()
                ->map(static fn (InvoiceLine $line): array => [Words::get("papers.line.{$line->description}"), $money($line->amount_taka)])->all(),
            'total' => $money($paper->total_taka),
            'inWords' => TakaInWords::of(Money::of($paper->total_taka), $locale),
            'paidBy' => $isBack ? [] : array_map(static fn (int $taka): string => $money($taka),
                array_filter(['papers.by_bank' => $basket->total_taka, 'papers.by_wallet' => $basket->wallet_used_taka])),
        ];
    }

    /** Sample mode, or the practice bank: it never took a real taka, whatever the setting says on the day the file is made. */
    private function isTest(Checkout $basket): bool
    {
        // Asked past every cache: this paper is never made again.
        return $this->settings->fresh('system.sample_mode') === true
            || Payment::query()->where('checkout_id', $basket->id)->where('gateway', GatewayBinding::PRACTICE)->exists();
    }

    /** @return array{name: string, address: string, phone: string, bin: string} */
    private function issuer(): array
    {
        $issuer = $this->settings->fresh('documents.issuer');
        $text = static fn (string $key): string => is_array($issuer) && is_string($issuer[$key] ?? null) ? $issuer[$key] : '';

        return ['name' => $text('name'), 'address' => $text('address'), 'phone' => $text('phone'), 'bin' => $text('bin')];
    }

    /** What the payer chose, else the setting: as on the pages and in the notices. */
    private function digitsOf(User $payer): DigitStyle
    {
        $own = in_array('digits', $payer->ui_chosen, true) ? $payer->getAttribute('digits') : null;

        return DigitStyle::tryFrom(is_string($own) ? $own : '') ?? DigitStyle::from($this->settings->enum('lang.digits'));
    }
}
