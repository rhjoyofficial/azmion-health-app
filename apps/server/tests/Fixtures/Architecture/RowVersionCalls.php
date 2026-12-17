<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use App\Core\Http\ETag;
use App\Core\Http\ETag as Version;
use Illuminate\Database\Eloquent\Model;

/**
 * Planted calls for the rule "every table a row version is used on carries the row version trigger"
 * (tests/Feature/Schema/RowVersionTest.php). Never run and never loaded by the app: the rule's own test reads this
 * file as text. It must report every line marked TABLE with that table, every line marked BAD with no table, at
 * that line, and no other line.
 */
final class RowVersionCalls
{
    private const string TABLE = 'areas';

    public function readable(string $id, ?string $sent): void
    {
        ETag::check('areas', $id, $sent); // TABLE: areas
        ETag::touch('roles', $id); // TABLE: roles
        ETag::of('persons', $id); // TABLE: persons
        Version::check('cms_entries', $id, $sent); // TABLE: cms_entries
        Version::check('staff_profiles', $id, $sent, key: 'user_id'); // TABLE: staff_profiles
        ETag::check(id: $id, sent: $sent, table: 'areas'); // TABLE: areas
        ETag::touch( // TABLE: roles
            'roles',
            $id,
        );
        etag::OF('persons', $id); // TABLE: persons
    }

    public function unreadable(string $table, string $id, ?string $sent, Model $model): void
    {
        ETag::check($table, $id, $sent); // BAD: a variable
        ETag::touch(self::TABLE, $id); // BAD: a constant
        ETag::of($model->getTable(), $id); // BAD: an expression
        ETag::check('are'.'as', $id, $sent); // BAD: an expression of literals
        ETag::check(...[$table, $id, $sent]); // BAD: spread
        $check = ETag::check(...); // BAD: taken as a callable
        ETag::touch(id: $id, table: $table); // BAD: named, a variable
        ETag::of("{$table}", $id); // BAD: a string with a variable in it
    }

    public function notAUse(string $id, ?string $sent, Model $model): void
    {
        // forModel() only shows a version; the save that goes with it names the table in check().
        ETag::forModel($model);
        // A set version and a comparison name no table.
        ETag::matches($sent, ETag::ofSet('person_sharing', [$id]));
        // Another class's method of the same name.
        self::check('areas', $id, $sent);
        // ETag::check('users', $id, $sent) in a comment, or in a string: "ETag::check('users', $id, $sent)".
    }

    private static function check(string $table, string $id, ?string $sent): void {}
}
