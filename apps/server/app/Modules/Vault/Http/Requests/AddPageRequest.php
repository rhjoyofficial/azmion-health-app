<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/** One page of an upload (plan-WP-18 decision 9): its place among the announced pages, and the picture. What the picture is, the Action asks. */
final class AddPageRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page_no' => ['bail', 'required', 'integer', 'between:1,'.$this->announced()],
            'file' => ['bail', 'required', 'file'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['page_no.between' => Words::get('vault.form.page_no', ['max' => $this->announced()])];
    }

    public function pageNo(): int
    {
        return $this->integer('page_no');
    }

    public function picture(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw new LogicException('the rules ask for one file');
    }

    /** Of an upload of somebody else nothing is said: the Action answers 404. */
    private function announced(): int
    {
        $upload = UploadSession::query()->where('person_id', BindPerson::person($this)->id)->where('user_id', VaultPages::user($this)->id)
            ->find(strtolower((string) $this->route('upload')));

        return $upload->page_count ?? PHP_INT_MAX;
    }
}
