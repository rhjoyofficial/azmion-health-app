<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Support\PaperPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\View\View as ViewOfPaper;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;

/* What stands on a paper, and what never does (plan-WP-13 decision 35). */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->clock->set('2027-01-15 14:05:00');
    /** The words of the first paper of this basket, one line per element. */
    $this->text = function (string $basketId, int $which = 0): string {
        $page = app(PaperPage::class)->of(app(IssuePaper::class)->ofBasket($basketId)[$which]);
        expect($page->pages)->toBe(1);

        return papers13_text($page->html);
    };
});

function papers13_text(string $html): string
{
    $body = (string) preg_replace('~^.*<body>|</body>.*$~s', '', $html);

    return trim((string) preg_replace('~\s*\n\s*~', "\n", html_entity_decode((string) preg_replace('~<[^>]+>~', "\n", $body))));
}

it('reads like the pages, in Bangla with the digits of the payer', function (): void {
    [$user, $person] = BookingFixtures::patient();
    Papers::speaks($user, 'bn', 'bangla');
    Pay::wallet($user->id, 120);
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $number = strtr($booking->number, array_combine(range(0, 9), ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯']));

    $text = ($this->text)(Pay::paid($user, $booking->id, true, 380)->checkout_id);

    expect($text)->toBe(implode("\n", [
        'পরীক্ষা, আসল টাকা নয়', 'Dorodi', 'Dhaka', 'রসিদ',
        'নম্বর', 'RCT-2027-000001', 'তারিখ', '১৫/০১/২০২৭ ৮:০৫ pm', 'যে জন্য', "স্বাস্থ্য পরামর্শ, বুকিং {$booking->number}",
        'বিবরণ', 'টাকা', 'স্বাস্থ্য পরামর্শ', '৫০০৳', 'মোট', '৫০০৳',
        'কথায়', 'পাঁচশত টাকা মাত্র', 'যেভাবে দেওয়া হয়েছে', 'কার্ড, বিকাশ বা ব্যাংক: ৩৮০৳', 'দরদী ওয়ালেট: ১২০৳',
        'এটি ভ্যাট চালান (মূসক ৬.৩) নয়।',
    ]))->and($number)->not->toBe($booking->number);
});

it('reads like the pages, in English', function (): void {
    $basket = Papers::bought(12_500, 0, [['doctor_service', 12_000, 'exempt'], ['platform_fee', 300, 'taxable'], ['due', 200, 'none']],
        ['subtotal_taka' => 12_300, 'dues_added_taka' => 200]);
    Papers::speaks(Papers::payer($basket), 'en', 'latin');

    expect(($this->text)($basket->id))->toBe(implode("\n", [
        'TEST, no real money', 'Dorodi', 'Dhaka', 'Receipt',
        'Number', 'RCT-2027-000001', 'Date', '15/01/2027 8:05 pm', 'For', 'Health consultation',
        'What', 'Amount', 'Health consultation', '12,000৳', 'Service charge', '300৳', 'Fee difference of before', '200৳', 'Total', '12,500৳',
        'In words', 'Twelve thousand five hundred taka only', 'Paid by', 'Card, bKash or bank: 12,500৳',
        'This is not a VAT invoice (Mushak 6.3).',
    ]));
});

it('gives back on a credit note, and names the receipt', function (): void {
    $basket = Papers::bought();
    Papers::speaks(Papers::payer($basket), 'en');
    $note = app(IssuePaper::class)->ofRefund(Papers::back($basket->id, 200)->id);

    expect(papers13_text(app(PaperPage::class)->of($note)->html))->toBe(implode("\n", [
        'TEST, no real money', 'Dorodi', 'Dhaka', 'Credit note',
        'Number', 'CRN-2027-000001', 'Date', '15/01/2027 8:05 pm', 'Of receipt', 'RCT-2027-000001', 'For', 'Health consultation',
        'What', 'Amount', 'Money given back', '200৳', 'Total', '200৳',
        'In words', 'Two hundred taka only',
        'This is not a VAT invoice (Mushak 6.3).',
    ]));
});

it('says on every kind of paper, in both languages, that it is no VAT invoice and only a test', function (string $locale, string $vat, string $test): void {
    Pay::set('documents.invoice_purposes', ['booking']);
    $basket = Papers::bought();
    Papers::speaks(Papers::payer($basket), $locale);
    $papers = [...app(IssuePaper::class)->ofBasket($basket->id), app(IssuePaper::class)->ofRefund(Papers::back($basket->id)->id)];

    expect(array_column($papers, 'kind'))->toBe(['receipt', 'invoice', 'credit_note']);
    foreach ($papers as $paper) {
        expect(papers13_text(app(PaperPage::class)->of($paper)->html))->toContain($vat, $test);
    }
})->with([['bn', 'এটি ভ্যাট চালান (মূসক ৬.৩) নয়।', 'পরীক্ষা, আসল টাকা নয়'], ['en', 'This is not a VAT invoice (Mushak 6.3).', 'TEST, no real money']]);

it('says nothing about a test on a paper about real money', function (): void {
    $practice = Papers::bought();
    $real = Papers::bought(gateway: 'sslcommerz');
    Papers::speaks(Papers::payer($practice), 'en');
    Papers::speaks(Papers::payer($real), 'en');
    expect(($this->text)($real->id))->toContain('TEST');
    Pay::sampleModeOff();
    app()->forgetScopedInstances();

    // The practice bank never took a real taka, whatever the setting says on the day the file is made.
    expect(($this->text)($real->id))->not->toContain('TEST')->and(($this->text)($practice->id))->toContain('TEST');
});

it('holds no doctor, no patient, no speciality and no reason', function (): void {
    [$user, $person] = BookingFixtures::patient();
    $doctor = CalendarFixtures::doctor();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-17 09:00'));
    $person->forceFill(['display_name' => 'Rahima Unwritten'])->save();
    DB::table('doctors')->where('id', $doctor)->update(['full_name' => 'Doctor Unwritten']);
    DB::table('specialities')->update(['name_en' => 'Oncology Unwritten', 'name_bn' => 'ক্যানসার অলিখিত']);
    $basketId = Pay::paid($user, $booking->id)->checkout_id;

    foreach (['bn', 'en'] as $locale) {
        Papers::speaks($user, $locale);
        $html = app(PaperPage::class)->of(app(IssuePaper::class)->ofBasket($basketId)[0])->html;
        expect($html)->toContain($booking->number)->not->toContain('Unwritten', 'অলিখিত', $booking->id, $person->id, $user->id, $basketId);
    }
});

it('writes what an office typed as text, never as markup', function (): void {
    $typed = '<img src="http://evil.test/x.png"><script>x</script> & Co';
    Pay::set('documents.issuer', ['name' => $typed, 'address' => '"><iframe src=file:///etc/passwd>', 'phone' => '<b>1</b>', 'bin' => "'x'"]);
    $basket = Papers::bought();
    Papers::speaks(Papers::payer($basket), 'en');
    $html = app(PaperPage::class)->of(app(IssuePaper::class)->ofBasket($basket->id)[0])->html;

    expect($html)->not->toContain('<img', '<script', '<iframe', '<b>')->and(papers13_text($html))->toContain($typed, '"><iframe src=file:///etc/passwd>', 'Phone: <b>1</b>', "BIN: 'x'");
});

it('knows the number of a booking, and leaves out one that is not there', function (): void {
    [$user, $person] = BookingFixtures::patient();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $purpose = app(BookingPurpose::class);

    expect($purpose->number($booking->id))->toBe(Booking::query()->findOrFail($booking->id)->number)->and($purpose->number((string) Str::uuid7()))->toBeNull();
});

it('names a purpose without a number by its word alone', function (): void {
    app()->bind(BookingPurpose::class, fn (): CheckoutPurpose => new class implements CheckoutPurpose
    {
        public function type(): string
        {
            return 'booking';
        }

        public function assertPayable(User $payer, string $purposeId): void {}

        public function mayPay(User $payer, string $purposeId): bool
        {
            return true;
        }

        public function lock(string $purposeId, ?User $payer = null): void {}

        public function facts(string $purposeId): PurposeFacts
        {
            throw new LogicException;
        }

        public function confirm(string $purposeId, string $checkoutId, ?User $payer = null): PurposeAnswer
        {
            throw new LogicException;
        }

        public function number(string $purposeId): ?string
        {
            return null;
        }
    });
    $basket = Papers::bought();
    Papers::speaks(Papers::payer($basket), 'en');

    expect(($this->text)($basket->id))->toContain("For\nHealth consultation\nWhat");
});

/*
 * Why this is held so tightly: the PDF stays for the years of finance when somebody is deleted, and it may, because nobody's name is on it
 * (main, 2 Jan 2027, finding 57). When a name has to come onto it one day (question A6 to the accountant), a deletion needs another answer
 * first: Payments/DataRights/InvoicePapers.
 */
it('holds the name of nobody, whatever kind of paper it is, so it can stay when the person is deleted', function (): void {
    Pay::set('documents.invoice_purposes', ['booking']);
    [$payer, $own] = BookingFixtures::patient();
    [, $patient] = BookingFixtures::patient();
    $own->forceFill(['display_name' => 'Payer Unwritten'])->save();
    $patient->forceFill(['display_name' => 'Patient Unwritten'])->save();
    $basket = Papers::bought(basket: ['payer_user_id' => $payer->id, 'person_id' => $patient->id]);
    $papers = [...app(IssuePaper::class)->ofBasket($basket->id), app(IssuePaper::class)->ofRefund(Papers::back($basket->id)->id)];
    expect(array_column($papers, 'kind'))->toBe(['receipt', 'invoice', 'credit_note']);
    $given = [];
    View::composer('documents.money-paper', function (ViewOfPaper $view) use (&$given): void {
        $given[] = $view->getData();
    });

    foreach (['bn', 'en'] as $locale) {
        Papers::speaks($payer, $locale);
        foreach ($papers as $paper) {
            expect(app(PaperPage::class)->of($paper)->html)->not->toContain('Unwritten', (string) $payer->phone_enc, $patient->id, $own->id);
        }
    }

    expect($given)->toHaveCount(6);
    foreach ($given as $values) {
        // A new value on the paper is looked at here first: is it somebody's name?
        expect(array_diff(array_keys($values), ['__env', 'app', 'errors']))->toEqualCanonicalizing(['locale', 'isTest', 'issuer', 'kind', 'number', 'facts', 'lines', 'total', 'inWords', 'paidBy'])
            ->and(array_diff(array_keys($values['facts']), ['papers.number', 'papers.date', 'papers.of_receipt', 'papers.for']))->toBe([])
            ->and(array_keys($values['issuer']))->toBe(['name', 'address', 'phone', 'bin']);
    }
});
