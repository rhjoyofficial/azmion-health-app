#!/bin/sh
# inside the container: Pint on my files, then the tests given
./vendor/bin/pint app/Modules/Doctors tests/Feature/Doctors tests/Feature/Schema/Concurrency/Wp11DRaceTest.php tests/Support/ScheduleFixtures.php | tail -5
exec php artisan test --compact "$@"
