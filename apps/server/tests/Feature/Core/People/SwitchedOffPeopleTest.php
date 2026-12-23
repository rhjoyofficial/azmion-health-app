<?php

declare(strict_types=1);

use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\People\Defaults\NobodyOff;
use Illuminate\Container\Container;
use Illuminate\Support\Str;

/*
 * plan-WP-08 decision 51: the one question of a later module, "is this person switched off". Accounts binds the answer;
 * without it nobody is.
 */

it('says nobody is off by default', function (): void {
    expect((new NobodyOff)->isOff((string) Str::uuid7()))->toBeFalse()
        ->and(new NobodyOff)->toBeInstanceOf(SwitchedOffPeople::class);
});

it('gives way to the binding of a module, whichever provider registers first', function (): void {
    $source = (string) file_get_contents(app_path('Core/CoreServiceProvider.php'));

    expect($source)->toMatch('/(?:bindIf|singletonIf|scopedIf)\(SwitchedOffPeople::class, NobodyOff::class\)/')
        ->and(app(SwitchedOffPeople::class))->toBeInstanceOf(SwitchedOffPeople::class)
        ->and(app())->toBeInstanceOf(Container::class);
});
