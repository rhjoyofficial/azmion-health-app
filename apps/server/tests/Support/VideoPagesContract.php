<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The props contracts of the health videos (resources/js/types/console-videos.d.ts, admin-videos.d.ts and patient-videos.d.ts), read for the tests of
 * the controllers (plan-WP-23). What is compared is written on PagesContract: the key sets, never the values.
 */
final class VideoPagesContract
{
    /** @var array<string, PagesContract> */
    private static array $readers = [];

    /** @return list<string> the component names of the doctor, the staff and the patient */
    public static function components(): array
    {
        return [
            ...array_keys(self::reader('console')->membersOf('ConsoleVideoPageComponents')),
            ...array_keys(self::reader('admin')->membersOf('AdminVideoPageComponents')),
            ...array_keys(self::reader('patient')->membersOf('PatientVideoPageComponents')),
        ];
    }

    /**
     * Every mismatch between $props and the page type of $component, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $component, array $props): array
    {
        $surface = (string) strtok($component, '/');
        $members = self::reader($surface)->membersOf(ucfirst($surface).'VideoPageComponents');

        return self::reader($surface)->mismatches($members[$component][1], $props);
    }

    /**
     * The same for one named type, such as the JSON answer FilmUploadState.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function typeMismatches(string $typeName, array $props): array
    {
        return self::reader(str_starts_with($typeName, 'Patient') ? 'patient' : 'admin')->mismatches($typeName, $props);
    }

    private static function reader(string $surface): PagesContract
    {
        $shared = ['types/doctors-pages.d.ts', 'kit/data/list-query.ts'];

        return self::$readers[$surface] ??= new PagesContract(match ($surface) {
            'console' => ['types/console-videos.d.ts', ...$shared],
            'patient' => ['types/patient-videos.d.ts', 'types/site-videos.d.ts', 'types/site-pages.d.ts'],
            default => ['types/admin-videos.d.ts', 'types/console-videos.d.ts', ...$shared],
        });
    }
}
