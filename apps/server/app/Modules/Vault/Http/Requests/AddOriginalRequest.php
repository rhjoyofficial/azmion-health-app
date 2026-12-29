<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/** The PDF the pages of an upload were made from (plan-WP-18 decision 7). What the file is, the Action asks. */
final class AddOriginalRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['file' => ['bail', 'required', 'file']];
    }

    public function pdf(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw new LogicException('the rules ask for one file');
    }
}
