<?php

declare(strict_types=1);

/*
 * Planted calls for the rule "who may read the facts of a person without a basis" (plan-WP-08 decision 3, Interfaces 20).
 * Never run, only read by tests/Architecture/RulesTest.php.
 */

$facts->forDuty($personId); // DUTY
app(PersonFacts::class)?->birthDate($personId); // BIRTH
$this->facts->forConsult($personId); // CONSULT
$person->birthDate; // a property, no call
$row->birth_date;
