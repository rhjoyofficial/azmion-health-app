<?php

declare(strict_types=1);

namespace App\Http\Dev;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Core\Phone\BdPhone;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * AD-61 message log (plan-WP-07 decision 8, R22), page `dev/messages` with MessageLogPageProps
 * (resources/js/types/auth-pages.d.ts). On a developer PC in sample mode the sign-in codes are written to
 * `message_logs` instead of being sent; this lists the last 50 SMS and email rows, newest first: masked number, purpose,
 * Dhaka time (sent as UTC, shown by the page) and the text with the code. No sign-in: the codes are what a tester
 * needs to sign in. `filter[phone]` matches one exact number through its blind index. Checks all four locks again.
 */
final class MessageLogController
{
    public const int LIMIT = 50;

    public function __invoke(Request $request): Response
    {
        abort_unless(DevMessageRoutes::enabled(), 404);

        $typed = $request->input('filter.phone');
        $filter = is_string($typed) && trim($typed) !== '' ? trim($typed) : null;

        $query = MessageLog::query()
            ->whereIn('channel', ['sms', 'email'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT);

        $e164 = $filter === null ? null : BdPhone::tryParse($filter);
        $rows = match (true) {
            $filter === null => $query->get(),
            $e164 === null => collect(),
            default => $query->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $e164)))->get(),
        };

        // Codes on screen: never cached, never kept readable in the browser history (R20).
        Inertia::encryptHistory();

        $response = Inertia::render('dev/messages', [
            'rows' => $rows->map(fn (MessageLog $row): array => [
                'id' => $row->id,
                'channel' => $row->channel,
                'toMasked' => $row->to_masked,
                'purpose' => $row->template_key,
                'sentAt' => $row->created_at->utc()->toIso8601ZuluString(),
                'body' => $row->body_enc,
            ])->values()->all(),
            'phoneFilter' => $filter,
            'actions' => ['search' => '/dev/messages'],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
