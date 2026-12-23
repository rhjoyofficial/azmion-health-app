D=tests/Feature/Doctors
O=storage/framework
echo "== ACTIONS"
timeout -k 10 150 php artisan test --compact $D/RosterTest.php
echo "== ROUTES RED"
timeout -k 10 120 php artisan test --compact $D/RosterRoutesTest.php $D/ConsoleShiftsTest.php
echo "== ROUTES WITH CODE"
cp -r $O/w11e1-code/. .
timeout -k 10 120 php artisan test --compact $D/RosterRoutesTest.php $D/ConsoleShiftsTest.php
echo "== RACES"
timeout -k 10 200 php artisan test --compact tests/Feature/Schema/Concurrency/Wp11E1RaceTest.php
echo "== MUTANTS"
timeout -k 10 400 php $O/w11e1-mut.php
echo "== END"
