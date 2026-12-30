<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\StatementPage;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The paper of one payment to a doctor (FR-DPT-05), made when somebody asks for it and kept nowhere: what it says never changes, so it can be
 * made again at any time. The address is signed and short-lived, and the door behind it asks again whose payment it is.
 */
final readonly class StatementFile
{
    public function __construct(private DoctorPayees $doctors, private StatementPage $page, private PdfMaker $maker, private SettingsService $settings, private Clock $clock) {}

    public function address(string $itemId): string
    {
        return URL::temporarySignedRoute('console.earnings.statements.show', $this->clock->now()->addMinutes($this->settings->int('files.url_minutes')), ['item' => $itemId]);
    }

    /**
     * @throws NotFoundHttpException unknown, not paid, or not the payment of this doctor
     * @throws PaymentProblem statement_not_made (503): the PDF maker is away
     */
    public function toDoctor(User $user, string $itemId): Response
    {
        $doctorId = $this->doctors->doctorOf($user->id);
        $item = $doctorId === null ? null : PayoutItem::query()->whereKey($itemId)->where('doctor_id', $doctorId)->where('status', 'paid')->whereNull('returned_at')->first();
        if ($item === null) {
            throw new NotFoundHttpException;
        }
        try {
            $pdf = $this->maker->make($this->page->of($item, $user));
        } catch (PdfNotMade $e) {
            report($e);

            throw new PaymentProblem('statement_not_made', 503);
        }

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=statement-{$item->id}.pdf",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }
}
