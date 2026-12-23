<?php

declare(strict_types=1);

/*
 * Planted violations for the rule "a person who can be shown is asked for in ONE place" (plan-WP-08 decision 3): every
 * line marked BAD filters persons.erased_at by hand. Never run, only read by tests/Architecture/RulesTest.php.
 */

use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;

Person::query()->whereNull('erased_at')->get(); // BAD
DB::table('persons as p')->whereNull('p.erased_at')->get(); // BAD
DB::table('persons')->whereNotNull('persons.erased_at')->get(); // BAD
DB::select('SELECT id FROM persons WHERE deleted_at IS NULL AND erased_at IS NULL'); // BAD
DB::select("SELECT id FROM persons p WHERE p.erased_at is not null AND p.id = '{$id}'"); // BAD
Person::query()->whereNull(['deleted_at', 'erased_at'])->get(); // BAD

// Not a filter: reads of one row that is already there, a write, a cast, a word in a comment (erased_at IS NULL).
$person->erased_at !== null;
$person->forceFill(['erased_at' => $now]);
$casts = ['erased_at' => 'immutable_datetime'];
Person::query()->open()->get();
Person::query()->whereNull('deleted_at')->get();
