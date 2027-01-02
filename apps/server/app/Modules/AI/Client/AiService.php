<?php

declare(strict_types=1);

namespace App\Modules\AI\Client;

use App\Core\Crypto\AiSignature;
use App\Core\Time\Clock;
use App\Modules\AI\Enums\Trouble;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The talk with the container `ai` (services/ai/openapi.yaml; plan-WP-20 decision 3). Every call is signed when it leaves, so a second
 * try always has a fresh signature. No answer is believed that is not signed for this very call and this very task. Nothing of a body or
 * of an address reaches a log or an exception.
 */
final class AiService
{
    private const int MOST_BYTES = 4 * 1048576;

    /** What the service says for a call whose task it could not read. */
    private const string NOBODY = '-';

    public function __construct(private readonly Clock $clock) {}

    /** The sound of a task, before the task. The same sound twice is one sound. @throws ServiceTrouble */
    public function bringSound(string $jobId, string $sound): void
    {
        $this->call('PUT', "/v1/sounds/{$jobId}", $jobId, $sound, 'application/octet-stream');
    }

    /** Gives a task. The same id with the same body is the same task, so this may always be done again. @throws ServiceTrouble */
    public function give(string $jobId, string $body): ServiceAnswer
    {
        return ServiceAnswer::read($this->call('POST', '/v1/jobs', $jobId, $body, 'application/json'), $jobId);
    }

    /** @throws ServiceTrouble */
    public function ask(string $jobId): ServiceAnswer
    {
        return ServiceAnswer::read($this->call('GET', "/v1/jobs/{$jobId}", $jobId), $jobId);
    }

    /** Stops the task there and makes the service forget it, also when it was never there. @throws ServiceTrouble */
    public function drop(string $jobId): void
    {
        $this->call('DELETE', "/v1/jobs/{$jobId}", $jobId, seconds: config()->integer('core.ai.delete_seconds'));
    }

    /** It answers a question about a task nobody ever gave it, and signs the answer. */
    public function isThere(): bool
    {
        $nobody = (string) Str::uuid7();
        try {
            $this->call('GET', "/v1/jobs/{$nobody}", $nobody, seconds: config()->integer('core.ai.delete_seconds'));
        } catch (ServiceTrouble $e) {
            return $e->trouble === Trouble::Unknown;
        }

        return false;
    }

    private function call(string $method, string $path, string $jobId, string $body = '', ?string $type = null, ?int $seconds = null): string
    {
        $at = $this->clock->now()->getTimestamp();
        $contentHash = hash('sha256', $body);
        $signature = AiSignature::call($method, $path, $at, $contentHash);
        $request = Http::connectTimeout(config()->integer('core.ai.connect_seconds'))->timeout($seconds ?? config()->integer('core.ai.total_seconds'))
            ->withoutRedirecting()
            ->withHeaders(['X-Timestamp' => (string) $at, 'X-Content-SHA256' => $contentHash, 'X-Signature' => $signature]);
        if ($type !== null) {
            $request->withBody($body, $type);
        }
        try {
            $answer = $request->send($method, config()->string('core.ai.url').$path);
        } catch (ConnectionException) {
            // Its message names the address.
            throw new ServiceTrouble(Trouble::Away);
        }

        return $this->believed($answer, $signature, $jobId);
    }

    private function believed(Response $answer, string $callSignature, string $jobId): string
    {
        $status = $answer->status();
        // An answer to a call the service does not accept cannot be signed. It leads to another try and to nothing else.
        if ($status === 401 || $status === 408) {
            throw new ServiceTrouble(Trouble::SignAgain);
        }
        $body = $answer->body();
        if (! self::isSigned($answer, $body, $callSignature, $status < 300 ? [$jobId] : [$jobId, self::NOBODY])) {
            throw new ServiceTrouble($answer->serverError() ? Trouble::Away : Trouble::NotBelieved);
        }

        return match ($status) {
            200, 202, 204 => $body,
            404 => throw new ServiceTrouble(Trouble::Unknown),
            409 => throw new ServiceTrouble($answer->json('error') === 'no_sound' ? Trouble::Unknown : Trouble::OtherContent),
            410 => throw new ServiceTrouble(Trouble::Forgotten),
            503 => throw new ServiceTrouble(Trouble::Busy),
            default => throw new ServiceTrouble($answer->serverError() ? Trouble::Away : Trouble::Refused),
        };
    }

    /** @param  list<string>  $abouts */
    private static function isSigned(Response $answer, string $body, string $callSignature, array $abouts): bool
    {
        $contentHash = hash('sha256', $body);
        if (strlen($body) > self::MOST_BYTES || ! hash_equals($contentHash, $answer->header('X-Content-SHA256'))) {
            return false;
        }
        foreach ($abouts as $about) {
            $expected = AiSignature::answer($callSignature, $about, $answer->status(), $answer->header('X-Timestamp'), $contentHash);
            if (hash_equals($expected, $answer->header('X-Signature'))) {
                return true;
            }
        }

        return false;
    }
}
