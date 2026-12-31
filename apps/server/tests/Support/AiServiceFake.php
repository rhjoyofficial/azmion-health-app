<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Closure;
use Database\Seeders\Core\AiVendorSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as WebRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * The AI service as services/ai/openapi.yaml describes it, for tests of our side. Nothing leaves the house. It computes the signatures
 * itself, from the text of the contract, and not with the class it is the counterpart of.
 */
final class AiServiceFake
{
    private const string REQUEST_SECRET = 'request-secret-for-the-tests-0123456789';

    private const string ANSWER_SECRET = 'answer-secret-for-the-tests-01234567890';

    /** @var array<string, array{hash: string, body: array<string, mixed>}> the tasks it has */
    public array $tasks = [];

    /** @var array<string, string> the sounds that were brought */
    public array $sounds = [];

    /** @var list<string> */
    public array $deleted = [];

    /** @var list<array{method: string, path: string, body: string, signature: string, at: int, row: string|null, depth: int}> every call, and how the job stood in the database then */
    public array $calls = [];

    /** @var array<string, array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>> kind => what it answers, or who says it when the task is read */
    public array $results = ['evaluation' => ['text' => 'I am here.']];

    public ?string $error = null;

    /** How many more questions get "still running". */
    public int $running = 0;

    /** @var list<Closure(Request): mixed> answers in place of the usual ones, one for each call; null: the usual one */
    public array $instead = [];

    /** No answer to these methods at all. @var list<string> */
    public array $silent = [];

    /** Everything signed up to this moment is refused, as after a start. */
    public int $deafUntil = 0;

    /** @var array<string, int|string> */
    public array $usage = ['model' => 'practice-1', 'input_tokens' => 120, 'output_tokens' => 30, 'audio_seconds' => 0, 'cost_usd_micros' => 1500, 'latency_ms' => 40];

    /** Runs while the service works on a task. */
    public ?Closure $meanwhile = null;

    /** The vendors and the service. The settings must be seeded. */
    public static function boot(): self
    {
        (new AiVendorSeeder)->run();

        return self::answers();
    }

    public static function answers(): self
    {
        $service = new self;
        config(['core.ai.url' => 'http://ai:8000']);
        Http::preventStrayRequests();
        Http::fake($service->answer(...));

        return $service;
    }

    public static function setting(string $key, mixed $value, ?SettingScope $scope = null): void
    {
        // Between two requests: the system actor changes a setting from the console only (MarkHttpRequest).
        app()->instance('request', WebRequest::create('/'));
        app(SettingsService::class)->asSystem()->set($key, $value, $scope ?? SettingScope::global(), 'for a test');
    }

    /** It was started anew: it knows nothing any more and is deaf for six seconds. */
    public function restart(): void
    {
        $this->tasks = $this->sounds = $this->deleted = [];
        $this->deafUntil = $this->now() + 5;
    }

    /** @return list<string> "POST /v1/jobs" and so on; ids are cut off */
    public function said(): array
    {
        return array_map(static fn (array $call): string => $call['method'].' '.preg_replace('~/[0-9a-f-]{36}$~', '', $call['path']), $this->calls);
    }

    public function answer(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (parse_url($request->url(), PHP_URL_HOST) !== 'ai') {
            throw new LogicException('a call to a stranger');
        }
        $call = [
            'method' => $request->method(), 'path' => $path, 'body' => $request->body(), 'signature' => $request->header('X-Signature')[0] ?? '',
            'at' => (int) ($request->header('X-Timestamp')[0] ?? 0),
        ];
        $id = $path === '/v1/jobs' ? (string) json_decode($request->body(), true)['id'] : basename($path);
        $this->calls[] = $call + ['row' => DB::table('ai_jobs')->where('id', $id)->value('status'), 'depth' => DB::transactionLevel()];
        $instead = array_shift($this->instead);
        if ($instead !== null) {
            return $instead($request);
        }
        if (in_array($request->method(), $this->silent, true)) {
            throw new ConnectionException('cURL error 28: http://ai:8000'.$path.' took too long');
        }
        $contentHash = hash('sha256', $request->body());
        $isMine = hash_equals(self::sign(self::REQUEST_SECRET, $call['method'], $path, (string) $call['at'], $contentHash), $call['signature'])
            && $contentHash === $request->header('X-Content-SHA256')[0] && $call['at'] > $this->deafUntil && abs($this->now() - $call['at']) <= 5;
        if (! $isMine) {
            return Http::response(['error' => 'bad_signature'], 401);
        }

        return match (true) {
            $request->method() === 'PUT' && $path === "/v1/sounds/{$id}" => $this->sound($request, $id),
            $request->method() === 'POST' && $path === '/v1/jobs' => $this->task($request, $id, $contentHash),
            $request->method() === 'GET' && $path === "/v1/jobs/{$id}" => isset($this->tasks[$id]) ? $this->told($request, $id) : self::signed($request, $id, 404, ['error' => 'unknown_job']),
            $request->method() === 'DELETE' && $path === "/v1/jobs/{$id}" => $this->forget($request, $id),
            default => throw new LogicException('a call the contract does not know: '.$request->method().' '.$path),
        };
    }

    /** An answer as the service signs it. @param array<string, mixed>|string|null $content */
    public static function signed(Request $request, string $about, int $status, array|string|null $content = null, string $secret = self::ANSWER_SECRET): PromiseInterface
    {
        $body = is_array($content) ? (string) json_encode($content, JSON_UNESCAPED_UNICODE) : (string) $content;
        $at = (string) app(Clock::class)->now()->getTimestamp();
        $contentHash = hash('sha256', $body);

        return Http::response($body, $status, [
            'X-Timestamp' => $at, 'X-Content-SHA256' => $contentHash,
            'X-Signature' => self::sign($secret, $request->header('X-Signature')[0], $about, (string) $status, $at, $contentHash),
        ]);
    }

    private static function sign(string $secret, string ...$parts): string
    {
        return hash_hmac('sha256', implode("\n", ['v1', ...$parts]), $secret);
    }

    private function sound(Request $request, string $id): PromiseInterface
    {
        if (in_array($id, $this->deleted, true)) {
            return self::signed($request, $id, 410, ['error' => 'forgotten']);
        }
        $this->sounds[$id] = $request->body();

        return self::signed($request, $id, 204);
    }

    private function task(Request $request, string $id, string $contentHash): PromiseInterface
    {
        /** @var array<string, mixed> $body */
        $body = json_decode($request->body(), true);
        $refusal = match (true) {
            in_array($id, $this->deleted, true) => [410, 'forgotten'],
            isset($this->tasks[$id]) && $this->tasks[$id]['hash'] !== $contentHash => [409, 'other_content'],
            in_array($body['kind'], ['voice_note_summary', 'transcribe_track'], true) && ! isset($this->sounds[$id]) && ! isset($this->tasks[$id]) => [409, 'no_sound'],
            default => null,
        };
        if ($refusal !== null) {
            return self::signed($request, $id, $refusal[0], ['error' => $refusal[1]]);
        }
        $this->tasks[$id] = ['hash' => $contentHash, 'body' => $body];

        return $this->told($request, $id);
    }

    private function told(Request $request, string $id): PromiseInterface
    {
        if ($this->running > 0) {
            $this->running--;

            return self::signed($request, $id, 202, ['id' => $id, 'status' => 'running', 'error' => null, 'result' => null, 'usage' => null]);
        }
        // Read first: what happens meanwhile may take the task back.
        $result = $this->results[(string) $this->tasks[$id]['body']['kind']];
        $result = $result instanceof Closure ? $result($this->tasks[$id]['body']) : $result;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($id);
        }

        return self::signed($request, $id, 200, ['id' => $id, 'status' => $this->error === null ? 'done' : 'failed', 'error' => $this->error,
            'result' => $this->error === null ? $result : null, 'usage' => $this->usage]);
    }

    private function forget(Request $request, string $id): PromiseInterface
    {
        unset($this->tasks[$id], $this->sounds[$id]);
        $this->deleted[] = $id;

        return self::signed($request, $id, 204);
    }

    private function now(): int
    {
        return app(Clock::class)->now()->getTimestamp();
    }
}
