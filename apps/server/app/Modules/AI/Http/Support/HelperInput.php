<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Support;

use App\Models\User;
use App\Modules\AI\Actions\Helper\Pressed;
use App\Modules\AI\Actions\Helper\SendHelperMessage;
use App\Modules\AI\Actions\Helper\SentLine;
use App\Modules\AI\Actions\Helper\ShowTalk;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/** What somebody sends to the helper, the same for the website and the apps. */
final readonly class HelperInput
{
    public function __construct(private SendHelperMessage $send, private ShowTalk $show) {}

    /**
     * Nothing here has a rule: a rule would say no before the words of a danger are read (SendHelperMessage).
     *
     * @return array<string, mixed>
     */
    public function send(User $user, string $talkId, mixed $key, mixed $text, mixed $topic, mixed $medicine, mixed $value): array
    {
        [$key, $text, $topic, $medicine, $value] = array_map(static fn (mixed $one): ?string => is_string($one) && $one !== '' ? $one : null, [$key, $text, $topic, $medicine, $value]);
        $sent = $this->send->handle($user, $talkId, Str::isUuid($key) ? strtolower($key) : (string) Str::uuid7(), $text ?? '',
            $topic === null && $medicine === null && $value === null ? null : new Pressed($topic, $medicine, $value));

        return ['talk' => $this->after($user, $sent), 'isDanger' => $sent->isDanger, 'isKept' => $sent->isKept];
    }

    /** @return list<string> the ids of the lines that go to a doctor */
    public static function lines(Request $request): array
    {
        /** @var array{lines: list<string>} $given */
        $given = $request->validate(['lines' => ['present', 'list', 'max:200'], 'lines.*' => ['bail', 'required', 'string', 'uuid', 'distinct']]);

        return array_map(strtolower(...), $given['lines']);
    }

    /** @return array<string, mixed>|null null: the warning goes out although the talk cannot be read; the page has 999 of its own */
    private function after(User $user, SentLine $sent): ?array
    {
        try {
            return $this->show->handle($user, $sent->talkId);
        } catch (Throwable $failure) {
            if ($sent->isKept) {
                throw $failure;
            }
            report($failure);

            return null;
        }
    }
}
