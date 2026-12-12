<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Audit\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A record that declares nothing about its fields: the default rules decide. Never saved. */
final class PlainSubject extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'plain_subjects';

    public static function fixture(?string $id = null): self
    {
        $subject = new self;
        $subject->setAttribute('id', $id ?? (string) Str::uuid7());

        return $subject;
    }
}
