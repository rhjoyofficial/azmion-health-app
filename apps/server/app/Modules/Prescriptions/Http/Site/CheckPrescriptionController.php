<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Site;

use App\Modules\Prescriptions\Reads\CheckPaper;
use App\Modules\Prescriptions\Support\CheckAddress;
use App\Modules\Prescriptions\Support\PaperState;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET and POST /{locale}/rx/{code}/{version}: is this paper ours (plan-WP-17 decisions 32 to 35)? Open to everybody, without a session, a
 * cookie or a script. The page shows under every address that was ever printed on a paper, and under no other name.
 */
final readonly class CheckPrescriptionController
{
    public function __construct(private CheckPaper $papers, private CheckAddress $addresses, private CheckPageView $page) {}

    public function show(Request $request, string $locale, string $code, string $version): Response
    {
        return $this->page->paper($locale, $this->base($request), $request->getPathInfo(), $this->papers->look(strtoupper($code), (int) $version));
    }

    /** The six digits of the paper. Nothing is written: a form without a session needs no token against a foreign one. */
    public function compare(Request $request, string $locale, string $code, string $version): Response
    {
        $base = $this->base($request);
        $code = strtoupper($code);
        $paper = $this->papers->look($code, (int) $version);
        $compared = $problem = null;
        if ($paper->state === PaperState::Genuine && $paper->hasNumber) {
            $number = self::digits($request->input('number'));
            try {
                $compared = strlen($number) === 6 ? $this->papers->compare($code, (int) $version, $number, (string) $request->ip(), $locale) : null;
                $problem = $compared === null ? 'wrong_number' : null;
            } catch (RxProblem) {
                $problem = 'too_many_numbers';
            }
        }

        return $this->page->paper($locale, $base, $request->getPathInfo(), $paper, $compared, $problem);
    }

    private function base(Request $request): string
    {
        return $this->addresses->printedAs($request->getHost()) ?? abort(404);
    }

    /** Typed on any keyboard: Bangla digits, and a space in the middle as on the paper. */
    private static function digits(mixed $typed): string
    {
        $latin = strtr(is_string($typed) ? mb_substr($typed, 0, 40) : '', array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range('0', '9')));

        return (string) preg_replace('/[^0-9]/', '', $latin);
    }
}
