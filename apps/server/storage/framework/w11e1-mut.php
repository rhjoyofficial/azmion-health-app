<?php

// Runs in a throw-away copy only: php w11e1-mut.php. Each mutant takes one guard away; its race must turn red.
declare(strict_types=1);
if (! is_dir('/src')) {
    exit("only in the copy\n");
}
$R = 'app/Modules/Doctors/Actions/Roster/';
$S = 'app/Modules/Doctors/Support/';
$mutants = [
    'M1 the switch reads the doctor row without a write' => [$R.'SetDutyStatus.php', "#'UPDATE doctors SET updated_at = updated_at WHERE user_id = \\? AND erased_at IS NULL\\s+RETURNING id, status, credentials_valid_until'#", "'SELECT id, status, credentials_valid_until FROM doctors WHERE user_id = ? AND erased_at IS NULL'", 'races 17|race 25'],
    'M2 the duty roles without the calendar lock' => [$R.'SetDoctorDutyRoles.php', '#CalendarLock::take\(\$doctor->id\);#', '', 'race 24'],
    'M3 a seat is given up without a write first' => [$S.'ShiftSeats.php', "#DB::update\\('UPDATE duty_shift_members[^;]+;#", '', 'taken off the shift'],
    'M4 the close reads the seats without a write first' => [$R.'TickShifts.php', "#DB::update\\('UPDATE duty_shift_members[^;]+;#", '', 'race 18'],
    'M5 two copies without the week lock' => [$R.'CopyRosterWeek.php', "#DB::select\\('SELECT pg_advisory_xact_lock[^;]+;#", '', 'two copies'],
    'M6 the port reads the seat without a write first' => [$S.'DutyAvailabilityPort.php', "#DB::update\\('UPDATE duty_shift_members[^;]+;#", '', 'race 12'],
    'M7 publish takes any version' => [$R.'PublishShift.php', '#ShiftLock::take\(\$shift->id, \$version\)#', "ShiftLock::take(\$shift->id, \\App\\Core\\Http\\ETag::of('duty_shifts', \$shift->id))", 'race 23'],
    'M8 a new supervisor takes any version' => [$R.'AddShiftMember.php', '#ShiftLock::take\(\$shift->id, \$version,#', "ShiftLock::take(\$shift->id, \\App\\Core\\Http\\ETag::of('duty_shifts', \$shift->id),", 'race 11'],
    'M9 the duty roles take any version' => [$R.'SetDoctorDutyRoles.php', '#if \(! ETag::matches\(#', 'if (false && ! ETag::matches(', 'race 26'],
    'M10 the overlap guard of the database keeps its own words' => [$S.'ShiftDesk.php', "#=== '23514'#", "=== 'never'", 'races 8'],
];
$only = array_slice($argv, 1);
foreach ($mutants as $name => [$file, $find, $put, $filter]) {
    if ($only !== [] && ! in_array(strtok($name, ' '), $only, true)) {
        continue;
    }
    $was = file_get_contents($file);
    $new = preg_replace($find, str_replace('\\', '\\\\', $put), $was, -1, $count);
    if ($count !== 1) {
        echo "== $name: NOT APPLIED ($count)\n";

        continue;
    }
    file_put_contents($file, $new);
    exec('timeout -k 10 120 php artisan test --compact tests/Feature/Schema/Concurrency/Wp11E1RaceTest.php --filter='.escapeshellarg($filter).' 2>&1', $out, $code);
    file_put_contents($file, $was);
    $text = preg_replace('/\e\[[0-9;]*m/', '', implode("\n", $out));
    preg_match('/Tests:.*/', $text, $sum);
    echo "== $name: exit $code ".($sum[0] ?? 'no summary').($code === 0 ? '  << SURVIVED' : '')."\n";
    preg_match_all('/(FAILED.*|Failed asserting.*|[A-Za-z]+Exception.*)/', $text, $why);
    echo '   '.implode("\n   ", array_slice(array_unique(array_map('trim', $why[0])), 0, 5))."\n";
    $out = [];
}
