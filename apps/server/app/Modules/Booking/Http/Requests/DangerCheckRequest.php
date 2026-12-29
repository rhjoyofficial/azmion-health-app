<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An answer to the danger questions: the list that was shown and the ids of what was ticked, empty for "none of these". An id
 * nobody knows is no mistake of the form: CheckDangerSigns judges it. The ticked ids are never flashed (`signs`, bootstrap/app.php).
 */
final class DangerCheckRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['bail', 'required', 'string', 'uuid'],
            'signs' => ['bail', 'present', 'array', 'list', 'max:50'],
            'signs.*' => ['bail', 'required', 'string', 'uuid'],
            // Where the website goes on with a clear answer (BookingWay::next()).
            'to' => ['bail', 'sometimes', 'nullable', 'string', 'in:instant'],
            // The app alone sends these two; the website names the person in the address.
            'person_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
            'upazila' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function version(): string
    {
        return strtolower($this->string('version')->toString());
    }

    /** @return list<string> */
    public function signs(): array
    {
        /** @var list<string> $signs */
        $signs = $this->validated('signs');

        return array_values(array_unique(array_map(strtolower(...), $signs)));
    }

    /** For whom the app asks; null for the own person. */
    public function personId(): ?string
    {
        return $this->id('person_id');
    }

    /** The place whose hospitals are wanted; null when none was named. */
    public function upazila(): ?string
    {
        return $this->id('upazila');
    }

    private function id(string $name): ?string
    {
        $id = $this->input($name);

        return is_string($id) ? strtolower($id) : null;
    }
}
