<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Ui\ThemeScript;
use Illuminate\Http\Request;

/**
 * What a browser may do on a page of ours (Content-Security-Policy, plan-WP-25 decision 24). This is the only place that writes it.
 *
 * It is the same for every page, because a browser keeps the policy of the first page while the app moves inside it. Only the page of a call
 * adds the call server: it is always loaded afresh (CallPageHeaders). No mark changes from answer to answer: the one script inside a page is
 * allowed by its fingerprint, so a page kept by a browser always fits, and there is nothing to copy out of a page or a log.
 *
 * Styles may stand in the page: the libraries of the pop-ups and messages put theirs in, and a style can send nothing away while every address
 * below is our own. Files, exports and the page that checks a paper have stricter policies of their own, and nothing is added to those.
 */
final class PagePolicy
{
    public const string REPORTS = '/policy-reports';

    private const string MORE_ADDRESSES = 'core.page_policy.more_addresses';

    /** What stops nothing we have: it holds also while the whole policy only tells. */
    private const array FLOOR = ["object-src 'none'", "base-uri 'self'", "frame-ancestors 'none'"];

    /** For a page that speaks to one more server of ours. The addresses come from the config, never from the request. */
    public static function alsoAsks(Request $request, string ...$addresses): void
    {
        $request->attributes->set(self::MORE_ADDRESSES, array_values($addresses));
    }

    /** @return array<string, string> the headers of this page; only the exact word "strict" stops, everything else tells */
    public static function headersFor(Request $request): array
    {
        /** @var list<string> $more */
        $more = $request->attributes->get(self::MORE_ADDRESSES, []);
        $whole = self::text($more);
        if (config('core.page_policy') === 'strict') {
            return ['Content-Security-Policy' => $whole];
        }

        return [
            // A call spoke to nobody but us before this policy came, so it does not wait for it.
            'Content-Security-Policy' => implode('; ', [...self::FLOOR, ...($more === [] ? [] : [self::addresses($more)])]),
            'Content-Security-Policy-Report-Only' => $whole,
        ];
    }

    /** @param  list<string>  $more */
    public static function text(array $more = []): string
    {
        return implode('; ', [
            "default-src 'self'",
            // The PDF reader and its wasm run in a worker, which follows the headers of its own file: the page needs no word for them.
            "script-src 'self' ".ThemeScript::fingerprint(),
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
            self::addresses($more),
            "frame-src 'none'",
            // The page of the bank is opened by our script after our own answer, never by a form.
            "form-action 'self'",
            ...self::FLOOR,
            'report-uri '.self::REPORTS,
        ]);
    }

    /** @param  list<string>  $more */
    private static function addresses(array $more): string
    {
        return 'connect-src '.implode(' ', ["'self'", config()->string('services.live.public_url'), ...$more]);
    }
}
