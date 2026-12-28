<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Notify\LongestText;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Pot;
use App\Core\Notify\TemplateRenderer;
use App\Core\Notify\TemplateStatus;
use App\Core\Settings\Models\SettingChange;
use App\Core\Ui\BrandTheme;
use App\Core\Ui\Words;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * What a message text may say (plan-WP-15 decisions 5, 10 and 19): asked when a draft is saved and again when it is published or an
 * old one is put back, because the list of medicines, our name and the rules can have changed meanwhile.
 */
final class TextRules
{
    /** The database takes ten parts; a longer name of ours must still find room. */
    public const int MOST_PARTS = 6;

    /** Without them the message is of no use: the code, or the way to say no. */
    private const array NEVER_LEFT_OUT = ['code', 'link'];

    /** Until NoticeRules has its method for it. */
    private const array IN_A_TITLE = ['brand'];

    private const string PLACEHOLDER = '/\{\{\s*[a-z][a-z0-9_]*\s*\}\}/';

    public function __construct(
        private readonly TemplateRenderer $renderer,
        private readonly LongestText $longest,
        private readonly FixedWords $fixed,
    ) {}

    /**
     * @param  bool  $isOld  words of before are put back: then a name we had before is refused too
     *
     * @throws ValidationException every wrong field with its words
     */
    public function check(NotificationTemplate $text, ?NotificationTemplate $live, ?string $title, string $body, bool $isOld = false): void
    {
        $values = $this->values($text);
        $names = self::ourNames($isOld);
        $wrong = ['body' => trim($body) === '' ? self::words('body_missing') : $this->wrongIn($text, $body, $values, $names)];
        if ($text->channel !== NotifyChannel::Sms) {
            $wrong['title'] = trim((string) $title) === '' ? self::words('title_missing')
                : ($this->wrongInTitle((string) $title) ?? $this->wrongIn($text, (string) $title, $values, $names));
        }

        if ($wrong['body'] === null) {
            $left = array_values(array_diff($this->mustKeep($live), $this->renderer->placeholders($title.' '.$body)));
            $wrong['body'] = match (true) {
                $left !== [] => self::words('value_missing', ['list' => self::listed($left)]),
                ($this->parts($text, $body) ?? 0) > self::MOST_PARTS => self::words('too_long', ['n' => self::MOST_PARTS]),
                default => null,
            };
        }

        $wrong = array_filter($wrong, static fn (?string $words): bool => $words !== null);
        if ($wrong !== []) {
            throw ValidationException::withMessages($wrong);
        }
    }

    /**
     * A text of the ordinary or the critical pot that costs more than one SMS goes out only when somebody has said yes to that number
     * of parts. Our name may have grown since the page was opened: then it is asked again.
     *
     * @throws ValidationException
     */
    public function checkCost(NotificationTemplate $text, string $body, ?int $accepted): void
    {
        $costs = $this->costs($text, $body);
        if ($costs !== null && $accepted !== $costs) {
            throw ValidationException::withMessages(['accept_parts' => self::words('costs', ['n' => $costs])]);
        }
    }

    /**
     * How many SMS it is with the longest values; null: no SMS.
     *
     * @param  string|null  $brand  our name in the language of the text, when the caller has read it already (a list)
     */
    public function parts(NotificationTemplate $text, string $body, ?string $brand = null): ?int
    {
        return $text->channel === NotifyChannel::Sms ? $this->longest->parts($body, $brand ?? self::brand($text->locale)) : null;
    }

    /** The parts somebody has to say yes to; null: nobody is asked. */
    public function costs(NotificationTemplate $text, string $body): ?int
    {
        $parts = $this->parts($text, $body);

        return $parts !== null && $parts > 1 && in_array(NoticeRules::of($text->key)?->pot, [Pot::Normal, Pot::Critical], true) ? $parts : null;
    }

    /**
     * What the text may name: what NoticeRules allows this channel, and of that only what the sender gives. A value that nobody gives
     * would stop the message, so the list comes from the versions that have been sent, in both languages.
     *
     * @return list<string>
     */
    public function values(NotificationTemplate $text): array
    {
        $given = ['brand'];
        $sent = NotificationTemplate::query()->where('key', $text->key)->where('channel', $text->channel->value)
            ->where('status', '<>', TemplateStatus::Draft->value)->orderBy('version')->orderBy('locale')->get(['title', 'body']);
        foreach ($sent as $version) {
            $given = [...$given, ...$this->renderer->placeholders($version->title.' '.$version->body)];
        }
        $given = array_values(array_unique($given));
        $allowed = NoticeRules::valuesFor($text->channel, $text->key);

        return $allowed === null ? $given : array_values(array_intersect($given, $allowed));
    }

    /** @return list<string> of these, what its title may name: a title is seen alone, also by somebody who may no longer read the text */
    public function titleValues(NotificationTemplate $text): array
    {
        return $text->channel === NotifyChannel::Sms ? [] : array_values(array_intersect($this->values($text), self::IN_A_TITLE));
    }

    /** @return list<string> what the published text holds and the next one must hold too */
    public function mustKeep(?NotificationTemplate $live): array
    {
        if ($live === null) {
            return [];
        }
        $has = $this->renderer->placeholders($live->title.' '.$live->body);

        return preg_match('/\A(?:otp|security)\./', $live->key) === 1 ? $has : array_values(array_intersect($has, self::NEVER_LEFT_OUT));
    }

    public static function brand(string $locale): string
    {
        return BrandTheme::for(Request::create('/'))->name($locale);
    }

    private function wrongInTitle(string $title): ?string
    {
        $shown = array_diff($this->renderer->placeholders($title), self::IN_A_TITLE);

        return $shown === [] ? null : self::words('title_value', ['list' => self::listed(array_values($shown))]);
    }

    /**
     * @param  list<string>  $values
     * @param  list<string>  $names
     */
    private function wrongIn(NotificationTemplate $text, string $words, array $values, array $names): ?string
    {
        $foreign = array_values(array_diff($this->renderer->placeholders($words), $values));
        // What is filled in stands as one letter, so that "{{brand}}.com" is an address too.
        $rest = (string) preg_replace(self::PLACEHOLDER, 'x', $words);
        $word = $text->channel === NotifyChannel::InApp ? null : $this->fixed->firstIn($rest);

        return match (true) {
            $foreign !== [] => self::words('value_not_allowed', ['list' => self::listed($foreign)]),
            preg_match('/[{}]/', $rest) === 1 => self::words('bracket'),
            self::hasAddress($rest) => self::words('address', ['place' => '{{link}}']),
            self::holdsOneOf($names, $rest) => self::words('our_name', ['place' => '{{brand}}']),
            $word !== null => self::words('fixed_word', ['word' => $word]),
            default => null,
        };
    }

    /** Only `{{link}}` leads somewhere, and we fill it. Letters on both sides of a dot, without a blank, are an address. */
    private static function hasAddress(string $text): bool
    {
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $text);

        return preg_match('~://|\bwww\.|[\p{L}\p{M}\p{N}]\.[\p{L}\p{M}]{2,}~iu', Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text) === 1;
    }

    /**
     * Our name in both languages as the settings have it now. A version of before can hold a name of before as letters, so whoever
     * puts one back is asked for those too; in new words such a name is a word like any other.
     *
     * @return list<string>
     */
    private static function ourNames(bool $withEarlier): array
    {
        $names = [self::brand('en'), self::brand('bn')];
        if ($withEarlier) {
            $names = [...$names, BrandTheme::DEFAULT_NAME_EN, BrandTheme::DEFAULT_NAME_BN];
            foreach (SettingChange::query()->whereIn('key', ['brand.name_en', 'brand.name_bn'])->get(['old_value', 'new_value']) as $change) {
                $names = [...$names, ...array_filter([$change->old_value, $change->new_value], is_string(...))];
            }
        }

        return array_values(array_unique($names));
    }

    /** @param  list<string>  $names */
    private static function holdsOneOf(array $names, string $text): bool
    {
        foreach ($names as $name) {
            $end = preg_match('/\p{Bengali}\z/u', $name) === 1 ? '' : '(?![\p{L}\p{M}\p{N}])';
            if (trim($name) !== '' && preg_match('/(?<![\p{L}\p{M}\p{N}])'.preg_quote(trim($name), '/').$end.'/iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $names */
    private static function listed(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '{{'.$name.'}}', $names));
    }

    /** @param  array<string, string|int>  $values */
    private static function words(string $key, array $values = []): string
    {
        return Words::get("message_texts.error.{$key}", $values);
    }
}
