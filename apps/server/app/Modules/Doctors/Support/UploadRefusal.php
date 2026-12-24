<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Files\ContentType;
use App\Core\Files\FileRefused;

/**
 * What a doctor reads when Core refuses a file (plan-WP-11 decision 13, R1). The words say what to do: a photo of an
 * iPhone that comes as HEIC, a PDF that must be printed to PDF again as a plain scan.
 */
final class UploadRefusal
{
    private const array CODES = [
        'size' => 'file_too_big',
        'active_content' => 'pdf_not_plain',
        'pdf_unreadable' => 'pdf_not_plain',
        'pdf_encrypted' => 'pdf_locked',
        'pdf_pages' => 'pdf_too_many_pages',
        'pdf_picture_too_large' => 'pdf_picture_too_large',
        'image_too_small' => 'picture_too_small',
        'image_too_large' => 'picture_too_large',
        'image_unreadable' => 'picture_unreadable',
    ];

    /** @param  string  $head  the first bytes of what was sent */
    public static function of(FileRefused $refused, string $head, string $field = 'files'): DoctorProblem
    {
        return self::problem($refused->reason === 'type' ? self::typeCode($head) : self::CODES[$refused->reason] ?? 'file_type', $field);
    }

    public static function type(string $head, string $field = 'files'): DoctorProblem
    {
        return self::problem(self::typeCode($head), $field);
    }

    public static function problem(string $code, string $field = 'files'): DoctorProblem
    {
        return new DoctorProblem($code, 422, $field, 'doctors');
    }

    private static function typeCode(string $head): string
    {
        return ContentType::sniff($head) === 'image/heic' ? 'file_heic' : 'file_type';
    }
}
