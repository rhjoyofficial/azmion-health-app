#!/bin/sh
# Inside a throwaway COPY of the code (DCW_COPY=1): nothing here touches the worktree.
W=storage/framework/w11d
CODE="app lang routes database resources"
T="tests/Feature/Doctors/PruneSlotsJobTest.php tests/Feature/Doctors/SaveWeeklyPlanTest.php tests/Feature/Doctors/ScheduleApiTest.php tests/Feature/Doctors/ScheduleExceptionsTest.php tests/Feature/Doctors/SchedulePagesTest.php tests/Feature/Doctors/SlotHorizonTest.php tests/Feature/Doctors/SlotsRebuildCommandTest.php tests/Feature/Schema/Concurrency/Wp11DRaceTest.php"
tar -cf /tmp/now.tar $CODE
now() { rm -rf $CODE; tar -xf /tmp/now.tar; }
plain() { sed 's/\x1b\[[0-9;]*m//g'; }
echo "##### 1 GREEN: everything"; date +%T; php artisan test --compact $T
echo "##### 2 LARASTAN"; date +%T; php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress app/Modules/Doctors
echo "##### 3 RED: the tests alone, code of the last commit"; date +%T; rm -rf $CODE; tar -xf $W/base.tar; php artisan test --compact $T 2>&1 | plain | grep -vE '^ +[0-9]+▕|^$'; now
echo "##### 6 NEIGHBOURS"; date +%T; php artisan test --compact tests/Architecture $(find tests -name RouteCoverageTest.php -o -name LangPlaceholdersTest.php -o -name TranslationsTest.php -o -name ValidationMessagesTest.php -o -name SettingsReadInCodeTest.php)
date +%T
