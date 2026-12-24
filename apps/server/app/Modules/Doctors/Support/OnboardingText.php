<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Illuminate\Support\Facades\DB;

/**
 * The newest published text a doctor agrees to (plan-WP-11 decision 9), in the language asked for, else in the other one.
 * The Bangla and the English text of one version are two rows; which of them was read is what the consent row keeps.
 *
 * @phpstan-type Text array{version: int, title: string, body: list<string>, isDraft: bool}
 */
final class OnboardingText
{
    /** The mark of a text no lawyer has seen yet (`Accounts\Support\ConsentPages` prints the same one). */
    private const string DRAFT_MARK = '[DRAFT]';

    public function __construct(private readonly DoctorConsentStatus $status) {}

    /** @return Text a page without a published text shows version 0 and nothing to agree to */
    public function forPage(string $locale): array
    {
        $row = $this->row($locale);
        if ($row === null) {
            return ['version' => 0, 'title' => '', 'body' => [], 'isDraft' => false];
        }
        $paragraphs = array_map(trim(...), preg_split('/\R{2,}/', $row->body) ?: []);

        return [
            'version' => $row->version,
            'title' => $row->title,
            'body' => array_values(array_filter($paragraphs, fn (string $paragraph): bool => $paragraph !== '')),
            'isDraft' => str_contains($row->body, self::DRAFT_MARK),
        ];
    }

    /**
     * The id of the row the doctor read.
     *
     * @throws DoctorProblem 422 `doctor_consent_required`: no text, or a newer one than the page showed
     */
    public function idOf(int $shownVersion, string $locale): string
    {
        $row = $this->row($locale);
        if ($row === null || $row->version !== $shownVersion) {
            throw new DoctorProblem('doctor_consent_required', 422, 'consent', 'doctors');
        }

        return $row->id;
    }

    /** @return object{id: string, version: int, title: string, body: string}|null */
    private function row(string $locale): ?object
    {
        $row = DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)->where('status', 'published')
            ->where('version', $this->status->currentVersion())
            ->orderByRaw('(locale = ?) DESC', [$locale])->first(['id', 'version', 'title', 'body']);

        return $row === null ? null : (object) [
            'id' => (string) $row->id, 'version' => (int) $row->version, 'title' => (string) $row->title, 'body' => (string) $row->body,
        ];
    }
}
