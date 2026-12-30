<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Requests;

use App\Core\Ui\Words;
use App\Modules\Calls\Http\Support\CallRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/** One picture of a paper. What the picture is, the store asks. */
final class SendPaperRequest extends FormRequest
{
    /** Who does not belong here gets the 404 before a word about the file. */
    public function authorize(): bool
    {
        CallRequest::of($this);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['file' => ['bail', 'required', 'file']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['file.*' => Words::get('call_errors.paper_missing')];
    }

    public function picture(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw new LogicException('the rules ask for one file');
    }
}
