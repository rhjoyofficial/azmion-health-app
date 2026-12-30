<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Requests;

use App\Core\Time\Clock;
use App\Modules\Calls\Http\Support\CallRequest;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** One minute of the own line (CallMinute in calls-pages.d.ts), as the browser counted it. */
final class CallMinuteRequest extends FormRequest
{
    /** A browser that was away for a moment brings its minutes after; nothing older. */
    private const int BACK = 3;

    public function authorize(): bool
    {
        CallRequest::of($this);

        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(Clock $clock): array
    {
        return [
            'minute' => ['bail', 'required', 'string', 'date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.v\Z', function (string $attribute, mixed $value, Closure $fail) use ($clock): void {
                $minute = CarbonImmutable::parse((string) $value);
                $now = $clock->now()->utc()->startOfMinute();
                if (! $minute->equalTo($minute->startOfMinute()) || $minute->greaterThan($now) || $minute->lessThan($now->subMinutes(self::BACK))) {
                    $fail('This minute is not one of the last three.');
                }
            }],
            'kbps' => ['present', 'nullable', 'integer', 'between:0,1000000'],
            'lost' => ['present', 'nullable', 'integer', 'between:0,1000'],
            'delay_ms' => ['present', 'nullable', 'integer', 'between:0,600000'],
            'quality' => ['present', 'nullable', 'string', 'in:excellent,good,poor,lost'],
            'video_on' => ['required', 'boolean'],
        ];
    }

    public function minute(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('minute')->toString())->utc();
    }

    /** @return array{bitrate_kbps: int|null, packet_loss_pm: int|null, rtt_ms: int|null, quality: string|null, video_on: bool} */
    public function numbers(): array
    {
        $whole = fn (string $key): ?int => $this->input($key) === null ? null : $this->integer($key);

        return [
            'bitrate_kbps' => $whole('kbps'), 'packet_loss_pm' => $whole('lost'), 'rtt_ms' => $whole('delay_ms'),
            'quality' => $this->input('quality') === null ? null : $this->string('quality')->toString(), 'video_on' => $this->boolean('video_on'),
        ];
    }
}
