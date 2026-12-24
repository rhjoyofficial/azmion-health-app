<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Requests;

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\UiPreferences;
use App\Modules\Web\Support\SiteRedirect;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;

/**
 * What the address of the public doctor list may ask for (plan-WP-10 decisions 8 and 28). Anyone may call it, so each value
 * is checked here before the doctor contract sees it. A bad one is never an error page: the visitor is sent on, once, to
 * the same list with the values that passed. A parameter that is not named here is ignored.
 */
final class DoctorSearchRequest extends FormRequest
{
    private const int MAX_FEE_TAKA = 1_000_000;

    private const array FILTERS = ['speciality', 'language', 'sex', 'fee_min', 'fee_max', 'available_from'];

    private DirectoryOptions $options;

    /** @var array{first: string, last: string} */
    private array $days;

    /** @return array<string, list<mixed>> */
    public function rules(PublicDoctorDirectory $doctors, SettingsService $settings, Clock $clock): array
    {
        $this->options = $doctors->options(UiPreferences::for($this)->locale());
        $today = $clock->now();
        $this->days = [
            'first' => DhakaTime::date($today),
            'last' => DhakaTime::date($today->addDays($settings->int('booking.max_days_ahead'))),
        ];
        $fee = ['bail', 'nullable', 'string', 'regex:/\A\d{1,7}\z/', 'integer', 'max:'.self::MAX_FEE_TAKA];

        return [
            // 2 to 60 characters, none of them a control character; bytes that are no UTF-8 match nothing.
            'q' => ['bail', 'nullable', 'string', 'regex:/\A\P{Cc}{2,60}\z/u'],
            'filter' => ['bail', 'nullable', 'array'],
            'filter.speciality' => ['bail', 'nullable', 'string', 'max:80', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'filter.language' => ['bail', 'nullable', 'string', Rule::in($this->options->languages)],
            'filter.sex' => ['bail', 'nullable', 'string', Rule::in($this->options->sexes)],
            'filter.fee_min' => $fee,
            'filter.fee_max' => $fee,
            'filter.available_from' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', "after_or_equal:{$this->days['first']}", "before_or_equal:{$this->days['last']}"],
            'cursor' => ['bail', 'nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,'.PublicDoctorDirectory::MAX_CURSOR.'}\z/'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            [$min, $max] = [$this->filter('fee_min'), $this->filter('fee_max')];
            if ($min !== null && $max !== null && ! $validator->errors()->hasAny(['filter.fee_min', 'filter.fee_max']) && (int) $min > (int) $max) {
                // Neither of the two is the wrong one, so both go.
                $validator->errors()->add('filter.fee_min', 'order')->add('filter.fee_max', 'order');
            }
        }];
    }

    /**
     * The address alone: a body sent along with a GET is not read.
     *
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        return $this->query->all();
    }

    public function filters(): DoctorFilters
    {
        $from = $this->filter('available_from');

        return new DoctorFilters(
            q: $this->text('q'),
            speciality: $this->filter('speciality'),
            language: $this->filter('language'),
            sex: $this->filter('sex'),
            feeMinTaka: $this->fee('fee_min'),
            feeMaxTaka: $this->fee('fee_max'),
            availableFrom: $from === null ? null : DhakaTime::dayStart($from),
        );
    }

    /**
     * The filters in force for the form of the page.
     *
     * @return array{q: string|null, speciality: string|null, language: string|null, sex: string|null, feeMinTaka: int|null, feeMaxTaka: int|null, availableFrom: string|null}
     */
    public function shown(): array
    {
        return [
            'q' => $this->text('q'),
            'speciality' => $this->filter('speciality'),
            'language' => $this->filter('language'),
            'sex' => $this->filter('sex'),
            'feeMinTaka' => $this->fee('fee_min'),
            'feeMaxTaka' => $this->fee('fee_max'),
            'availableFrom' => $this->filter('available_from'),
        ];
    }

    public function cursor(): ?string
    {
        return $this->text('cursor');
    }

    /** What the form offers, read once for the checks and the page. */
    public function options(): DirectoryOptions
    {
        return $this->options;
    }

    /** @return array{first: string, last: string} the first and the last Dhaka day the list can be asked for */
    public function days(): array
    {
        return $this->days;
    }

    /** The first page of the same search: the answer to a cursor the contract cannot use. */
    public function toFirstPage(): RedirectResponse
    {
        return $this->toList([]);
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException($this->toList($validator->errors()->keys()));
    }

    /**
     * The same list with the values that passed. The cursor always goes: it is the place in the list of the very filters it
     * was made for, and one of the two was just refused.
     *
     * @param  array<string>  $refused  names as in rules()
     */
    private function toList(array $refused): RedirectResponse
    {
        $filter = [];
        foreach (self::FILTERS as $name) {
            if (array_intersect(['filter', "filter.{$name}"], $refused) === []) {
                $filter[$name] = $this->filter($name);
            }
        }

        return SiteRedirect::toList('site.doctors', UiPreferences::for($this)->locale(), [
            'q' => in_array('q', $refused, true) ? null : $this->text('q'),
            'filter' => $filter,
        ]);
    }

    private function text(string $name): ?string
    {
        $value = $this->query->all()[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function filter(string $name): ?string
    {
        $filter = $this->query->all()['filter'] ?? null;
        $value = is_array($filter) ? ($filter[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function fee(string $name): ?int
    {
        $taka = $this->filter($name);

        return $taka === null ? null : (int) $taka;
    }
}
