<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Modules\Doctors\Support\UploadRefusal;

/*
 * What a doctor reads when Core refuses a file (plan-WP-11 decision 13). A reason without words of its own would tell the
 * doctor that the type is wrong, so every reason Core can give is asked here, a new one too.
 */

/** A refusal with this reason, also one that Core does not give yet. */
function wp11a2_refused(string $reason): FileRefused
{
    $class = new ReflectionClass(FileRefused::class);
    $refused = $class->newInstanceWithoutConstructor();
    $class->getConstructor()?->invoke($refused, $reason, 'made by the test');

    return $refused;
}

/** @return list<string> the reason of every named constructor of FileRefused, found by itself */
function wp11a2_reasons(): array
{
    $makers = array_filter((new ReflectionClass(FileRefused::class))->getMethods(ReflectionMethod::IS_STATIC),
        fn (ReflectionMethod $method): bool => $method->isPublic());

    return array_values(array_unique(array_map(function (ReflectionMethod $method): string {
        $arguments = array_map(fn (ReflectionParameter $parameter): mixed => match ((string) $parameter->getType()) {
            'int' => 1,
            'array' => [],
            default => 'x',
        }, $method->getParameters());

        return $method->invoke(null, ...$arguments)->reason;
    }, $makers)));
}

it('tells a doctor that a picture inside the PDF is too large', function (): void {
    $problem = UploadRefusal::of(wp11a2_refused('pdf_picture_too_large'), '');

    expect([$problem->problem, $problem->status, $problem->field])->toBe(['pdf_picture_too_large', 422, 'files'])
        ->and($problem->words())->toContain('300 dpi');
});

it('has words of its own in both languages for every reason Core can give', function (): void {
    $reasons = wp11a2_reasons();
    expect($reasons)->toContain('type', 'size', 'active_content', 'pdf_encrypted', 'pdf_unreadable');

    foreach (['bn', 'en'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/doctors/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        foreach ($reasons as $reason) {
            $code = UploadRefusal::of(wp11a2_refused($reason), '')->problem;
            expect(isset($words["doctors.problem.{$code}"]))->toBeTrue("{$reason} has no words in {$locale}");
            if ($reason !== 'type') {
                expect($code)->not->toBe('file_type', "{$reason} has no words of its own");
            }
        }
    }
});
