# W11-1S verify text (the database of WP-11)

Commits: step 0 3f74470, red 238c471, code 2035d81c. Outputs in wp08-scratch/out/W11-1S-*.

## Setup check 1: is the EXCLUDE expression of decision 32 accepted?
Yes, as an integer range over the minutes of the day (there is no built-in range type over time, so no `timerange` had to be made):
`EXCLUDE USING gist (doctor_id WITH =, weekday WITH =, int4range((extract(epoch FROM start_time) / 60)::int, (extract(epoch FROM end_time) / 60)::int) WITH &&, daterange(valid_from, valid_to, '[]') WITH &&)`.
Proof: migration 011030 runs on PostgreSQL 18.7; test "keeps two blocks of one doctor from covering the same hour (Setup check 1)".

## Setup check 8: does slots_booking_guard let a row through whose status is named but unchanged?
Yes, on a held slot and on a booked slot with a confirmed booking. One UPDATE over a held, a booked and an open slot
(`status = CASE WHEN status IN ('open','blocked') THEN 'void' ELSE status END, release_to = 'void'`) left them held, booked and void, all with release_to void.
Proof: test "lets one UPDATE name the status of every row and change only the mark of a taken one (Setup check 8)". Trigger order read from the catalog: slots_booking_guard, slots_release_guard, slots_shift_window_guard.

## Runs
- Red: 209 failed, 144 passed over the 8 files; each reason read (W11-1S-red-reasons.txt). One reason was wrong: the clean-up of my race tests failed before the tables existed and left 8 doctors behind ("28 instead of 20"). Clean-up reordered, the two new files run again: 136 failed, 1 passed, no such case (W11-1S-red2-reasons.txt).
- Green, same 8 files: 353 passed, 1173 assertions (W11-1S-green-raw.txt).
- Rest of tests/Feature/Schema, part 1: 1212 passed (W11-1S-b1.txt).
- Six up, six down, six up: schema dumps before and after identical (W11-1S-roundtrip.txt, schema-up1.sql and schema-up2.sql).
- Part 2: 820 passed (W11-1S-b2.txt). Sample, rule sets, settings targets, Architecture: 329 passed (W11-1S-b3.txt). Larastan: no errors (W11-1S-stan.txt). Pint clean.
- Six down gives exactly the schema without the six files: schema-base.sql = schema-down2.sql, 21,764 lines (W11-1S-base2.txt). The first try at this (W11-1S-base.txt) was not a true base: migrate:fresh drops tables, not functions, so functions of an earlier run stayed.
- Six down and up again over seeded sample rows: 20 doctors, 20 bookable, 20 credentials, 0 slots, 1 shift, 2 members before, between and after; schema equal to schema-up1.sql (W11-1S-base.txt).

## Not tested
- Migration stops without a test of their own: two working doctors with one key, a bookable doctor who is not approved, credential dates / NID number / two verified / renewal of another doctor, booked slot without booking, old extra_hours rows, rate or speciality that does not fit the kind, a doctor on two overlapping shifts.
- Two real transactions only against the two roster guards, not against doctor_credentials_bookable_down or slots_shift_window_guard.
- The whole PHP suite (forbidden by the brief), and a round trip on a copy of the dev database.
