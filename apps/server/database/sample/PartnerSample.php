<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Sample\SampleTally;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Partners (plan-WP-05 decision 27, second in tag order by R16 because the PU login manages the sample lab): 2 labs,
 * 2 pharmacies, 1 nursing service and 2 clinics in the Barguna upazilas, with services and prices, and 10 Bionic
 * customers with perk tiers and customer types. Names, phones and prices are placeholders marked Sample.
 */
final class PartnerSample extends SamplePart
{
    /** The lab the PU login manages (LoginsSample). */
    public const string PU_LAB = 'Sample Barguna Diagnostic Lab';

    /** name => [kind, home upazila, served upazilas (empty = all six), phone, services [code => [kind, English, Bangla, taka]]] */
    public const array PARTNERS = [
        self::PU_LAB => ['lab', 'Barguna Sadar', [], '+8801300000201', [
            'cbc' => ['lab_test', 'Sample: complete blood count', 'নমুনা: সিবিসি', 400],
            'fbs' => ['lab_test', 'Sample: fasting blood sugar', 'নমুনা: খালি পেটে সুগার', 150],
            'hba1c' => ['lab_test', 'Sample: HbA1c', 'নমুনা: এইচবিএ১সি', 900],
            'home_collection' => ['home_collection_fee', 'Sample: home sample collection', 'নমুনা: বাসা থেকে নমুনা সংগ্রহ', 200],
        ]],
        'Sample Amtali Lab' => ['lab', 'Amtali', ['Amtali', 'Taltali'], '+8801300000202', [
            'cbc' => ['lab_test', 'Sample: complete blood count', 'নমুনা: সিবিসি', 350],
            'lipid' => ['lab_test', 'Sample: lipid profile', 'নমুনা: লিপিড প্রোফাইল', 800],
        ]],
        'Sample Sadar Pharmacy' => ['pharmacy', 'Barguna Sadar', ['Barguna Sadar', 'Betagi'], '+8801300000203', [
            'delivery' => ['delivery_fee', 'Sample: medicine delivery', 'নমুনা: ওষুধ পৌঁছে দেওয়া', 50],
        ]],
        'Sample Patharghata Pharmacy' => ['pharmacy', 'Patharghata', ['Patharghata'], '+8801300000204', [
            'delivery' => ['delivery_fee', 'Sample: medicine delivery', 'নমুনা: ওষুধ পৌঁছে দেওয়া', 60],
        ]],
        'Sample Barguna Home Nursing' => ['nursing', 'Barguna Sadar', [], '+8801300000205', [
            'visit' => ['nursing_visit', 'Sample: nurse home visit', 'নমুনা: নার্সের বাসায় যাওয়া', 800],
        ]],
        'Sample Betagi Clinic' => ['clinic', 'Betagi', ['Betagi', 'Bamna'], '+8801300000206', [
            'visit' => ['clinic_visit', 'Sample: clinic visit', 'নমুনা: ক্লিনিকে দেখানো', 500],
        ]],
        'Sample Bamna Clinic' => ['clinic', 'Bamna', ['Bamna'], '+8801300000207', [
            'visit' => ['clinic_visit', 'Sample: clinic visit', 'নমুনা: ক্লিনিকে দেখানো', 400],
        ]],
    ];

    public const int BIONIC_CUSTOMERS = 10;

    protected function write(SampleTally $tally): void
    {
        $upazilas = self::upazilas();

        foreach (self::PARTNERS as $name => [$kind, $home, $served, $phone, $services]) {
            $servedIds = array_map(fn (string $u): string => $upazilas[$u], $served === [] ? array_keys($upazilas) : $served);
            $partnerId = $this->ensure($tally, 'partners', ['name' => $name, 'is_sample' => true], [
                'kind' => $kind, 'upazila_id' => $upazilas[$home], 'areas_served' => self::uuidArray($servedIds),
                'phone' => $phone, 'address' => "Sample address, {$home}", 'status' => 'active',
            ]);
            foreach ($services as $code => [$serviceKind, $nameEn, $nameBn, $price]) {
                $this->ensure($tally, 'partner_services', ['partner_id' => $partnerId, 'code' => $code], [
                    'kind' => $serviceKind, 'name_en' => $nameEn, 'name_bn' => $nameBn, 'price_taka' => $price, 'is_active' => true,
                ]);
            }
        }

        $tiers = array_keys(CatalogueSample::PERK_TIERS);
        $types = array_keys(CatalogueSample::CUSTOMER_TYPES);
        for ($n = 1; $n <= self::BIONIC_CUSTOMERS; $n++) {
            // Their own fixed phone block (+88013000003NN); none of these numbers is ever messaged (R15).
            $this->ensure($tally, 'bionic_customers', ['shop_customer_ref' => sprintf('SAMPLE-BNC-%02d', $n)], [
                'phone_hash' => Bytea::literal(BlindIndex::of(BlindIndex::PHONE, sprintf('+88013000003%02d', $n))),
                'perk_tier_key' => $tiers[$n % 2], 'customer_type_key' => $types[$n <= 8 ? 0 : 1],
                'is_sample' => true, 'imported_at' => $this->clock->now(),
            ]);
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $partners = DB::table('partners')->where('is_sample', true)->pluck('id')->all();

        $this->delete($tally, 'bionic_customers', fn (Builder $q) => $q->where('is_sample', true));
        $this->delete($tally, 'partner_services', fn (Builder $q) => $q->whereIn('partner_id', $partners));
        $this->delete($tally, 'partners', fn (Builder $q) => $q->whereIn('id', $partners));
    }
}
