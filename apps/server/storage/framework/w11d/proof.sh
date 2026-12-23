#!/bin/sh
# Runs INSIDE the container: each guard out, the race file on it, the guard back (also when the script is stopped).
B=storage/framework/w11d; D=app/Modules/Doctors/Actions/Schedule
for f in SaveWeeklyPlan ReconcileSlots AddScheduleException RemoveScheduleException; do cp $D/$f.php $B/$f.bak; done
back() { for f in SaveWeeklyPlan ReconcileSlots AddScheduleException RemoveScheduleException; do cp $B/$f.bak $D/$f.php; done; }
trap 'back; exit 1' TERM INT HUP; trap back EXIT
try() { echo "=== GUARD OUT: $1"; cmp -s $D/$2.php $B/$2.bak && echo "MUTATION DID NOT APPLY"; php artisan test --compact tests/Feature/Schema/Concurrency/Wp11DRaceTest.php 2>&1 | grep -E "FAILED|Failed asserting|Tests:|^ *[-+] " | cut -c1-240; back; }
sed -i 's/CalendarLock::check(\$doctorId, \$sentVersion);/if ((string) DB::table("doctor_calendars")->where("doctor_id", $doctorId)->value("version") !== $sentVersion) { throw new \\App\\Core\\Http\\StaleWrite; }/' $D/SaveWeeklyPlan.php
try "the plan save compares the version without the calendar lock" SaveWeeklyPlan
sed -i "63s/s.status <> 'void'/s.status IN ('open','blocked')/" $D/ReconcileSlots.php
try "the reconcile looks only at slots that were free when it began" ReconcileSlots
sed -i 's/CalendarLock::take(\$doctorId);//' $D/AddScheduleException.php
try "a leave is added without the calendar lock" AddScheduleException
sed -i 's/CalendarLock::take(\$doctorId);//' $D/RemoveScheduleException.php
try "a leave is removed without the calendar lock" RemoveScheduleException
