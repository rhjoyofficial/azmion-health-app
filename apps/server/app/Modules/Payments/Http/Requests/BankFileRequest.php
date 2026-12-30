<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Sheets\SheetReader;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Payments\Support\BankColumns;
use App\Modules\Payments\Support\BankFile;
use App\Modules\Payments\Support\BankFileOrder;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/** The file of the bank, the days it is about, the sum on our bank statement, and which heading is what (plan-WP-13 decision 43). */
final class BankFileRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(Clock $clock): array
    {
        $heading = ['string', 'max:100'];

        return [
            // Only the size: what the file is, the reader sees from its bytes.
            'file' => ['bail', 'required', 'file', 'max:'.intdiv(SheetReader::MAX_BYTES, 1024)],
            'from' => ['bail', 'required', 'date_format:Y-m-d'],
            'to' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.DhakaTime::date($clock->now())],
            'paid' => ['bail', 'required', 'string', 'max:24', static function (string $field, mixed $value, Closure $fail): void {
                if (! is_string($value) || BankFile::paisa($value) === null) {
                    $fail(Words::get('payment_errors.bank_file_paid'));
                }
            }],
            'number' => ['bail', 'required', ...$heading],
            'amount' => ['bail', 'required', ...$heading, 'different:number'],
            'fee' => ['bail', 'required', ...$heading, 'different:number', 'different:amount'],
            'day' => ['bail', 'nullable', ...$heading, 'different:number', 'different:amount', 'different:fee'],
        ];
    }

    /** A Bangla keyboard writes the sum in its own digits. */
    protected function prepareForValidation(): void
    {
        $paid = $this->input('paid');
        if (is_string($paid)) {
            $this->merge(['paid' => str_replace(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], trim($paid))]);
        }
    }

    public function order(string $gateway): BankFileOrder
    {
        $file = $this->file('file');
        if (! $file instanceof UploadedFile) {
            throw new LogicException('The rules let no request without its file through.');
        }
        $day = $this->string('day')->trim()->value();

        return new BankFileOrder(
            gateway: $gateway, path: $file->getPathname(), name: mb_substr($file->getClientOriginalName(), 0, 200),
            columns: new BankColumns($this->heading('number'), $this->heading('amount'), $this->heading('fee'), $day === '' ? null : $day),
            from: $this->string('from')->value(), to: $this->string('to')->value(), paidPaisa: (int) BankFile::paisa($this->string('paid')->value()),
        );
    }

    private function heading(string $what): string
    {
        return $this->string($what)->trim()->value();
    }
}
