<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Database\Casts\PgArray;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Sample\SampleTally;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Rule data (plan-WP-05 decision 27 and R8, last in tag order): one active sample version per rule kind, written as
 * a draft, submitted and published through RuleSetService by the sample ADM while sample mode is on (one person may
 * publish only then, RT-14). Contents follow spec/08 3.4 to 3.7; every number and name is a placeholder marked Sample
 * that the medical lead and the company replace.
 *
 * Repeatable (R8): a published version is frozen and never deleted, so a kind is skipped when its active version is
 * already a sample version carrying the same content fingerprint (in its change note). A reset removes only draft
 * versions this part left behind; the published versions, their author (the sample ADM, kept locked by
 * LoginsSample) and the medicine they pin (MedicineSample) stay.
 *
 * The medicine rules name every sample content once (plan-WP-17 decision 13: a set is not published while a content has no rule).
 * Which list a medicine stands on here is practice and says nothing about the lists of BMDC. What the law forbids by telemedicine
 * needs no rule (`ingredients.never_remote`); three of them have one all the same, because the old samples had.
 */
final class RuleDataSample extends SamplePart
{
    public const string FINGERPRINT_PREFIX = 'Sample data fingerprint ';

    private const array ENTRY_TABLES = ['medicine_rules', 'danger_signs', 'helplines', 'hospitals', 'critical_value_rules', 'helper_topics', 'medicine_explanations'];

    protected function write(SampleTally $tally): void
    {
        $adm = User::query()->where('email', LoginsSample::email('ADM'))->where('is_sample', true)->first();
        if ($adm === null) {
            throw new RuntimeException('RuleDataSample needs the sample ADM login: LoginsSample must run first.');
        }

        $previous = Auth::user();
        Auth::guard()->setUser($adm);
        try {
            foreach (RuleSetKind::cases() as $kind) {
                $this->publish($tally, $kind, $this->entries($kind));
            }
        } finally {
            $previous === null ? Auth::guard()->forgetUser() : Auth::guard()->setUser($previous);
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $authors = DB::table('users')->where('is_sample', true)->pluck('id')->all();
        $drafts = DB::table('rule_sets')->where('status', 'draft')->whereIn('created_by', $authors)
            ->where('change_note', 'like', self::FINGERPRINT_PREFIX.'%')->pluck('id')->all();
        foreach (self::ENTRY_TABLES as $table) {
            $this->delete($tally, $table, fn (Builder $q) => $q->whereIn('rule_set_id', $drafts));
        }
        $this->delete($tally, 'rule_sets', fn (Builder $q) => $q->whereIn('id', $drafts));
    }

    /** @param array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} $entries */
    private function publish(SampleTally $tally, RuleSetKind $kind, array $entries): void
    {
        $fingerprint = self::FINGERPRINT_PREFIX.hash('sha256', json_encode([$kind->value, $entries['fingerprint']], JSON_THROW_ON_ERROR));
        $active = DB::table('rule_sets')->where('kind', $kind->value)->where('status', 'active')->first();
        if ($active !== null && $active->sample_mode && $active->change_note === $fingerprint) {
            return; // R8: the same sample content is already active
        }

        // Console work: the system path (plan-WP-09 decision 14); the sample ADM on the guard stays the recorded actor.
        $service = app(RuleSetService::class)->asSystem();
        $set = $service->createDraft($kind, 'Sample '.str_replace('_', ' ', $kind->value), $fingerprint);
        $tally->add('rule_sets', 1);
        foreach ($entries['rows'] as $row) {
            DB::table($entries['table'])->insert([...$row, 'rule_set_id' => $set->id]);
        }
        $tally->add($entries['table'], count($entries['rows']));
        $service->publish($service->submit($set));
    }

    /** @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} */
    private function entries(RuleSetKind $kind): array
    {
        return match ($kind) {
            RuleSetKind::MedicineRules => $this->medicineRules(),
            RuleSetKind::DangerSigns => self::dangerSigns(),
            RuleSetKind::CriticalValues => self::criticalValues(),
            RuleSetKind::Helplines => self::helplines(),
            RuleSetKind::Hospitals => self::hospitals(),
            RuleSetKind::HelperTopics => self::helperTopics(),
            RuleSetKind::MedicineExplanations => self::medicineExplanations(),
        };
    }

    /** @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} */
    private function medicineRules(): array
    {
        $b1 = 'List B-1: usually only in a follow-up. Confirm you have enough history.';
        $b2 = 'List B-2: only to continue a medicine the patient already takes, in a follow-up. Link the earlier prescription if it is from outside Dorodi.';
        $never = 'Not allowed by telemedicine.';
        $generic = [
            ['paracetamol', 'O', [], 'allow', null],
            ['azithromycin', 'A', ['video_seconds_below' => 'setting'], 'refuse', 'List A medicine: needs a video consult.'],
            ['amitriptyline', 'B1', ['label_not' => 'follow_up'], 'warn', $b1],
            ['sertraline', 'B2', ['requires_prior_rx_days' => 180], 'refuse', $b2],
            ['clonazepam', 'blocked', [], 'refuse', $never],
            ['alprazolam', 'blocked', [], 'refuse', $never],
            ['morphine', 'blocked', [], 'refuse', $never],
        ];
        $others = DB::table('ingredients')->where('is_sample', true)->where('never_remote', false)
            ->whereIn('id', fn (Builder $q) => $q->from('medicine_ingredients')->select('ingredient_id'))
            ->whereNotIn('name', array_column($generic, 0))->orderBy('name')->pluck('name');
        foreach ($others as $name) {
            $generic[] = [(string) $name, 'O', [], 'allow', null];
        }
        $rows = [];
        foreach ($generic as [$name, $tag, $when, $outcome, $reason]) {
            $rows[] = [
                'match_type' => 'generic', 'generic_name' => $name, 'medicine_id' => null, 'list_tag' => $tag,
                'applies_when' => json_encode((object) $when, JSON_THROW_ON_ERROR), 'on_violation' => $outcome, 'reason_en' => $reason,
                'note' => 'Sample rule (spec/08 3.4)',
            ];
        }

        // One rule on a single medicine, so the R8 "pinned medicine survives a reset" path is real.
        $pinned = DB::table('medicines')->where('is_sample', true)->where('generic_name', 'codeine')->where('strength', '30 mg')->first(['id', 'brand_name', 'strength']);
        if ($pinned === null) {
            throw new RuntimeException('RuleDataSample needs the sample medicines: MedicineSample must run first.');
        }
        $rows[] = [
            'match_type' => 'medicine', 'generic_name' => null, 'medicine_id' => $pinned->id, 'list_tag' => 'blocked',
            'applies_when' => '{}', 'on_violation' => 'refuse', 'reason_en' => $never, 'note' => 'Sample rule on one medicine',
        ];

        return ['table' => 'medicine_rules', 'rows' => $rows, 'fingerprint' => [$generic, [$pinned->brand_name, $pinned->strength]]];
    }

    /** @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} */
    private static function dangerSigns(): array
    {
        $signs = [
            ['chest_pain', 'বুকে ব্যথা বা চাপ', 'Chest pain or pressure', 'all', ['বুকে ব্যথা'], ['chest pain']],
            ['breathing_difficulty', 'খুব শ্বাসকষ্ট', 'Severe breathing difficulty', 'all', ['শ্বাস নিতে পারছি না'], ['cannot breathe']],
            ['fainting', 'অজ্ঞান বা জাগছে না', 'Fainting or not waking', 'all', ['অজ্ঞান'], ['fainted', 'not waking']],
            ['fits', 'খিঁচুনি', 'Fits', 'all', ['খিঁচুনি'], ['fits', 'seizure']],
            ['heavy_bleeding', 'অনেক রক্তপাত', 'Heavy bleeding', 'all', ['অনেক রক্ত'], ['heavy bleeding']],
            ['one_side_weakness', 'হঠাৎ এক পাশ বা মুখ অবশ', 'Sudden weakness of one side or face', 'all', ['এক পাশ অবশ'], ['face drooping', 'one side weak']],
            ['severe_burn', 'মারাত্মক পোড়া', 'Severe burn', 'all', ['পুড়ে গেছে'], ['bad burn']],
            ['poisoning', 'বিষক্রিয়া', 'Poisoning', 'all', ['বিষ খেয়েছে'], ['poison']],
            ['fever_stiff_neck', 'খুব জ্বর ও ঘাড় শক্ত', 'High fever with stiff neck', 'all', ['ঘাড় শক্ত'], ['stiff neck']],
            ['pregnancy_bleeding_headache', 'গর্ভাবস্থায় রক্তপাত বা চোখে ঝাপসা সহ তীব্র মাথাব্যথা', 'In pregnancy: bleeding or severe headache with blurred vision', 'pregnancy', ['গর্ভাবস্থায় রক্তপাত'], ['bleeding in pregnancy']],
            ['child_not_feeding', 'শিশু খাচ্ছে না বা খুব ঝিমাচ্ছে', 'In a child: not feeding or very drowsy', 'child', ['বাচ্চা খাচ্ছে না'], ['baby not feeding']],
        ];
        $rows = [];
        foreach ($signs as $index => [$code, $bn, $en, $appliesTo, $phrasesBn, $phrasesEn]) {
            $rows[] = [
                'code' => $code, 'label_bn' => "নমুনা: {$bn}", 'label_en' => "Sample: {$en}", 'applies_to' => $appliesTo,
                'ai_trigger_phrases_bn' => self::textArray($phrasesBn), 'ai_trigger_phrases_en' => self::textArray($phrasesEn),
                'action' => $code === 'child_not_feeding' ? 'duty_doctor_now' : 'emergency_first', 'sort' => $index + 1,
            ];
        }

        return ['table' => 'danger_signs', 'rows' => $rows, 'fingerprint' => $signs];
    }

    /** @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} */
    private static function criticalValues(): array
    {
        $values = [
            ['glucose', 'mmol/L', '3.0', '25.0', 'নমুনা: রক্তে সুগার বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: blood sugar is at a dangerous level. See a doctor now.'],
            ['haemoglobin', 'g/dL', '7.0', null, 'নমুনা: হিমোগ্লোবিন খুব কম। এখনই ডাক্তার দেখান।', 'Sample: haemoglobin is very low. See a doctor now.'],
            ['potassium', 'mmol/L', '2.8', '6.0', 'নমুনা: পটাশিয়াম বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: potassium is at a dangerous level. See a doctor now.'],
            // One line for every value that needs limits, else the list is not published (plan-WP-18 decision 25 b). Practice numbers.
            ['sodium', 'mmol/L', '120', '160', 'নমুনা: সোডিয়াম বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: sodium is at a dangerous level. See a doctor now.'],
            ['creatinine', 'mg/dL', null, '10', 'নমুনা: ক্রিয়েটিনিন বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: creatinine is at a dangerous level. See a doctor now.'],
            ['systolic', 'mmHg', '80', '200', 'নমুনা: রক্তচাপ বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: blood pressure is at a dangerous level. See a doctor now.'],
            ['diastolic', 'mmHg', '40', '120', 'নমুনা: রক্তচাপ বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: blood pressure is at a dangerous level. See a doctor now.'],
            ['pulse', '/min', '40', '140', 'নমুনা: নাড়ির গতি বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: the pulse is at a dangerous level. See a doctor now.'],
            ['temperature', '°F', '95', '104', 'নমুনা: শরীরের তাপমাত্রা বিপজ্জনক মাত্রায়। এখনই ডাক্তার দেখান।', 'Sample: body temperature is at a dangerous level. See a doctor now.'],
            ['oxygen', '%', '90', null, 'নমুনা: রক্তে অক্সিজেন খুব কম। এখনই ডাক্তার দেখান।', 'Sample: oxygen in the blood is very low. See a doctor now.'],
        ];
        $rows = [];
        foreach ($values as [$code, $unit, $low, $high, $bn, $en]) {
            $rows[] = ['code' => $code, 'unit' => $unit, 'low_critical' => $low, 'high_critical' => $high, 'message_bn' => $bn, 'message_en' => $en];
        }

        return ['table' => 'critical_value_rules', 'rows' => $rows, 'fingerprint' => $values];
    }

    /** @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} */
    private static function helplines(): array
    {
        $district = DB::table('areas')->where('level', 'district')->where('name_en', 'Barguna')->value('id');
        $rows = [
            // The national emergency number is required (spec/08 3.6).
            ['name_en' => 'National emergency', 'name_bn' => 'জাতীয় জরুরি সেবা', 'number' => '999', 'scope' => 'national', 'area_id' => null, 'available' => '24/7'],
            ['name_en' => 'Sample: national health helpline', 'name_bn' => 'নমুনা: জাতীয় স্বাস্থ্য বাতায়ন', 'number' => '16263', 'scope' => 'national', 'area_id' => null, 'available' => '24/7'],
            ['name_en' => 'Sample: Barguna district control room', 'name_bn' => 'নমুনা: বরগুনা জেলা নিয়ন্ত্রণ কক্ষ', 'number' => '0448000000', 'scope' => 'district', 'area_id' => $district, 'available' => '24/7'],
        ];
        $n = 0;
        foreach (self::upazilas() as $name => $id) {
            $n++;
            $rows[] = ['name_en' => "Sample: {$name} health desk", 'name_bn' => 'নমুনা: উপজেলা স্বাস্থ্য ডেস্ক', 'number' => sprintf('013000004%02d', $n), 'scope' => 'upazila', 'area_id' => $id, 'available' => '08:00-20:00'];
        }
        foreach ($rows as $index => $row) {
            $rows[$index]['sort'] = $index + 1;
        }

        return ['table' => 'helplines', 'rows' => $rows, 'fingerprint' => $rows];
    }

    /** @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>} */
    private static function hospitals(): array
    {
        $rows = [];
        $n = 0;
        foreach (self::upazilas() as $name => $id) {
            $n++;
            $rows[] = [
                'upazila_id' => $id, 'name_en' => "Sample: {$name} Upazila Health Complex", 'name_bn' => 'নমুনা: উপজেলা স্বাস্থ্য কমপ্লেক্স',
                'kind' => 'upazila_health_complex', 'phone' => sprintf('Sample 01300-0005%02d', $n), 'address' => "Sample address, {$name}",
                'has_emergency' => true, 'sort' => $n,
            ];
            if ($name === 'Barguna Sadar') {
                $rows[] = [
                    'upazila_id' => $id, 'name_en' => 'Sample: Barguna District Hospital', 'name_bn' => 'নমুনা: বরগুনা জেলা হাসপাতাল',
                    'kind' => 'district_hospital', 'phone' => 'Sample 0448-000001', 'address' => 'Sample address, Barguna Sadar', 'has_emergency' => true, 'sort' => 50,
                ];
            }
        }

        return ['table' => 'hospitals', 'rows' => $rows, 'fingerprint' => $rows];
    }

    /**
     * The topics of the patient helper. No sentence here is medical advice: the texts say that they are samples, the medical lead writes the real ones.
     *
     * @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>}
     */
    private static function helperTopics(): array
    {
        $topics = [
            ['fever', 'জ্বর', 'Fever', 'জ্বর|গা গরম', 'fever|jor|temperature', 'general-practice'],
            ['cough_cold', 'কাশি ও সর্দি', 'Cough and cold', 'কাশি|সর্দি', 'cough|cold|kashi|sordi', 'general-practice'],
            ['stomach', 'পেটের সমস্যা', 'Stomach trouble', 'পেট ব্যথা|গ্যাস', 'stomach|gastric|pet betha', 'internal-medicine'],
            ['skin', 'চামড়ার সমস্যা', 'Skin trouble', 'চুলকানি|চামড়া', 'itching|skin|chulkani', 'dermatology'],
            ['blood_pressure', 'রক্তচাপ', 'Blood pressure', 'প্রেশার|রক্তচাপ', 'blood pressure|pressure', 'internal-medicine'],
            ['child_food', 'শিশুর খাবার', 'Food for a child', 'শিশুর খাবার|বাচ্চার খাবার', 'child food|baby food|bacchar khabar', 'paediatrics'],
        ];
        $rows = [];
        foreach ($topics as $index => [$code, $bn, $en, $phrasesBn, $phrasesEn, $doctor]) {
            $rows[] = [
                'code' => $code, 'title_bn' => "নমুনা: {$bn}", 'title_en' => "Sample: {$en}",
                'body_bn' => 'এটি একটি নমুনা লেখা, চিকিৎসার পরামর্শ নয়। আসল লেখা প্রধান চিকিৎসক লিখবেন।', 'body_en' => 'This is a sample text and no medical advice. The medical lead writes the real one.',
                'phrases_bn' => PgArray::literal(explode('|', $phrasesBn)), 'phrases_en' => PgArray::literal(explode('|', $phrasesEn)),
                'speciality_id' => DB::table('specialities')->where('slug', $doctor)->value('id'), 'source' => 'Sample data', 'sort' => $index + 1,
            ];
        }

        return ['table' => 'helper_topics', 'rows' => $rows, 'fingerprint' => $topics];
    }

    /**
     * One line for the contents of the sample medicines but the last one by name, so that the page shows both: a text, and that there is none.
     *
     * @return array{table: string, rows: list<array<string, mixed>>, fingerprint: array<mixed>}
     */
    private static function medicineExplanations(): array
    {
        $contents = DB::table('ingredients')->whereIn('id', fn (Builder $q) => $q->from('medicine_ingredients')->select('ingredient_id'))->orderBy('name')->pluck('name', 'id')->slice(0, -1)->all();
        $rows = [];
        foreach (array_keys($contents) as $id) {
            $rows[] = [
                'ingredient_id' => $id,
                'used_for_bn' => 'নমুনা: এই ওষুধ কিসের জন্য, তা এখানে লেখা থাকবে।', 'used_for_en' => 'Sample: here stands what this medicine is for.',
                'cautions_bn' => 'নমুনা: কী খেয়াল রাখতে হবে, তা এখানে লেখা থাকবে।', 'cautions_en' => 'Sample: here stands what to be careful about.',
                'source' => 'Sample data',
            ];
        }

        return ['table' => 'medicine_explanations', 'rows' => $rows, 'fingerprint' => array_values($contents)];
    }
}
