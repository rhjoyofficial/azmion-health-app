<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Catalogues (plan-WP-05 decision 27, first in tag order by R16): 8 departments and specialities, fee schedules per
 * speciality for every booking kind and mode, loyalty tiers, one token earn rule, perk tiers, customer types,
 * packages, plans, a corporate account, health video topics and the four app version rows. Every number is a
 * placeholder; finance and the medical lead set the real ones. Tables without is_sample mark sample rows by the key
 * prefix `sample_` (spec gap, no new column); written by the system actor (no login exists yet). Steps and tiers are off: two people
 * switch one on (PerksSample, plan-WP-14).
 */
final class CatalogueSample extends SamplePart
{
    /** slug => [department / speciality English, Bangla, is GP, base fee taka] */
    public const array SPECIALITIES = [
        'general-practice' => ['General Practice', 'সাধারণ চিকিৎসা', true, 300],
        'internal-medicine' => ['Internal Medicine', 'মেডিসিন', false, 500],
        'paediatrics' => ['Paediatrics', 'শিশু রোগ', false, 500],
        'gynaecology-obstetrics' => ['Gynaecology and Obstetrics', 'স্ত্রী ও প্রসূতি রোগ', false, 600],
        'cardiology' => ['Cardiology', 'হৃদরোগ', false, 700],
        'dermatology' => ['Dermatology', 'চর্মরোগ', false, 500],
        'ent' => ['Ear, Nose and Throat', 'নাক কান গলা', false, 500],
        'psychiatry' => ['Psychiatry', 'মানসিক রোগ', false, 700],
    ];

    /** booking kind => fee as a share of the base fee in basis points (instant costs more, report follow-up is free) */
    private const array KIND_BP = ['scheduled' => 10000, 'instant' => 12000, 'follow_up' => 5000, 'report_followup' => 0];

    /** Audio costs this much less than video. */
    private const int AUDIO_DISCOUNT_TAKA = 50;

    public const array LOYALTY_TIERS = [
        'sample_silver' => ['Sample Silver', 'নমুনা সিলভার', 'spend_taka', 2000, 300, 100, ['booking', 'doctor_chat'], 1],
        'sample_gold' => ['Sample Gold', 'নমুনা গোল্ড', 'spend_taka', 5000, 500, 200, ['booking', 'doctor_chat', 'package'], 2],
        'sample_platinum' => ['Sample Platinum', 'নমুনা প্লাটিনাম', 'paid_consults', 20, 1000, 300, ['booking', 'doctor_chat', 'package', 'plan'], 3],
    ];

    public const array PERK_TIERS = [
        'sample_bionic_regular' => ['Sample Bionic Regular', 'নমুনা বায়োনিক নিয়মিত', 500, 100, ['booking']],
        'sample_bionic_gold' => ['Sample Bionic Gold', 'নমুনা বায়োনিক গোল্ড', 1000, 200, ['booking', 'package']],
    ];

    public const array CUSTOMER_TYPES = [
        'sample_regular' => ['Sample regular customer', 'নমুনা সাধারণ ক্রেতা', 100, true],
        'sample_dealer' => ['Sample dealer', 'নমুনা ডিলার', 200, false],
    ];

    public const array PACKAGES = [
        'sample_gp_three' => ['Sample: 3 GP consults', 'নমুনা: ৩টি জিপি পরামর্শ', 800, 90, ['gp_consult_count' => 3]],
        'sample_family_care' => ['Sample: family care', 'নমুনা: পারিবারিক যত্ন', 1500, 180, ['gp_consult_count' => 6, 'lab_discount_bp' => 1000]],
        'sample_lab_saver' => ['Sample: lab saver', 'নমুনা: ল্যাব সাশ্রয়', 300, 365, ['lab_test_count' => 2, 'lab_discount_bp' => 1500]],
    ];

    public const array PLANS = [
        'sample_family_plan' => ['family', 'Sample family plan', 'নমুনা পারিবারিক প্ল্যান', 3000, 365, 4, ['gp_consult_count' => 12]],
        'sample_corporate_plan' => ['corporate', 'Sample corporate plan', 'নমুনা কর্পোরেট প্ল্যান', 50000, 365, 50, ['gp_consult_count' => 100, 'lab_discount_bp' => 1000]],
    ];

    public const array TOPICS = [
        'sample_diabetes' => ['Sample: diabetes', 'নমুনা: ডায়াবেটিস'],
        'sample_blood_pressure' => ['Sample: blood pressure', 'নমুনা: রক্তচাপ'],
        'sample_child_health' => ['Sample: child health', 'নমুনা: শিশুর স্বাস্থ্য'],
        'sample_pregnancy' => ['Sample: pregnancy', 'নমুনা: গর্ভকালীন যত্ন'],
        'sample_nutrition' => ['Sample: nutrition', 'নমুনা: পুষ্টি'],
        'sample_mental_health' => ['Sample: mental health', 'নমুনা: মানসিক স্বাস্থ্য'],
    ];

    public const string EARN_RULE = 'Sample earn rule: 1 token per taka on consults';

    public const string CORPORATE_ACCOUNT = 'Sample Barguna Traders Ltd';

    protected function write(SampleTally $tally): void
    {
        $now = $this->clock->now();
        $sort = 0;
        foreach (self::SPECIALITIES as $slug => [$nameEn, $nameBn, $isGp, $baseFee]) {
            $sort++;
            $departmentId = $this->ensure($tally, 'departments', ['name_en' => $nameEn], ['name_bn' => $nameBn, 'sort' => $sort, 'is_active' => true]);
            $specialityId = $this->ensure($tally, 'specialities', ['slug' => $slug], [
                'department_id' => $departmentId, 'name_en' => $nameEn, 'name_bn' => $nameBn, 'is_gp' => $isGp, 'sort' => $sort, 'is_active' => true,
            ]);

            foreach (self::KIND_BP as $kind => $bp) {
                foreach (['video', 'audio'] as $mode) {
                    $fee = intdiv($baseFee * $bp, 10000);
                    $fee = $mode === 'audio' ? max(0, $fee - self::AUDIO_DISCOUNT_TAKA) : $fee;
                    $this->ensure($tally, 'fee_schedules', [
                        'speciality_id' => $specialityId, 'booking_kind' => $kind, 'mode' => $mode, 'doctor_id' => null, 'valid_to' => null,
                    ], ['fee_taka' => $fee, 'valid_from' => $now, 'created_by' => SystemActor::ID]);
                }
            }
        }

        foreach (self::LOYALTY_TIERS as $key => [$nameEn, $nameBn, $measure, $threshold, $bp, $cap, $appliesTo, $tierSort]) {
            $this->ensure($tally, 'loyalty_tiers', ['key' => $key], [
                'name_en' => $nameEn, 'name_bn' => $nameBn, 'measure' => $measure, 'threshold' => $threshold, 'discount_bp' => $bp,
                'max_discount_taka' => $cap, 'applies_to' => self::textArray($appliesTo), 'sort' => $tierSort, 'valid_from' => $now, 'is_active' => false,
            ]);
        }

        $this->ensure($tally, 'token_earn_rules', ['name' => self::EARN_RULE], [
            // Off: only two people switch a rule on. Without one a consult earns by the setting, which gives the same.
            'transaction_type' => 'consult', 'tokens_per_taka' => 1, 'priority' => 10, 'valid_from' => $now, 'is_active' => false,
            'created_by' => SystemActor::ID,
        ]);

        foreach (self::PERK_TIERS as $key => [$nameEn, $nameBn, $bp, $cap, $appliesTo]) {
            $this->ensure($tally, 'perk_tiers', ['key' => $key], [
                'name_en' => $nameEn, 'name_bn' => $nameBn, 'discount_bp' => $bp, 'max_discount_taka' => $cap,
                'applies_to' => self::textArray($appliesTo), 'is_active' => false,
            ]);
        }

        foreach (self::CUSTOMER_TYPES as $key => [$nameEn, $nameBn, $earnBp, $isDefault]) {
            $this->ensure($tally, 'customer_types', ['key' => $key], [
                'name_en' => $nameEn, 'name_bn' => $nameBn, 'token_earn_bp' => $earnBp,
                // Only one default may exist: a real default set earlier keeps the role.
                'is_default' => $isDefault && ! DB::table('customer_types')->where('is_default', true)->exists(),
            ]);
        }

        foreach (self::PACKAGES as $code => [$nameEn, $nameBn, $price, $days, $benefits]) {
            $this->ensure($tally, 'packages', ['code' => $code], [
                'name_en' => $nameEn, 'name_bn' => $nameBn, 'price_taka' => $price, 'validity_days' => $days,
                'benefits' => json_encode($benefits, JSON_THROW_ON_ERROR), 'is_active' => true,
            ]);
        }

        foreach (self::PLANS as $code => [$kind, $nameEn, $nameBn, $price, $days, $members, $benefits]) {
            $this->ensure($tally, 'plans', ['code' => $code], [
                'kind' => $kind, 'name_en' => $nameEn, 'name_bn' => $nameBn, 'price_taka' => $price, 'period_days' => $days,
                'max_members' => $members, 'benefits' => json_encode($benefits, JSON_THROW_ON_ERROR), 'is_active' => true,
            ]);
        }

        $this->ensure($tally, 'corporate_accounts', ['name' => self::CORPORATE_ACCOUNT, 'is_sample' => true], [
            'contact_name' => 'Sample HR desk', 'billing_note' => 'Sample: monthly invoice',
        ]);

        $sort = 0;
        foreach (self::TOPICS as $key => [$nameEn, $nameBn]) {
            $this->ensure($tally, 'health_video_topics', ['key' => $key], ['name_en' => $nameEn, 'name_bn' => $nameBn, 'sort' => ++$sort, 'is_active' => true]);
        }

        foreach (['patient_app', 'doctor_app'] as $app) {
            foreach (['android', 'ios'] as $platform) {
                $this->ensure($tally, 'app_versions', ['app' => $app, 'platform' => $platform], [
                    'latest_version' => '1.0.0', 'min_supported_version' => '1.0.0',
                    'store_url' => "https://example.com/sample/{$app}/{$platform}", 'notes_en' => 'Sample release', 'notes_bn' => 'নমুনা রিলিজ',
                ]);
            }
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $specialities = DB::table('specialities')->whereIn('slug', array_keys(self::SPECIALITIES))->pluck('id')->all();

        $this->delete($tally, 'app_versions', fn (Builder $q) => $q->where('store_url', 'like', 'https://example.com/sample/%'));
        $this->delete($tally, 'health_video_topics', fn (Builder $q) => $q->whereIn('key', array_keys(self::TOPICS)));
        $this->delete($tally, 'corporate_accounts', fn (Builder $q) => $q->where('is_sample', true));
        $this->delete($tally, 'plans', fn (Builder $q) => $q->whereIn('code', array_keys(self::PLANS)));
        $this->delete($tally, 'packages', fn (Builder $q) => $q->whereIn('code', array_keys(self::PACKAGES)));
        $this->delete($tally, 'customer_types', fn (Builder $q) => $q->whereIn('key', array_keys(self::CUSTOMER_TYPES)));
        $this->delete($tally, 'perk_tiers', fn (Builder $q) => $q->whereIn('key', array_keys(self::PERK_TIERS)));
        $this->delete($tally, 'token_earn_rules', fn (Builder $q) => $q->where('name', self::EARN_RULE));
        $this->delete($tally, 'loyalty_tiers', fn (Builder $q) => $q->whereIn('key', array_keys(self::LOYALTY_TIERS)));
        $this->delete($tally, 'fee_schedules', fn (Builder $q) => $q->whereIn('speciality_id', $specialities));
        $this->delete($tally, 'specialities', fn (Builder $q) => $q->whereIn('id', $specialities));
        $this->delete($tally, 'departments', fn (Builder $q) => $q->whereIn('name_en', array_column(self::SPECIALITIES, 0)));
    }
}
