<?php

declare(strict_types=1);

/*
 * SAMPLE CLINICAL DATA until the medical lead has signed it (plan-WP-18, "For the medical lead", points 1, 2, 3 and 7).
 *
 * The values a person may type, each with its ONE unit, in the order of the form. The danger rules match on exactly this code and unit; a
 * second unit comes only with a conversion, by a change of the plan.
 * - value_group: `lab` (from a report), `wellness` (the small log at home), `both`.
 * - plausible_min and plausible_max: outside them the form says "please check this number" and saves nothing.
 * - age_dependent: the danger limits are those of an adult and say nothing about a young child.
 * - danger_limits: `required` = without a line in the danger list the value cannot be saved and the list cannot be published;
 *   `none` = the medical lead gave no limit on purpose.
 * - other_unit: a unit many reports print, for the hint "this box is not for ...". Not stored.
 *
 * ObservationTypeSeeder keeps the table equal to this file at every deploy. A line that leaves the file is switched off, never deleted.
 */
return [
    ['code' => 'glucose', 'unit' => 'mmol/L', 'label_bn' => 'রক্তে সুগার', 'label_en' => 'Blood sugar', 'value_group' => 'both', 'plausible_min' => '0.5', 'plausible_max' => '60', 'age_dependent' => false, 'danger_limits' => 'required', 'other_unit' => 'mg/dL'],
    ['code' => 'haemoglobin', 'unit' => 'g/dL', 'label_bn' => 'হিমোগ্লোবিন', 'label_en' => 'Haemoglobin', 'value_group' => 'lab', 'plausible_min' => '1', 'plausible_max' => '30', 'age_dependent' => true, 'danger_limits' => 'required', 'other_unit' => 'g/L'],
    ['code' => 'potassium', 'unit' => 'mmol/L', 'label_bn' => 'পটাশিয়াম', 'label_en' => 'Potassium', 'value_group' => 'lab', 'plausible_min' => '1', 'plausible_max' => '12', 'age_dependent' => false, 'danger_limits' => 'required', 'other_unit' => null],
    ['code' => 'sodium', 'unit' => 'mmol/L', 'label_bn' => 'সোডিয়াম', 'label_en' => 'Sodium', 'value_group' => 'lab', 'plausible_min' => '80', 'plausible_max' => '200', 'age_dependent' => false, 'danger_limits' => 'required', 'other_unit' => null],
    ['code' => 'creatinine', 'unit' => 'mg/dL', 'label_bn' => 'ক্রিয়েটিনিন', 'label_en' => 'Creatinine', 'value_group' => 'lab', 'plausible_min' => '0.1', 'plausible_max' => '30', 'age_dependent' => false, 'danger_limits' => 'required', 'other_unit' => 'µmol/L'],
    ['code' => 'systolic', 'unit' => 'mmHg', 'label_bn' => 'রক্তচাপ, উপরের সংখ্যা', 'label_en' => 'Blood pressure, upper number', 'value_group' => 'both', 'plausible_min' => '30', 'plausible_max' => '300', 'age_dependent' => true, 'danger_limits' => 'required', 'other_unit' => null],
    ['code' => 'diastolic', 'unit' => 'mmHg', 'label_bn' => 'রক্তচাপ, নিচের সংখ্যা', 'label_en' => 'Blood pressure, lower number', 'value_group' => 'both', 'plausible_min' => '10', 'plausible_max' => '200', 'age_dependent' => true, 'danger_limits' => 'required', 'other_unit' => null],
    ['code' => 'pulse', 'unit' => '/min', 'label_bn' => 'নাড়ির গতি', 'label_en' => 'Pulse', 'value_group' => 'both', 'plausible_min' => '15', 'plausible_max' => '300', 'age_dependent' => true, 'danger_limits' => 'required', 'other_unit' => null],
    ['code' => 'temperature', 'unit' => '°F', 'label_bn' => 'শরীরের তাপমাত্রা', 'label_en' => 'Body temperature', 'value_group' => 'both', 'plausible_min' => '85', 'plausible_max' => '115', 'age_dependent' => true, 'danger_limits' => 'required', 'other_unit' => '°C'],
    ['code' => 'oxygen', 'unit' => '%', 'label_bn' => 'রক্তে অক্সিজেন', 'label_en' => 'Oxygen in the blood', 'value_group' => 'both', 'plausible_min' => '30', 'plausible_max' => '100', 'age_dependent' => false, 'danger_limits' => 'required', 'other_unit' => null],
    ['code' => 'weight', 'unit' => 'kg', 'label_bn' => 'ওজন', 'label_en' => 'Weight', 'value_group' => 'wellness', 'plausible_min' => '0.3', 'plausible_max' => '400', 'age_dependent' => false, 'danger_limits' => 'none', 'other_unit' => null],
];
