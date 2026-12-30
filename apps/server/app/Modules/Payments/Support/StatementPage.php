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
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Support\Traits\Localizable;

/** What stands on the paper of a payment to a doctor: who, how much, when, to which account and with which reference. No consult and no patient. */
final class StatementPage
{
    use Localizable;

    public function __construct(private readonly SettingsService $settings, private readonly DoctorPayees $doctors) {}

    public function of(PayoutItem $item, User $reader): PrintPage
    {
        $locale = $reader->locale === 'en' ? 'en' : 'bn';

        return $this->withLocale($locale, fn (): PrintPage => new PrintPage(view('documents.payout-statement', $this->values($item, $reader, $locale))->render()));
    }

    /** @return array<string, mixed> */
    private function values(PayoutItem $item, User $reader, string $locale): array
    {
        $own = in_array('digits', $reader->ui_chosen, true) ? $reader->getAttribute('digits') : null;
        $digits = DigitStyle::tryFrom(is_string($own) ? $own : '') ?? DigitStyle::from($this->settings->enum('lang.digits'));
        $issuer = $this->settings->fresh('documents.issuer');
        $text = static fn (string $key): string => is_array($issuer) && is_string($issuer[$key] ?? null) ? $issuer[$key] : '';
        $asked = WithdrawalRequest::query()->findOrFail($item->withdrawal_request_id)->created_at;

        return [
            'locale' => $locale,
            'isTest' => $this->settings->fresh('system.sample_mode') === true,
            'issuer' => ['name' => $text('name'), 'address' => $text('address'), 'phone' => $text('phone')],
            'facts' => array_filter([
                'earnings.statement.doctor' => $this->doctors->of([$item->doctor_id])[$item->doctor_id]->name ?? '',
                'earnings.statement.asked' => DateFormat::date($asked, $digits),
                'earnings.statement.paid' => $item->marked_at === null ? null : DateFormat::date($item->marked_at, $digits),
                'earnings.statement.account' => $item->account_last4 === null ? null : "•••• {$item->account_last4}",
                'earnings.statement.reference' => $item->reference,
            ]),
            'total' => MoneyFormat::short(Money::of($item->amount_taka), $digits, NumberGrouping::from($this->settings->enum('lang.number_grouping'))),
            'inWords' => TakaInWords::of(Money::of($item->amount_taka), $locale),
        ];
    }
}
