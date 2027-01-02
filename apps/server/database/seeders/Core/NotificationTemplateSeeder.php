<?php

declare(strict_types=1);

namespace Database\Seeders\Core;

use App\Core\Notify\Models\NotificationTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Two published in-app templates (Bangla and English) of one neutral key, so the Notifier can be tried on a fresh
 * database. The real message templates come with their modules (booking.confirmed, rx.signed, ...).
 *
 * Insert-or-skip by (key, channel, locale, version): a published version is frozen once sent (the database refuses a
 * change), so new wording is a new version here, never an edit of this one.
 */
final class NotificationTemplateSeeder extends Seeder
{
    public const string KEY = 'system.test_message';

    /** The name as the first versions of some texts hold it. */
    private const array OUR_NAME = ['দরদী', 'Dorodi'];

    /**
     * New titles of texts whose first version names a child in the title. It is read alone by a parent who no longer sees the
     * child (NoticeRules::valuesInTitle), so the name stands only in the text below. Five steps, told apart in a list.
     *
     * @var array<string, array{bn: string, en: string}>
     */
    private const array TITLES_WITHOUT_A_NAME = [
        'accounts.own_account_offer' => ['bn' => 'পরিবারের একজন এখন নিজের অ্যাকাউন্ট খুলতে পারবেন', 'en' => 'Someone in your family can now open their own account'],
        'accounts.own_account_move_started' => ['bn' => 'রেকর্ড নিজের অ্যাকাউন্টে সরানো শুরু হয়েছে', 'en' => 'A record is being moved to its owner\'s account'],
        'accounts.own_account_move_refused' => ['bn' => 'রেকর্ড নিজের অ্যাকাউন্টে সরানো যায়নি', 'en' => 'A record was not moved to its owner\'s account'],
        'accounts.own_account_move_stopped' => ['bn' => 'রেকর্ড নিজের অ্যাকাউন্টে সরানো থামানো হয়েছে', 'en' => 'Moving a record to its owner\'s account was stopped'],
        'accounts.own_account_move_done' => ['bn' => 'রেকর্ড এখন নিজের অ্যাকাউন্টে আছে', 'en' => 'A record is now in its owner\'s account'],
    ];

    /**
     * New words of texts whose first version said something that is not so. WP-26, finding 62: the button to stop a number move has a
     * page now, and the notice calls both by the name that stands there.
     *
     * @var array<string, array{bn: string, en: string}>
     */
    private const array NEW_BODIES = [
        'accounts.phone_move_requested' => [
            'bn' => 'কেউ আপনার অ্যাকাউন্ট অন্য একটি ফোন নম্বরে নিতে চেয়েছেন। আপনি না হলে এখনই অ্যাপের নিরাপত্তা পাতায় গিয়ে "এটি আমি করিনি" চাপুন।',
            'en' => 'Someone asked to move your account to another phone number. If this was not you, open Security in the app and press "This was not me" now.',
        ],
    ];

    /** @var array<string, array{0: string, 1: string, 2: string, 3: string}> key => [bn title, bn body, en title, en body] */
    public const array SECURITY = [
        'security.new_sign_in' => ['নতুন ডিভাইসে সাইন ইন', '{{device}} থেকে আপনার অ্যাকাউন্টে সাইন ইন হয়েছে। আপনি না হলে ডিভাইসটি সাইন আউট করুন।', 'New sign-in', 'Your account was signed in on {{device}}. If this was not you, sign that device out.'],
        'security.two_step_off' => ['দুই ধাপের সাইন-ইন বন্ধ', 'আপনার অ্যাকাউন্টে দুই ধাপের সাইন-ইন বন্ধ করা হয়েছে।', 'Two-step sign-in turned off', 'Two-step sign-in was turned off on your account.'],
        'security.two_step_on' => ['দুই ধাপের সাইন-ইন চালু', 'আপনার অ্যাকাউন্টে দুই ধাপের সাইন-ইন চালু করা হয়েছে।', 'Two-step sign-in turned on', 'Two-step sign-in was turned on on your account.'],
        'security.two_step_forced_on' => ['দুই ধাপের সাইন-ইন চালু করা হয়েছে', 'আপনার ভূমিকার জন্য দুই ধাপের সাইন-ইন এখন বাধ্যতামূলক, তাই এটি চালু করা হয়েছে।', 'Two-step sign-in is now on', 'Your role now needs two-step sign-in, so it was turned on.'],
        'security.pin_changed' => ['পিন বদলানো হয়েছে', 'আপনার পিন বদলানো হয়েছে। আপনি না করলে এখনই সাপোর্টে যোগাযোগ করুন।', 'PIN changed', 'Your PIN was changed. If this was not you, contact support now.'],
        'security.pin_reset' => ['পিন রিসেট হয়েছে', 'আপনার পিন রিসেট হয়েছে এবং অন্য সব ডিভাইস সাইন আউট করা হয়েছে।', 'PIN reset', 'Your PIN was reset and every other device was signed out.'],
        'security.pin_locked' => ['অ্যাকাউন্ট সাময়িক বন্ধ', 'অনেকবার ভুল চেষ্টার কারণে {{m}} মিনিট সাইন-ইন বন্ধ থাকবে।', 'Sign-in paused', 'Too many wrong tries: sign-in is paused for {{m}} minutes.'],
        'security.phone_changed' => ['ফোন নম্বর বদলানো হয়েছে', 'আপনার অ্যাকাউন্টের ফোন নম্বর বদলানো হয়েছে এবং অন্য সব ডিভাইস সাইন আউট করা হয়েছে।', 'Phone number changed', 'The phone number of your account was changed and every other device was signed out.'],
        'security.phone_change_not_me' => ['ফোন নম্বর বদল', 'দরদী: এই নম্বর থেকে আপনার অ্যাকাউন্ট অন্য নম্বরে সরানো হয়েছে। আপনি না করলে ৭২ ঘণ্টার মধ্যে এখানে চাপুন: {{link}}', 'Phone number moved', 'Dorodi: your account was moved from this number to another one. If this was not you, open within 72 hours: {{link}}'],
        'security.payout_account_changed' => ['টাকা নেওয়ার অ্যাকাউন্ট বদলানো হয়েছে', 'আপনার আয়ের টাকা এখন থেকে নতুন অ্যাকাউন্টে যাবে। আপনি না বদলালে এখনই সাপোর্টে যোগাযোগ করুন।', 'Payout account changed', 'Your earnings go to a new account from now on. If you did not change it, contact support now.'],
        'security.account_locked' => ['অ্যাকাউন্ট বন্ধ করা হয়েছে', 'আপনার অ্যাকাউন্ট বন্ধ করা হয়েছে। সাহায্যের জন্য সাপোর্টে যোগাযোগ করুন।', 'Account locked', 'Your account was locked. Contact support for help.'],
        // B-N9: to the admins that are left, when an account was frozen from the owner's "this was not me" link.
        'security.account_frozen_by_link' => ['মালিকের লিংক থেকে অ্যাকাউন্ট বন্ধ', 'ফোন নম্বর বদলের পর মালিক "এটা আমি করিনি" লিংক থেকে একটি অ্যাকাউন্ট বন্ধ করেছেন। অডিট লগের সাপোর্ট কাজটি দেখুন।', 'Account frozen from the owner link', 'After a phone number change the owner froze an account from the "this was not me" link. See the support task in the audit log.'],
        'security.recovery_code_used' => ['রিকভারি কোড ব্যবহার হয়েছে', 'একটি রিকভারি কোড দিয়ে সাইন ইন হয়েছে। আপনার অথেনটিকেটর আবার সেট করুন।', 'Recovery code used', 'A recovery code was used to sign in. Set up your authenticator again.'],
        'security.second_step_reset' => ['দ্বিতীয় ধাপ রিসেট', 'একজন অ্যাডমিন একটি অ্যাকাউন্টের দ্বিতীয় ধাপ রিসেট করেছেন।', 'Second step reset', 'An admin reset the second step of an account.'],
        'security.enrol_window_used' => ['প্রথম দ্বিতীয় ধাপ সেট হয়েছে', 'অ্যাডমিনের খোলা সময়ের মধ্যে একটি কর্মী বা ডাক্তার অ্যাকাউন্ট তার প্রথম দ্বিতীয় ধাপ সেট করেছে।', 'First second step set', 'A staff or doctor account set its first second step inside the window an admin opened.'],
        // plan-WP-09 group B: to every admin after a change of the role editor or the staff pages (decisions 33 to 37, 54).
        'security.staff_invited' => ['নতুন কর্মী আমন্ত্রিত', 'একজন অ্যাডমিন একজন নতুন কর্মীকে আমন্ত্রণ জানিয়েছেন। কর্মী তালিকায় দেখুন।', 'New staff invited', 'An admin invited a new staff member. See the staff list.'],
        // plan-WP-25 decision 25, once a day for each sender (TellOfRefusedFileJob): what was found stands in the record history.
        'security.file_refused' => ['একটি আপলোড করা ফাইল আটকানো হয়েছে', 'ভাইরাস পরীক্ষায় একটি আপলোড করা ফাইল আটকানো হয়েছে। কেউ এটি খুলতে পারবেন না, আর কয়েক দিন পর এটি মুছে যাবে। যিনি পাঠিয়েছেন তাঁকে জানানো হয়েছে। কোন ফাইল ও কী পাওয়া গেছে তা রেকর্ড ইতিহাসে আছে।', 'An uploaded file was stopped', 'The virus check stopped an uploaded file. Nobody can open it, and it is deleted after some days. The person who sent it was told. Which file it was and what was found is in the record history.'],
        'security.file_unchecked' => ['একটি ফাইল পরীক্ষা করা যায়নি', 'একটি আপলোড করা ফাইল শেষ পর্যন্ত পরীক্ষা করা যায়নি, কারণ এটি খুব বড় বা এর ভেতরে অনেক স্তর আছে। কেউ এটি খুলতে পারবেন না, আর কয়েক দিন পর এটি মুছে যাবে। যিনি পাঠিয়েছেন তাঁকে জানানো হয়েছে। কোন ফাইল ও কোন সীমা তা রেকর্ড ইতিহাসে আছে। বারবার হলে ডেভেলপারকে জানান।', 'An uploaded file could not be checked', 'An uploaded file could not be checked to the end, because it is too large or has too many layers inside. Nobody can open it, and it is deleted after a few days. Whoever sent it was told. Which file it is and which limit it met stands in the record history. If it happens often, tell the developer.'],
        // Once a day while it is so (StaffWithoutNumberJob): with two logins of one human, only the number tells that it is one.
        'security.staff_without_number' => ['কর্মীর ফোন নম্বর নেই', '{{name}}-এর লগইনে স্টাফ দায়িত্ব আছে, কিন্তু ফোন নম্বর নেই। কর্মী পাতায় নম্বর যোগ করুন, অথবা দায়িত্ব তুলে নিন।', 'Staff login without a phone number', 'The login of {{name}} holds a staff role but has no phone number. Add the number on the staff page, or take the role away.'],
        'security.role_permissions_changed' => ['ভূমিকার অনুমতি বদলানো হয়েছে', 'একজন অ্যাডমিন একটি ভূমিকার অনুমতি বদলেছেন। রেকর্ড ইতিহাসে দেখুন।', 'Role permissions changed', 'An admin changed the permissions of a role. See the record history.'],
        'security.staff_bmdc_changed' => ['কর্মীর বিএমডিসি নম্বর বদলানো হয়েছে', 'একজন অ্যাডমিন একজন কর্মীর বিএমডিসি নম্বর বদলেছেন। রেকর্ড ইতিহাসে দেখুন।', 'Staff BMDC number changed', 'An admin changed the BMDC number of a staff member. See the record history.'],
        'security.staff_phone_changed' => ['কর্মীর ফোন নম্বর বদলানো হয়েছে', 'একজন অ্যাডমিন একজন কর্মীর ফোন নম্বর বদলেছেন। তার সব ডিভাইস সাইন আউট হয়েছে এবং দ্বিতীয় ধাপ রিসেট হয়েছে।', 'Staff phone number changed', 'An admin changed the phone number of a staff member. Every device was signed out and the second step was reset.'],
        // WP-09 security review 19 Dec (FIX-1): a change to an admin account waits for a second admin.
        'security.staff_approval_requested' => ['দ্বিতীয় অ্যাডমিনের অনুমোদন দরকার', 'একজন অ্যাডমিন একটি অ্যাডমিন অ্যাকাউন্টের ফোন বদল বা দ্বিতীয় ধাপ রিসেট চেয়েছেন। কর্মী পাতায় অপেক্ষমাণ অনুরোধ দেখে অনুমোদন দিন বা প্রত্যাখ্যান করুন।', 'Second admin approval needed', 'An admin asked to change the phone number or reset the second step of an admin account. See the waiting requests on the staff pages and approve or refuse.'],
        // The owner's decision B (21 Dec 2026): a role with admin power waits for a second admin when another one exists.
        'security.admin_grant_requested' => ['দ্বিতীয় অ্যাডমিনের অনুমোদন দরকার', 'একজন অ্যাডমিন একটি অ্যাকাউন্টকে অ্যাডমিন ক্ষমতাসহ দায়িত্ব দিতে চেয়েছেন। কর্মী পাতায় অপেক্ষমাণ অনুরোধ দেখে অনুমোদন দিন বা প্রত্যাখ্যান করুন।', 'Second admin approval needed', 'An admin asked to give a role with admin power to an account. See the waiting requests on the staff pages and approve or refuse.'],
        // Security review finding on FIX-1: the account itself hears of a change of its own number, asked and made.
        'security.staff_phone_change_requested' => ['আপনার ফোন নম্বর বদলের অনুরোধ', 'একজন অ্যাডমিন আপনার অ্যাকাউন্টের ফোন নম্বর বদলের অনুরোধ পাঠিয়েছেন। আপনি না জানলে এখনই অন্য একজন অ্যাডমিনকে জানান।', 'Change of your phone number asked', 'An admin asked to change the phone number of your account. If you did not expect this, tell another admin now.'],
        'security.staff_own_phone_changed' => ['আপনার ফোন নম্বর বদলানো হয়েছে', 'আপনার অ্যাকাউন্টের ফোন নম্বর বদলানো হয়েছে। আপনি না জানলে এখনই অন্য একজন অ্যাডমিনকে জানান।', 'Your phone number was changed', 'The phone number of your account was changed. If you did not expect this, tell another admin now.'],
        'security.staff_approval_refused' => ['অনুরোধ প্রত্যাখ্যাত', 'আপনার পাঠানো একটি অ্যাডমিন অ্যাকাউন্ট পরিবর্তনের অনুরোধ অন্য একজন অ্যাডমিন প্রত্যাখ্যান করেছেন।', 'Request refused', 'Another admin refused your request to change an admin account.'],
        'security.admin_role_granted' => ['অ্যাডমিন ভূমিকা দেওয়া হয়েছে', 'একজন অ্যাডমিন আরেকটি অ্যাকাউন্টকে অ্যাডমিন ভূমিকা দিয়েছেন। কর্মী তালিকায় দেখুন।', 'Admin role given', 'An admin gave the admin role to another account. See the staff list.'],
        'security.doctor_approved' => ['একজন ডাক্তার অনুমোদিত হয়েছেন', 'একজন যাচাইকারী একজন ডাক্তারের আবেদন অনুমোদন করেছেন। ডাক্তার তালিকায় দেখুন।', 'A doctor was approved', 'A reviewer approved the application of a doctor. See the doctors list.'],
        'security.wallet_payout_asked' => ['ওয়ালেটের টাকা তোলার অনুরোধ', 'আপনার ওয়ালেট থেকে একটি ব্যাংক হিসাবে টাকা চাওয়া হয়েছে। আপনি না চেয়ে থাকলে এখনই ওয়ালেট খুলে অনুরোধটি থামান।', 'Wallet money was asked for', 'Somebody asked for money from your wallet to a bank account. If it was not you, open your wallet now and stop it.'],
        'security.own_second_step_reset' => ['আপনার পিন রিসেট করা হয়েছে', 'একজন অ্যাডমিন আপনার পিন ও দ্বিতীয় ধাপ রিসেট করেছেন, আর সব ডিভাইস সাইন আউট করা হয়েছে। আপনি এটি চেয়ে না থাকলে এখনই সাপোর্টে যোগাযোগ করুন।', 'Your PIN was reset', 'An admin reset your PIN and second step, and every device was signed out. If you did not ask for this, contact support now.'],
        'security.doctor_recovery_paired' => ['একজন ডাক্তারের নম্বর ও পিন দুটোই বদলেছে', 'অল্প সময়ের মধ্যে একজন ডাক্তারের সাইন ইনের নম্বর বদলানো ও পিন রিসেট করা হয়েছে, দুজন আলাদা অ্যাডমিন করেছেন। অডিট লগে দেখুন, ঠিক না হলে অ্যাকাউন্টটি বন্ধ করুন।', 'Number and PIN of a doctor both changed', 'Within a short time the sign-in number of a doctor was changed and the PIN was reset, by two different admins. See the audit log, and lock the account if this is not right.'],
    ];

    /** plan-WP-11 decision 51: in-app only, general words. @var array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public const array DOCTORS = [
        'doctor.application_received' => ['আপনার আবেদন জমা হয়েছে', 'একজন যাচাইকারী আপনার আবেদন দেখবেন। উত্তর এলে আপনি বার্তা পাবেন।', 'Your application was sent', 'A reviewer will check your application. You get a message when there is an answer.'],
        'staff.doctor_application_waiting' => ['ডাক্তারের আবেদন যাচাইয়ের অপেক্ষায়', 'একজন ডাক্তারের আবেদন, নথি বা প্রোফাইল পরিবর্তন যাচাইয়ের অপেক্ষায় আছে।', 'A doctor waits for review', 'An application, a document or a profile change of a doctor waits for review.'],
        'doctor.schedule_changed_by_staff' => ['আপনার সময়সূচি বদলানো হয়েছে', 'দরদীর একজন কর্মী আপনার সময়সূচি বদলেছেন। নতুন সময়সূচি দেখে নিন।', 'Your schedule was changed', 'Dorodi staff changed your schedule. Please check the new one.'],
        // To operations and the admins, with the application or the doctor as its link: never why it waits.
        'staff.doctor_application_not_erased' => ['একজন ডাক্তারের তথ্য মোছা যায়নি', 'একজন ডাক্তার বা আবেদনকারীর তথ্য নির্দিষ্ট দিনে মোছা যায়নি। কিছুই মোছা হয়নি। প্রতি রাতে আবার চেষ্টা করা হবে। পেজটি খুলে দেখুন।', 'The data of a doctor was not erased', 'The data of a doctor or an applicant could not be erased on its day. Nothing was deleted. We try again every night. Please open the page and check it.'],
    ];

    /**
     * The notices of the fee offers (plan-WP-11 decisions 26, 30, 51), key => [bn title, bn body, en title, en body]. The
     * doctor reads the amount and the day; staff read only that there is news.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array FEES = [
        'doctor.fee_offer_made' => ['ফির নতুন প্রস্তাব', 'অফিস আপনার জন্য {{fee}} ফির প্রস্তাব দিয়েছে, {{day}} থেকে। কনসোলে দেখে উত্তর দিন।', 'New fee offer', 'The office offers you a fee of {{fee}} from {{day}}. Open the console to answer.'],
        'doctor.fee_offer_countered' => ['ফির প্রস্তাবের উত্তর এসেছে', 'আপনার প্রস্তাবের উত্তরে অফিস {{fee}} বলেছে, {{day}} থেকে। কনসোলে দেখে উত্তর দিন।', 'Another amount was offered', 'The office answered your offer with {{fee}} from {{day}}. Open the console to answer.'],
        'doctor.fee_offer_accepted' => ['ফির প্রস্তাবে অফিস রাজি', 'আপনার প্রস্তাব করা {{fee}} ফি {{day}} থেকে চালু হবে।', 'Your fee offer was accepted', 'The fee of {{fee}} you offered starts on {{day}}.'],
        'doctor.fee_offer_declined' => ['ফির প্রস্তাবে অফিস রাজি হয়নি', 'আপনার {{fee}} ফির প্রস্তাবে অফিস রাজি হয়নি। কারণ কনসোলে দেখুন।', 'Your fee offer was declined', 'The office declined your offer of {{fee}}. The reason is in the console.'],
        'doctor.fee_offer_withdrawn' => ['ফির প্রস্তাব ফিরিয়ে নেওয়া হয়েছে', 'অফিস তার {{fee}} ফির প্রস্তাব ফিরিয়ে নিয়েছে।', 'A fee offer was withdrawn', 'The office withdrew its offer of {{fee}}.'],
        'doctor.fee_future_withdrawn' => ['নতুন ফি চালু হচ্ছে না', '{{day}} থেকে {{fee}} ফি চালু হওয়ার কথা ছিল। অফিস তা ফিরিয়ে নিয়েছে, তাই আগের ফি থাকবে।', 'The new fee will not start', 'The fee of {{fee}} from {{day}} was withdrawn by the office. The fee you have now stays.'],
        'staff.fee_offer_waiting' => ['ফির প্রস্তাবে নতুন খবর', 'একজন ডাক্তার ফির প্রস্তাব দিয়েছেন বা উত্তর দিয়েছেন। ডাক্তারের পাতায় ফি অংশে দেখুন।', 'News about a fee offer', 'A doctor made or answered a fee offer. See the fees on the page of the doctor.'],
    ];

    /**
     * The in-app notices of families, invitations and caregivers (plan-WP-08 decision 42, group A), sent by AccountNotices.
     * A name, never a phone, a NID or a health word (T13).
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}> key => [bn title, bn body, en title, en body]
     */
    public const array ACCOUNTS = [
        'accounts.dependant_removed' => ['পরিবার থেকে একজনকে সরানো হয়েছে', '{{name}}-কে পরিবার থেকে সরানো হয়েছে। পরিবারের পাতা থেকে কিছুদিন পর্যন্ত ফিরিয়ে আনা যাবে।', 'Someone was removed from the family', '{{name}} was removed from the family. You can bring them back from the family page for some days.'],
        'accounts.dependant_restored' => ['পরিবারে একজনকে ফেরানো হয়েছে', '{{name}} আবার পরিবারে আছেন।', 'Someone is back in the family', '{{name}} is back in the family.'],
        'accounts.family_member_left' => ['একজন পরিবার ছেড়েছেন', '{{name}} আপনার পরিবার ছেড়ে গেছেন।', 'Someone left the family', '{{name}} left your family.'],
        'accounts.family_member_removed' => ['আপনি আর এই পরিবারে নেই', 'পরিবারের প্রধান আপনাকে "{{family}}" থেকে সরিয়েছেন। আপনার নিজের তথ্য আগের মতোই আছে।', 'You are no longer in this family', 'The holder removed you from "{{family}}". Your own record stays as it was.'],
        'accounts.holder_transferred' => ['এখন আপনি পরিবারের প্রধান', 'আপনি এখন "{{family}}" পরিবারের প্রধান। আপনি বড়দের আমন্ত্রণ জানাতে ও সরাতে পারবেন। বড়দের যে আমন্ত্রণগুলো অপেক্ষায় ছিল, সেগুলো শেষ হয়ে গেছে। আপনি চাইলে আবার পাঠাতে পারবেন।', 'You are now the family holder', 'You are now the holder of "{{family}}". You can invite and remove adults. Invitations to adults that were still waiting have ended. You can send them again.'],
        'accounts.invitation_received' => ['আপনার একটি আমন্ত্রণ আছে', 'আমন্ত্রণটি দেখতে আপনার অ্যাকাউন্টের আমন্ত্রণ পাতা খুলুন।', 'You have an invitation', 'Open the invitations page of your account to see it.'],
        'accounts.invitation_accepted' => ['আমন্ত্রণ গ্রহণ করা হয়েছে', '{{name}} আপনার পরিবারে যোগ দিয়েছেন। ভুল মানুষ হলে পরিবারের পাতা থেকে এখনই সরিয়ে দিন।', 'Invitation accepted', '{{name}} joined your family. If this is the wrong person, remove them now from the family page.'],
        'accounts.invitation_declined' => ['আমন্ত্রণ ফিরিয়ে দেওয়া হয়েছে', 'শেষ তিন সংখ্যা {{last3}} নম্বরে পাঠানো আমন্ত্রণটি ফিরিয়ে দেওয়া হয়েছে।', 'Invitation declined', 'The invitation to the number ending in {{last3}} was declined.'],
        'accounts.invitation_void' => ['আমন্ত্রণ বাতিল হয়েছে', 'শেষ তিন সংখ্যা {{last3}} নম্বরের আমন্ত্রণে অনেকবার ভুল কোড দেওয়া হয়েছে, তাই সেটি বাতিল। নতুন আমন্ত্রণ পাঠান।', 'Invitation stopped', 'Too many wrong codes were typed for the invitation to the number ending in {{last3}}, so it was stopped. Send a new one.'],
        'accounts.caregiver_link_active' => ['পরিচর্যাকারী যুক্ত হয়েছেন', '{{caregiver}} এখন {{name}}-এর পরিচর্যাকারী। ভুল মানুষ হলে পরিচর্যাকারীর পাতা থেকে এখনই সরিয়ে দিন।', 'Caregiver linked', '{{caregiver}} is now a caregiver for {{name}}. If this is the wrong person, remove them now from the caregivers page.'],
        'accounts.caregiver_link_changed' => ['দেখাশোনার অনুমতি বদলেছে', '{{name}}-এর জন্য আপনি কী কী করতে পারবেন তা বদলানো হয়েছে।', 'Caregiver access changed', 'What you may do for {{name}} was changed.'],
        'accounts.caregiver_link_ended' => ['দেখাশোনা শেষ হয়েছে', '{{name}}-এর জন্য {{caregiver}}-এর দেখাশোনার অনুমতি শেষ হয়েছে।', 'Caregiver link ended', '{{caregiver}} is no longer a caregiver for {{name}}.'],
        // Decision 38, the own-account move: the offer and the end to every manager; the start to the OTHER managers, who can stop
        // it until that day; the refusal once an invitation, without the reason. The number by its last digits only (T13).
        'accounts.own_account_offer' => ['{{name}} এখন নিজের অ্যাকাউন্ট খুলতে পারবেন', '{{name}} নিজের নম্বর দিয়ে সাইন ইন করার বয়সে পৌঁছেছেন। চাইলে পরিবারের পাতা থেকে তাঁর রেকর্ড নিজের অ্যাকাউন্টে সরান।', '{{name}} can have an own account', '{{name}} is old enough to sign in with an own number. You can move the record from the family page when you both want it.'],
        'accounts.own_account_move_started' => ['{{name}}-এর রেকর্ড সরানো শুরু হয়েছে', '{{starter}} {{name}}-এর রেকর্ড নিজের অ্যাকাউন্টে সরানো শুরু করেছেন। আমন্ত্রণ গেছে শেষ তিন সংখ্যা {{last3}} নম্বরে। {{date}} তারিখ থেকে তা গ্রহণ করা যাবে। না চাইলে তার আগে পরিবারের পাতায় {{name}}-এর নাম খুলে "নিজের অ্যাকাউন্টে সরান" থেকে বাতিল করুন।', 'The record of {{name}} is being moved', '{{starter}} started to move the record of {{name}} to an own account. The invitation went to the number ending in {{last3}}. It can be accepted from {{date}}. If you do not want this, open {{name}} on the family page before that day, press Move to own account and cancel it.'],
        'accounts.own_account_move_refused' => ['{{name}}-এর রেকর্ড সরানো যায়নি', '{{name}}-এর রেকর্ড সরানোর আমন্ত্রণ যে অ্যাকাউন্ট থেকে গ্রহণ করা হয়েছে, সেখানে রেকর্ডটি নেওয়া যায়নি। কিছুই বদলায়নি। নম্বরটি তাঁর নিজের ও নতুন কি না দেখুন।', 'The record of {{name}} was not moved', 'The account that answered cannot take the record of {{name}}. Nothing was changed. Check that the number is their own and new.'],
        // Decision 38: to the manager who started the move, when another one stopped it. Not who did.
        'accounts.own_account_move_stopped' => ['{{name}}-এর রেকর্ড সরানো থামানো হয়েছে', 'পরিবারের আরেকজন {{name}}-এর রেকর্ড সরানো থামিয়েছেন। রেকর্ডটি আগের মতো পরিবারেই আছে। চাইলে তাঁর সঙ্গে কথা বলে আবার শুরু করুন।', 'The move of {{name}} was stopped', 'Another adult of your family stopped the move of {{name}} to an own account. The record stays in the family as before. Talk to them, and start again if you both want it.'],
        'accounts.own_account_move_done' => ['{{name}} এখন নিজের রেকর্ড নিজে দেখেন', '{{name}} নিজের অ্যাকাউন্টে রেকর্ডটি নিয়েছেন। আপনি আর তা দেখাশোনা করেন না।', '{{name}} has an own account now', '{{name}} took over the record. You no longer manage it.'],
        // plan-WP-08 group D2 (support, decisions 36 and 37). To every active admin when one staff user passes the daily
        // look-up count: the staff name and the count, never a patient.
        'accounts.patient_lookup_high' => ['অনেক বেশি রোগী খোঁজা হয়েছে', '{{staff}} আজ {{count}} বার রোগীর অ্যাকাউন্ট খুঁজেছেন, যা দৈনিক সতর্কতার সংখ্যার বেশি। রেকর্ড ইতিহাসে দেখুন।', 'Many patient look-ups', '{{staff}} made {{count}} patient look-ups today, more than the daily alert count. Check the record history.'],
        // WP-08 group D1 (rights), plan-WP-08 decisions 29 and 42: a request changed. It names nobody and holds no health word.
        'accounts.data_request_updated' => ['আপনার তথ্যের অনুরোধে নতুন খবর', 'আপনার করা একটি তথ্যের অনুরোধের অবস্থা বদলেছে। দেখতে "আমার তথ্য" পাতা খুলুন।', 'News on your data request', 'A data request you made has a new status. Open My data to see it.'],
        'accounts.export_ready' => ['আপনার তথ্যের কপি তৈরি', 'আপনার চাওয়া তথ্যের কপি তৈরি হয়েছে। অল্প সময়ের জন্য এটি "আমার তথ্য" পাতা থেকে নামানো যাবে।', 'Your copy of the data is ready', 'The copy of the data you asked for is ready. For a short time you can download it from My data.'],
        // The one who asked may ask no more (review RW8D1): to them without a name and without why, to who may ask now with it.
        'accounts.data_request_closed' => ['একটি তথ্যের অনুরোধ বন্ধ হয়েছে', 'আপনার করা একটি তথ্যের অনুরোধ বন্ধ করা হয়েছে, কারণ আপনি আর ওই রেকর্ডের দেখাশোনা করেন না।', 'A data request was closed', 'A data request you made was closed, because you no longer manage that record.'],
        'accounts.data_request_unfinished' => ['একটি তথ্যের অনুরোধ বন্ধ হয়েছে', '{{name}}-এর তথ্যের একটি অনুরোধ শেষ হওয়ার আগেই বন্ধ হয়েছে। "আমার তথ্য" পাতা থেকে আবার অনুরোধ করতে পারেন।', 'A data request was closed', 'A data request about {{name}} was closed before it was finished. You can ask again in My data.'],
        // To operations: no name, the queue shows which one.
        // To every active admin, the one who released it too (decision 34): who, when, why and which hold; nothing of the patient.
        'accounts.legal_hold_released' => ['আইনি আটক তুলে নেওয়া হয়েছে', '{{name}} {{time}}-এ একটি আইনি আটক তুলে নিয়েছেন। কারণ: {{reason}} (আটক {{hold}})', 'A legal hold was released', '{{name}} released a legal hold on {{time}}. Reason: {{reason}} (hold {{hold}})'],
        'accounts.legal_hold_released_other_remains' => ['একটি আইনি আটক তুলে নেওয়া হয়েছে, আরেকটি আছে', '{{name}} {{time}}-এ একটি আইনি আটক তুলে নিয়েছেন। কারণ: {{reason}} (আটক {{hold}})। একই ব্যক্তির উপর আরেকটি আইনি আটক এখনও বহাল আছে।', 'A legal hold was released, another remains', '{{name}} released a legal hold on {{time}}. Reason: {{reason}} (hold {{hold}}). Another legal hold on the same person is still in force.'],
        'accounts.data_request_new' => ['নতুন তথ্যের অনুরোধ', 'একটি নতুন তথ্যের অনুরোধ এসেছে। তথ্যের অনুরোধের তালিকা দেখুন।', 'A new data request', 'A new data request has come in. See the list of data requests.'],
        // To the doctor who signed the paper (plan-WP-19 decision 27): no name, the page shows which one.
        'accounts.correction_to_answer' => ['একটি সংশোধনের অনুরোধ আপনার অপেক্ষায়', 'একজন রোগী আপনার সই করা একটি কাগজে সংশোধন চেয়েছেন। অনুরোধটি পড়ে উত্তর দিন।', 'A request for a correction is waiting', 'A patient asked for a correction in a paper that you signed. Read the request and answer it.'],
        // To whoever can still cancel it: a deletion never starts unannounced (decision 29).
        'accounts.deletion_in_progress' => ['মুছে ফেলার অনুরোধ দেখা হচ্ছে', 'আমরা আপনার মুছে ফেলার অনুরোধটি দেখছি। আপনি এখনও এটি বাতিল করতে পারেন।', 'Your deletion request', 'We are looking at your deletion request. You can still cancel it.'],
        // CR-28 (decisions 33, 42, 51): the days between the accept and the end. The accept and the last notice have no in-app
        // row for the person, who is signed out then. Only `dependant_deletion_kept` names anybody, to the managers.
        'accounts.deletion_kept' => ['আপনার অ্যাকাউন্ট আবার চালু', 'আপনার অ্যাকাউন্ট আবার চালু হয়েছে। কিছু মোছা হয়নি। এটি আপনি না করে থাকলে আমাদের জানান।', 'Your account is open again', 'Your account is open again. Nothing was deleted. If this was not you, contact us.'],
        'accounts.deletion_accept_undone' => ['অ্যাকাউন্ট আবার চালু', 'অ্যাকাউন্টটি আবার চালু হয়েছে। মুছে ফেলার অনুরোধটি আমরা এখনও দেখছি।', 'The account is open again', 'The account is open again. We are still looking at the deletion request.'],
        'accounts.dependant_deletion_requested' => ['একজন সদস্যের তথ্য মোছার অনুরোধ', 'আপনার পরিবারের একজন এমন এক সদস্যের তথ্য মুছতে বলেছেন যাঁর দেখাশোনা আপনিও করেন। "আমার ডেটা অধিকার" পাতা থেকে এটি বাতিল করতে পারেন।', 'A request to delete a record', 'Someone in your family asked us to delete the record of a member you manage. You can cancel this in My data rights.'],
        'accounts.dependant_deletion_accepted' => ['একজন সদস্যের তথ্য বন্ধ আছে', 'আপনার দেখাশোনার একজন সদস্যের তথ্য এখন বন্ধ আছে। রাখতে চাইলে {{date}} তারিখের মধ্যে "আমার ডেটা অধিকার" পাতা খুলে "রাখুন" চাপুন।', 'A record is switched off', 'The record of a member you manage is switched off. To keep it, open My data rights by {{date}} and press Keep.'],
        'accounts.dependant_deletion_last_notice' => ['একজন সদস্যের তথ্য মুছে যাবে', '{{date}} তারিখের পর আপনার দেখাশোনার একজন সদস্যের তথ্য স্থায়ীভাবে মুছে যাবে। রাখতে চাইলে "আমার ডেটা অধিকার" পাতা খুলে "রাখুন" চাপুন।', 'A record will be deleted', 'After {{date}} the record of a member you manage is deleted for good. To keep it, open My data rights and press Keep.'],
        'accounts.dependant_deletion_kept' => ['একজন সদস্যের তথ্য আবার চালু', '{{name}}-এর তথ্য আবার চালু হয়েছে। কিছু মোছা হয়নি।', 'A record is open again', 'The record of {{name}} is open again. Nothing was deleted.'],
        'accounts.removed_deletion_accepted' => ['একজন সদস্যের তথ্য বন্ধ আছে', 'পরিবার থেকে বাদ দেওয়া একজন সদস্যের তথ্য এখন বন্ধ আছে। {{date}} তারিখের পর তা স্থায়ীভাবে মুছে যাবে। রাখতে চাইলে আমাদের জানান।', 'A record is switched off', 'The record of a removed family member is switched off and is deleted for good after {{date}}. To keep it, contact us.'],
        'accounts.removed_deletion_last_notice' => ['একজন সদস্যের তথ্য মুছে যাবে', 'পরিবার থেকে বাদ দেওয়া একজন সদস্যের তথ্য {{date}} তারিখের পর স্থায়ীভাবে মুছে যাবে। রাখতে চাইলে আমাদের জানান।', 'A record will be deleted', 'The record of a removed family member is deleted for good after {{date}}. To keep it, contact us.'],
        // plan-WP-25 decision 14: a record that was deleted came back from a copy, and waits for its second deletion. Nobody can keep it, so no button.
        'accounts.restored_deletion_accepted' => ['মোছা তথ্য আবার মুছে যাবে', 'আগে মুছে ফেলা কিছু তথ্য সিস্টেম মেরামতের সময় ফিরে এসেছে। তা বন্ধ আছে, কেউ দেখতে পায় না। {{date}} তারিখের পর তা স্থায়ীভাবে মুছে যাবে। আপনার কিছু করতে হবে না।', 'Deleted data is deleted again', 'Data that was deleted before came back when we repaired our system. It is switched off and nobody sees it. After {{date}} it is deleted for good. You need not do anything.'],
        'accounts.restored_deletion_last_notice' => ['মোছা তথ্য আবার মুছে যাবে', 'মেরামতের সময় ফিরে আসা তথ্য {{date}} তারিখের পর স্থায়ীভাবে মুছে যাবে। আপনার কিছু করতে হবে না।', 'Deleted data is deleted again', 'The data that came back when we repaired our system is deleted for good after {{date}}. You need not do anything.'],
        // To operations and the admins: the list shows which one, and why.
        'accounts.deletion_stopped' => ['একটি মোছার কাজ থেমে আছে', 'একটি মুছে ফেলার কাজ শেষ করা যায়নি। কিছু মোছা হয়নি। তথ্যের অনুরোধের তালিকা দেখুন।', 'A deletion stopped', 'A deletion could not be finished. Nothing was deleted. See the list of data requests.'],
        // To operations and the admins: the person is erased, a file of theirs is still there (review W8F2, H2).
        'accounts.erased_files_left' => ['মুছে ফেলা অ্যাকাউন্টের ফাইল রয়ে গেছে', 'একটি অ্যাকাউন্ট মুছে গেছে, কিন্তু তার কিছু ফাইল তিনবারের চেষ্টাতেও মোছা যায়নি। ফাইল রাখার জায়গাটি (স্টোরেজ) ঠিক আছে কি না দেখুন। প্রতিদিনের পরিষ্কারের কাজ পরে আবার চেষ্টা করবে।', 'Files of a deleted account are left', 'An account was deleted, but some of its files could not be deleted after three tries. Check the file storage. The daily clean-up tries again later.'],
        // To operations: the text of an accept was not handed over, and the person has no notice in the app (review RW8F1, L5).
        'accounts.deletion_accept_untexted' => ['একটি এসএমএস পাঠানো যায়নি', 'একটি মোছার অনুরোধ গ্রহণের খবর এসএমএসে পাঠানো যায়নি। ব্যক্তিটি হয়তো জানেন না যে অ্যাকাউন্ট বন্ধ আছে আর কত দিন পর্যন্ত তা রাখা যায়। তথ্যের অনুরোধের তালিকা দেখে তাঁকে ফোন করুন।', 'A text could not be sent', 'The text about an accepted deletion could not be sent. The person may not know that the account is switched off, and until when it can be kept. See the list of data requests and call them.'],
        // The same for a dependant the family removed: they cannot cancel it themselves (review RW8D1, M4).
        'accounts.removed_deletion_in_progress' => ['একজন সদস্যের তথ্য মোছার অনুরোধ', 'পরিবার থেকে বাদ দেওয়া একজন সদস্যের তথ্য মুছে ফেলার অনুরোধ আমরা দেখছি। রাখতে চাইলে আমাদের জানান।', 'A request to delete a record', 'We are looking at a request to delete the record of a removed family member. To keep it, contact us.'],
        // To operations: work on such a deletion has started and nobody of the family is left to hear it.
        'accounts.removed_deletion_untold' => ['মোছার কাজের কথা জানানোর কেউ নেই', 'বাদ দেওয়া একজন সদস্যের তথ্য মোছার কাজ শুরু হয়েছে, কিন্তু জানানোর মতো পরিবারের কোনো ব্যবস্থাপক নেই। তথ্যের অনুরোধের তালিকা দেখুন।', 'A deletion nobody could be told of', 'Work on the deletion of a removed dependant has started, and no manager of the family is left to tell. See the list of data requests.'],
        'accounts.export_failed' => ['একটি তথ্যের কপি তৈরি হয়নি', 'তিনবার চেষ্টার পরও একটি তথ্যের কপি তৈরি হয়নি। তথ্যের অনুরোধের তালিকা দেখুন।', 'An export failed', 'A data export failed after three tries. See the list of data requests.'],
        // Decision 37, the support number move: the warning to the owner, and to the staff who may decide that one waits.
        'accounts.phone_move_requested' => ['আপনার ফোন নম্বর বদলের অনুরোধ এসেছে', 'কেউ আপনার অ্যাকাউন্ট অন্য একটি ফোন নম্বরে নিতে চেয়েছেন। আপনি না হলে এখনই "এটা আমি নই" চাপুন।', 'Someone asked to change your phone number', 'Someone asked to move your account to another phone number. If this was not you, press "This was not me" now.'],
        'accounts.phone_move_decided' => ['আপনার ফোন নম্বর বদলানো হয়েছে', 'সাপোর্ট যাচাই করে আপনার অ্যাকাউন্ট এই নতুন নম্বরে এনেছে। সব ডিভাইস থেকে সাইন আউট করা হয়েছে। আপনি না চাইলে এখনই সাপোর্টে জানান।', 'Your phone number was changed', 'Support checked your request and moved your account to this new number. Every device was signed out. If you did not ask for this, tell support now.'],
        'accounts.phone_move_second_claim' => ['একই অ্যাকাউন্টে দুজনের দাবি', 'নম্বর বদলের একটি অনুরোধ অপেক্ষায় আছে, আর এখন অন্য একটি নম্বর থেকেও একই অ্যাকাউন্ট চাওয়া হয়েছে। কেউ একজন মালিক নন। অনুমোদনের আগে দুই পক্ষের সাথে কথা বলুন।', 'Two people claim one account', 'A number move waits, and now another number asked for the same account. One of them is not the owner. Speak to both sides before anybody approves.'],
        // To every active admin when the wait of a number move is set to less than a day.
        'accounts.phone_move_wait_short' => ['নম্বর বদলের অপেক্ষা কমানো হয়েছে', 'হারানো নম্বর বদলের আগে অপেক্ষা এখন {{hours}} ঘণ্টা। মালিক এই সময়েই ভুয়া অনুরোধ থামাতে পারেন। আপনারা না চাইলে সেটিংস থেকে আবার বাড়ান।', 'The wait before a number move is shorter', 'A lost-number move now waits {{hours}} hours. This is the time an owner has to stop a false request. If this was not intended, raise it again in the settings.'],
        'accounts.phone_move_objected' => ['মালিক নম্বর বদল থামিয়েছেন', 'অ্যাকাউন্টের মালিক জানিয়েছেন, নম্বর বদলের অনুরোধটি তাঁর নয়। অনুরোধটি বন্ধ হয়েছে। নতুন অনুরোধ এলে বাড়তি সতর্ক থাকুন।', 'The owner stopped a number move', 'The owner of the account said the number move was not theirs. The request is closed. Take extra care if a new one comes.'],
        // The way back after a wrong move (decision 37): to the staff who may decide.
        'accounts.phone_return_received' => ['পুরোনো নম্বরের মালিক অ্যাকাউন্ট ফেরত চান', 'একটি অ্যাকাউন্ট যে নম্বর ছেড়ে গেছে, সেই নম্বর থেকে অ্যাকাউন্টটি ফেরত চাওয়া হয়েছে। অ্যাকাউন্টটি লক করা আছে। তিনি মালিক হতে পারেন, আবার মালিকের পুরোনো ফোন যার হাতে তিনিও হতে পারেন। দুই নম্বরেই ফোন করুন।', 'An account is asked back', 'The holder of a number that an account has left asks for the account back. The account is locked. They may be the owner, or somebody who has the owner\'s old phone. Call both numbers.'],
        'accounts.phone_return_objected' => ['দুই পক্ষই অ্যাকাউন্ট নিজের বলছেন', 'যে অ্যাকাউন্ট ফেরত চাওয়া হয়েছে, তার এখনকার নম্বর থেকে জানানো হয়েছে যে অ্যাকাউন্টটি তাঁর। অনুরোধটি খোলা আছে এবং আবার যাচাই করতে হবে। দুই পক্ষের সাথেই কথা বলুন।', 'Both sides say the account is theirs', 'An account is asked back, and the number it has now says the account is theirs. The request stays open and must be checked again. Speak to both sides.'],
        'accounts.phone_move_received' => ['নম্বর বদলের একটি অনুরোধ অপেক্ষায় আছে', 'পুরোনো নম্বর হারানো একজন রোগী অ্যাকাউন্ট নতুন নম্বরে নিতে চেয়েছেন। নম্বর বদলের পাতায় অনুরোধটি যাচাই করুন।', 'A number move waits', 'A patient who lost the old number asked to move the account to a new one. Check the request on the number moves page.'],
    ];

    /**
     * The in-app notices of the vault (plan-WP-18 decisions 41 and 49), sent by VaultNotices. They say that something
     * happened and where to look: no name, no title, no value, no health word (T13). VaultTemplateLintTest holds them to it.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}> key => [bn title, bn body, en title, en body]
     */
    public const array VAULT = [
        // To the doctor.
        'vault.share.received' => ['আপনার সাথে রেকর্ড শেয়ার করা হয়েছে', 'একজন রোগী আপনার সাথে রেকর্ড শেয়ার করেছেন। দেখতে "আমার সাথে শেয়ার করা" খুলুন।', 'Records shared with you', 'A patient shared records with you. Open Shared with me to see them.'],
        // To everybody who answers for the person: no PIN was asked, so they must hear of it (CR-29).
        'vault.share.started' => ['কাগজ শেয়ার করা হয়েছে', 'স্বাস্থ্য রেকর্ড থেকে কাগজ শেয়ার করা হয়েছে। দেখতে বা বন্ধ করতে "আমার শেয়ার" খুলুন।', 'Papers were shared', 'Papers were shared from the health records. Open My shares to see or stop it.'],
        // WP-22: a lab took a report back. To who answers for the person, and to the doctor who had opened it. Which one stands on the page.
        'vault.report_withdrawn' => ['একটি রিপোর্ট ফেরত নেওয়া হয়েছে', 'ল্যাব স্বাস্থ্য রেকর্ড থেকে একটি রিপোর্ট ফেরত নিয়েছে, কারণ সেটি ভুল করে পাঠানো হয়েছিল। এই রিপোর্ট দেখে রেকর্ডে কোনো মান লিখে থাকলে সেগুলো মিলিয়ে দেখুন বা মুছে দিন।', 'A report was taken back', 'The lab took a report out of the health record, because it was sent by mistake. If you wrote values from this report into the record, check them or delete them.'],
        'vault.report_withdrawn.doctor' => ['আপনার দেখা একটি রিপোর্ট ফেরত নেওয়া হয়েছে', 'আপনি যে রিপোর্ট খুলেছিলেন, ল্যাব সেটি ফেরত নিয়েছে। তার ওপর নির্ভর করবেন না। কোনটি, তা দেখতে "আমার সাথে শেয়ার করা" খুলুন।', 'A report you opened was taken back', 'The lab took back a report that you had opened. Do not rely on it. Open Shared with me to see which one.'],
        // The alerts of 18b (decisions 31, 35 and 36). To a doctor on duty: nothing clinical, in any language.
        'vault.critical_alert.raised' => ['একটি জরুরি সতর্কতা অপেক্ষায় আছে', 'একটি জরুরি সতর্কতা একজন ডাক্তারের অপেক্ষায় আছে। সতর্কতার তালিকা খুলুন।', 'A critical value alert is waiting', 'A critical value alert is waiting. Open the alert list.'],
        // To the patient's side: no doctor has answered.
        'vault.critical_alert.escalated' => ['এখনই এই বার্তাটি খুলুন', 'কোনো ডাক্তার এখনো উত্তর দেননি। এই বার্তাটি এখনই খুলুন। খারাপ লাগলে ৯৯৯ নম্বরে কল করুন অথবা এখনই হাসপাতালে যান।', 'Open this message now', 'No doctor has answered yet. Open this message now. If you feel unwell, call 999 or go to a hospital now.'],
        'vault.critical_alert.doctor_acted' => ['একজন ডাক্তার আপনার বার্তা দেখেছেন', 'আপনি যা লিখেছিলেন, একজন ডাক্তার তা দেখেছেন। বিস্তারিত জানতে খুলুন।', 'A doctor has looked at it', 'A doctor has looked at what you entered. Open it to read more.'],
        // plan-WP-21 decision 16: no word of the question or of the answer.
        'chat.answered' => ['একজন ডাক্তার উত্তর দিয়েছেন', 'আপনি হেল্পার থেকে যা পাঠিয়েছিলেন, একজন ডাক্তার তার উত্তর দিয়েছেন। খুলে দেখুন।', 'A doctor has answered you', 'A doctor has answered what you sent from the helper. Open it to read.'],
    ];

    /**
     * The text message of an invitation (plan-WP-08 decision 14), key => [bn body, en body]: it names nobody and holds no
     * code, so a wrong number learns nothing.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array ACCOUNTS_SMS = [
        // CR-28: each fits one text message (a Bangla one holds 70 characters), only `deletion_accepted` may take two.
        'accounts.deletion_in_progress' => [
            '{{brand}}: মোছার অনুরোধটি দেখছি। চাইলে এখনও বাতিল করতে পারেন।',
            '{{brand}}: We are looking at your deletion request. You can still cancel it.',
        ],
        'accounts.deletion_accepted' => [
            '{{brand}}: আপনার অ্যাকাউন্ট বন্ধ। রাখতে {{date}}-এর মধ্যে সাইন ইন করে "রাখুন" চাপুন। এরপর তথ্য স্থায়ীভাবে মুছে যাবে।',
            '{{brand}}: Your account is switched off. To keep it, sign in by {{date}} and press Keep. After that day your data is deleted for good.',
        ],
        'accounts.deletion_last_notice' => [
            '{{brand}}: {{date}}-এর পর তথ্য মুছবে। রাখতে সাইন ইন করে "রাখুন" চাপুন।',
            '{{brand}}: After {{date}} your data is deleted for good. To keep your account, sign in by then and press Keep.',
        ],
        // The last text of all, sent once after the erasure to the number that is gone from the database by then.
        'accounts.account_deleted' => [
            'আপনার {{brand}} অ্যাকাউন্ট মুছে গেছে। আইন যা রাখতে বলে, শুধু তা রাখি।',
            'Your {{brand}} account is deleted. We keep only what the law asks us to keep.',
        ],
        'accounts.deletion_kept' => [
            '{{brand}}: অ্যাকাউন্ট আবার চালু। আপনি না করে থাকলে আমাদের জানান।',
            '{{brand}}: Your account is open again. Nothing was deleted. If this was not you, contact us.',
        ],
        'accounts.deletion_accept_undone' => [
            '{{brand}}: অ্যাকাউন্ট আবার চালু। মোছার অনুরোধটি আমরা এখনও দেখছি।',
            '{{brand}}: The account is open again. We are still looking at the deletion request.',
        ],
        'accounts.dependant_deletion_requested' => [
            '{{brand}}: পরিবারের একজনের তথ্য মোছার অনুরোধ এসেছে। অ্যাপে দেখুন।',
            '{{brand}}: Someone in your family asked us to delete the record of a member you manage. You can cancel this in My data rights.',
        ],
        'accounts.dependant_deletion_accepted' => [
            '{{brand}}: পরিবারের একজনের তথ্য বন্ধ। {{date}}-এর মধ্যে রাখতে পারেন।',
            '{{brand}}: The record of a member you manage is switched off. To keep it, open My data rights by {{date}} and press Keep.',
        ],
        'accounts.dependant_deletion_last_notice' => [
            '{{brand}}: পরিবারের একজনের তথ্য {{date}}-এর পর মুছবে। অ্যাপে দেখুন।',
            '{{brand}}: After {{date}} the record of a family member you manage is deleted for good. To keep it, sign in and press Keep.',
        ],
        'accounts.removed_deletion_accepted' => [
            '{{brand}}: পরিবারের একজনের তথ্য {{date}}-এর পর মুছবে। রাখতে জানান।',
            '{{brand}}: The record of a removed family member is deleted for good after {{date}}. To keep it, contact us.',
        ],
        'accounts.removed_deletion_last_notice' => [
            '{{brand}}: পরিবারের একজনের তথ্য {{date}}-এর পর মুছবে। রাখতে জানান।',
            '{{brand}}: The record of a removed family member is deleted for good after {{date}}. To keep it, contact us.',
        ],
        'accounts.restored_deletion_accepted' => [
            '{{brand}}: মোছা তথ্য ফিরে এসেছে, বন্ধ আছে। {{date}}-এর পর মুছবে।',
            '{{brand}}: Deleted data came back in a repair. It is switched off and is deleted for good after {{date}}. You need not do anything.',
        ],
        'accounts.restored_deletion_last_notice' => [
            '{{brand}}: ফিরে আসা মোছা তথ্য {{date}}-এর পর স্থায়ীভাবে মুছবে।',
            '{{brand}}: The deleted data that came back in a repair is deleted for good after {{date}}. You need not do anything.',
        ],
        'accounts.removed_deletion_in_progress' => [
            '{{brand}}: পরিবারের একজনের তথ্য মোছার অনুরোধ দেখছি। রাখতে জানান।',
            '{{brand}}: We are looking at a request to delete the record of a removed family member. To keep it, contact us.',
        ],
        'accounts.invitation_received' => [
            '{{brand}}: আপনার একটি আমন্ত্রণ আছে। দেখতে এই নম্বর দিয়ে সাইন ইন করুন।',
            'You have an invitation on {{brand}}. Sign in with this number to see it.',
        ],
        // To whoever had the text above about an own-account move that was stopped (decision 38). It names nobody either.
        'accounts.invitation_stopped' => [
            '{{brand}}: আপনার আমন্ত্রণটি বাতিল হয়েছে। আপনাকে কিছু করতে হবে না।',
            '{{brand}}: Your invitation was stopped. You do not need to do anything.',
        ],
        // plan-WP-08 group D2 (decision 37): to the OLD number, with the single-use objection link. No name, no number.
        'accounts.phone_move_requested' => [
            '{{brand}}: কেউ আপনার অ্যাকাউন্ট অন্য একটি নম্বরে নিতে চেয়েছেন। আপনি না হলে এখনই এখানে থামান: {{link}}',
            '{{brand}}: someone asked to move your account to another number. If this was not you, stop it here now: {{link}}',
        ],
        // The way back: to the number the account has NOW. It names no owner: staff do not know yet who that is.
        'accounts.phone_return_requested' => [
            '{{brand}}: আপনার অ্যাকাউন্টের আগের একটি নম্বর থেকে অ্যাকাউন্টটি ফেরত চাওয়া হয়েছে। অ্যাকাউন্টটি আপনার হলে এখানে জানান: {{link}}',
            '{{brand}}: an earlier number of your account asks to have the account back. If the account is yours, tell us here: {{link}}',
        ],
        // The way back is approved: to the number given up. No link: it could lock the owner out again.
        'accounts.phone_return_old_number' => [
            '{{brand}}: যে অ্যাকাউন্ট এই নম্বর ব্যবহার করছিল, সেটি আগের নম্বরে ফিরে গেছে। প্রশ্ন থাকলে সাপোর্টে যোগাযোগ করুন।',
            '{{brand}}: the account that used this number went back to its earlier number. Contact support if you have a question.',
        ],
        // After the decision: the new number hears yes or no (never which detail did not match), the old one that it is
        // replaced, with the freeze link of WP-07 (72 hours, once).
        'accounts.phone_move_decided' => [
            '{{brand}}: আপনার অ্যাকাউন্ট এখন এই নম্বরে। এই নম্বর দিয়ে সাইন ইন করে নতুন পিন দিন।',
            '{{brand}}: your account now uses this number. Sign in with this number and choose a new PIN.',
        ],
        'accounts.phone_move_refused' => [
            '{{brand}}: অ্যাকাউন্টটি আপনার কি না আমরা নিশ্চিত হতে পারিনি, তাই এই নম্বরে আনা হয়নি। সাহায্য লাগলে সাপোর্টে যোগাযোগ করুন।',
            '{{brand}}: we could not confirm that the account is yours, so it was not moved to this number. Contact support if you need help.',
        ],
        'accounts.phone_move_old_number' => [
            '{{brand}}: আপনার অ্যাকাউন্ট আর এই নম্বর ব্যবহার করছে না। আপনি না চাইলে {{hours}} ঘণ্টার মধ্যে এখানে অ্যাকাউন্ট লক করুন: {{link}}',
            '{{brand}}: your account no longer uses this number. If you did not ask for this, lock the account here within {{hours}} hours: {{link}}',
        ],
    ];

    /**
     * The duty roster (plan-WP-11 decision 52, group E1), to the doctor concerned. {{date}}, {{from}} and {{to}} are Dhaka
     * time; a doctor taken off a shift gets the notice of a cancelled one. The last one is for operations: a published shift
     * has nobody who can work for a seat; {{date}} and {{time}} are those of the first such shift.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}> as SECURITY
     */
    public const array ROSTER = [
        'doctor.shift_published' => ['নতুন ডিউটি', '{{date}} তারিখে {{from}} থেকে {{to}} আপনার ডিউটি আছে। "আমার শিফট" পাতায় দেখুন।', 'New duty shift', 'You are on duty on {{date}} from {{from}} to {{to}}. See "My shifts".'],
        'doctor.shift_changed' => ['ডিউটির সময় বদলেছে', 'আপনার ডিউটির নতুন সময়: {{date}}, {{from}} থেকে {{to}}।', 'Duty shift changed', 'The new time of your duty: {{date}}, {{from}} to {{to}}.'],
        'doctor.shift_cancelled' => ['ডিউটি বাতিল', '{{date}} তারিখে {{from}} থেকে {{to}} আপনার ডিউটি বাতিল হয়েছে।', 'Duty shift cancelled', 'Your duty on {{date}} from {{from}} to {{to}} is cancelled.'],
        'doctor.duty_roles_changed' => ['ডিউটির দায়িত্ব বদলেছে', '{{date}} তারিখে আপনার ডিউটির দায়িত্ব বদলানো হয়েছে। প্রশ্ন থাকলে অপারেশনস টিমকে জানান।', 'Duty roles changed', 'Your duty roles were changed on {{date}}. If you have a question, ask the operations team.'],
        'staff.duty_seat_empty' => ['একটি শিফটে কাজ করার মতো কেউ নেই', '{{date}} তারিখে {{time}}-এর শিফটে কাজ করতে পারেন এমন ডিউটি ডাক্তার বা সুপারভাইজার নেই। রোস্টারে অন্য একজনকে দিন, আর পরের শিফটগুলোও দেখে নিন।', 'A shift has nobody who can work', 'The shift on {{date}} at {{time}} has no duty doctor or no supervisor who can work. Add somebody in the roster, and check the shifts after it too.'],
    ];

    /** Swap and give-up requests (plan-WP-11 decision 45): the day and the time only, never a name, a note or a reason. */
    public const array SWAPS = [
        'doctor.shift_swap_asked' => ['একজন সহকর্মী আপনাকে শিফট দিতে চান', '{{date}} তারিখে {{time}}-এর শিফট আপনি নিতে পারবেন কি না জানান। "আমার শিফট" পাতায় উত্তর দিন।', 'A colleague asks you to take a shift', 'Can you take the shift on {{date}} at {{time}}? Answer in "My shifts".'],
        'doctor.shift_swap_answered' => ['সহকর্মী উত্তর দিয়েছেন', '{{date}} তারিখে {{time}}-এর শিফট নিয়ে আপনার অনুরোধের উত্তর এসেছে। "আমার শিফট" পাতায় দেখুন।', 'Your colleague answered', 'There is an answer to your request about the shift on {{date}} at {{time}}. See "My shifts".'],
        'doctor.shift_swap_decided' => ['শিফট বদলের সিদ্ধান্ত হয়েছে', '{{date}} তারিখে {{time}}-এর শিফটের অনুরোধ নিয়ে সিদ্ধান্ত হয়েছে। "আমার শিফট" পাতায় দেখুন।', 'Decision about a shift request', 'The request about the shift on {{date}} at {{time}} is decided. See "My shifts".'],
        'doctor.shift_swap_closed' => ['শিফটের অনুরোধ বন্ধ হয়েছে', '{{date}} তারিখে {{time}}-এর শিফটের অনুরোধ আর খোলা নেই। আপনাকে কিছু করতে হবে না।', 'Shift request closed', 'The request about the shift on {{date}} at {{time}} is not open any more. You do not need to do anything.'],
        'staff.shift_swap_waiting' => ['শিফটের একটি অনুরোধ সিদ্ধান্তের অপেক্ষায়', '{{date}} তারিখে {{time}}-এর শিফট নিয়ে একটি অনুরোধ আছে। শিফট শুরুর আগে সিদ্ধান্ত দিন।', 'A shift request waits for a decision', 'There is a request about the shift on {{date}} at {{time}}. Decide before the shift starts.'],
    ];

    /**
     * plan-WP-11 decision 51, group B: in-app only, general words. No template holds a reason, a document or a number.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array DOCTOR_REVIEW = [
        'doctor.application_changes_requested' => ['আবেদনে কিছু ঠিক করতে হবে', 'যাচাইকারী আপনার আবেদনে কিছু ঠিক করতে বলেছেন। আবেদনটি খুলে দেখুন, ঠিক করে আবার পাঠান।', 'Your application needs changes', 'The reviewer asked you to correct something. Open your application, correct it and send it again.'],
        'doctor.application_approved' => ['আপনার আবেদন অনুমোদিত হয়েছে', 'আপনি এখন দরদীতে ডাক্তার হিসেবে কাজ করতে পারবেন। সাইন ইন করে আপনার সময়সূচি দিন।', 'Your application is approved', 'You can now work as a doctor on Dorodi. Sign in and set your schedule.'],
        'doctor.application_rejected' => ['আপনার আবেদন গ্রহণ করা হয়নি', 'কারণ ও আবার আবেদনের তারিখ আপনার আবেদনের পাতায় আছে।', 'Your application was not accepted', 'The reason and the day you may apply again are on your application page.'],
        'doctor.credential_due' => ['নথির মেয়াদ শেষ হচ্ছে', 'আপনার একটি নথির মেয়াদ {{date}} তারিখে শেষ হবে। তার আগে নতুন নথি পাঠান।', 'A document ends soon', 'One of your documents ends on {{date}}. Send the new one before that day.'],
        'doctor.credential_expired' => ['নথির মেয়াদ শেষ', 'আপনার একটি নথির মেয়াদ {{date}} তারিখে শেষ হয়েছে। নতুন নথি পাঠান।', 'A document has ended', 'One of your documents ended on {{date}}. Send the new one.'],
        'doctor.credential_renewal_verified' => ['নতুন নথি গ্রহণ করা হয়েছে', 'আপনার পাঠানো নতুন নথি যাচাই করে গ্রহণ করা হয়েছে।', 'Your new document is accepted', 'The new document you sent was checked and accepted.'],
        'doctor.credential_renewal_rejected' => ['নতুন নথি গ্রহণ করা হয়নি', 'আপনার পাঠানো নতুন নথি গ্রহণ করা হয়নি। কারণ দেখে আবার পাঠান।', 'Your new document was not accepted', 'The new document you sent was not accepted. Read the reason and send it again.'],
        'doctor.document_missing' => ['একটি নথি দরকার', 'আপনার প্রোফাইলে একটি দরকারি নথি নেই। নথির পাতা খুলে সেটি পাঠান।', 'A document is needed', 'A required document is missing from your profile. Open your documents page and send it.'],
        'doctor.status_suspended' => ['আপনার কাজ সাময়িক বন্ধ', 'দরদীতে আপনার ডাক্তার হিসেবে কাজ সাময়িক বন্ধ রাখা হয়েছে। জানতে সাপোর্টে যোগাযোগ করুন।', 'Your work is paused', 'Your work as a doctor on Dorodi is paused. Contact support to know more.'],
        'doctor.status_reinstated' => ['আপনি আবার কাজ করতে পারবেন', 'দরদীতে আপনার ডাক্তার হিসেবে কাজ আবার চালু হয়েছে। আপনার সময়সূচি দেখে নিন।', 'You can work again', 'Your work as a doctor on Dorodi is open again. Please check your schedule.'],
        'doctor.profile_change_decided' => ['প্রোফাইলের পরিবর্তন দেখা হয়েছে', 'আপনার পাঠানো প্রোফাইলের পরিবর্তন যাচাই হয়েছে। ফল আপনার প্রোফাইলে দেখুন।', 'Your profile change was checked', 'The profile change you sent was checked. See the answer on your profile.'],
        'staff.doctor_expiry_failed' => ['ডাক্তারের মেয়াদ দেখার কাজ শেষ হয়নি', 'কোনো কোনো ডাক্তারের নথির মেয়াদ আজ দেখা যায়নি। কারিগরি দলকে এখনই জানান।', 'The check of ended documents failed', 'For some doctors the check of ended documents did not finish today. Tell the technical team now.'],
    ];

    /**
     * plan-WP-12 decision 49, in-app only. A notice may be read by whoever holds the phone: no template holds a health word, the
     * speciality, a price or a reason. BookingNotices sends them to the patient's side, the doctor and the office.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array BOOKINGS = [
        'booking.confirmed' => ['বুকিং নিশ্চিত হয়েছে', '{{doctor}}-এর সাথে {{date}} তারিখে {{time}}-এ আপনার সময় ঠিক হয়েছে।', 'Booking confirmed', 'Your time with {{doctor}} is set for {{date}} at {{time}}.'],
        'booking.paid_too_late' => ['সময়টি আর পাওয়া যায়নি', 'টাকা আসার আগেই {{date}} তারিখের {{time}}-এর বুকিং শেষ হয়ে গেছে। পুরো টাকা ফেরত পাবেন। চাইলে আবার বুক করুন।', 'The time was gone', 'The booking for {{date}} at {{time}} had ended before the payment came. You get all of it back. You can book again.'],
        'booking.moved' => ['বুকিংয়ের সময় বদলেছে', '{{doctor}}-এর সাথে আপনার নতুন সময় {{date}} তারিখে {{time}}।', 'Booking moved', 'Your new time with {{doctor}} is {{date}} at {{time}}.'],
        'booking.cancelled' => ['বুকিং বাতিল হয়েছে', '{{doctor}}-এর সাথে {{date}} তারিখের {{time}}-এর বুকিং বাতিল হয়েছে।', 'Booking cancelled', 'The booking with {{doctor}} on {{date}} at {{time}} is cancelled.'],
        'booking.doctor_cannot_come' => ['ডাক্তার এই সময়ে আসতে পারবেন না', '{{doctor}} {{date}} তারিখে {{time}}-এ থাকতে পারবেন না। বুকিং খুলে অন্য সময় নিন, অথবা বাতিল করে পুরো টাকা ফেরত নিন।', 'The doctor cannot come at this time', '{{doctor}} cannot be there on {{date}} at {{time}}. Open the booking to choose another time, or cancel and get everything back.'],
        'booking.doctor_new' => ['নতুন বুকিং', '{{date}} তারিখে {{time}}-এ একজন রোগী আপনার সময় নিয়েছেন।', 'New booking', 'A patient booked your time on {{date}} at {{time}}.'],
        'booking.doctor_moved' => ['একটি বুকিং সরানো হয়েছে', 'একজন রোগী নতুন সময় নিয়েছেন: {{date}} তারিখে {{time}}।', 'A booking was moved', 'A patient chose another time: {{date}} at {{time}}.'],
        'booking.doctor_cancelled' => ['একটি বুকিং বাতিল হয়েছে', '{{date}} তারিখের {{time}}-এর বুকিং বাতিল হয়েছে।', 'A booking was cancelled', 'The booking on {{date}} at {{time}} is cancelled.'],
        'booking.office_doctor_out' => ['রোগীকে ফোন করতে হবে', '{{date}} তারিখে {{time}}-এর বুকিংয়ে ডাক্তার আসতে পারবেন না। রোগী এখনো অন্য সময় নেননি।', 'A patient has to be called', 'The doctor cannot come for the booking on {{date}} at {{time}}. The patient has not chosen another time yet.'],
        // plan-WP-19 decision 19: what a doctor who cannot come did. "Could not come" and no more: the reason is told to nobody.
        'booking.out_cancelled' => ['ডাক্তার আসতে পারছেন না, বুকিং বাতিল', '{{doctor}} {{date}} তারিখে {{time}}-এ আসতে পারছেন না, তাই বুকিংটি বাতিল হয়েছে। পুরো টাকা ফেরত পাবেন। চাইলে আবার বুক করুন।', 'The doctor cannot come, the booking is cancelled', '{{doctor}} cannot come on {{date}} at {{time}}, so the booking is cancelled. You get everything back. You can book again.'],
        'booking.out_passed' => ['আপনার ডাক্তার বদলেছেন', '{{date}} তারিখে {{time}}-এ এখন {{doctor}} আপনাকে দেখবেন। সময় একই আছে, বাড়তি কোনো খরচ নেই। না চাইলে শুরুর আগে বাতিল করে পুরো টাকা ফেরত নিন।', 'You have another doctor', '{{doctor}} will see you on {{date}} at {{time}}. The time stays and it costs you nothing more. If you do not want this, cancel before the start and get everything back.'],
        'booking.out_offer' => ['আপনার উত্তর দরকার: অন্য ডাক্তার', '{{date}} তারিখে {{time}}-এ আপনার ডাক্তার আসতে পারছেন না। একই সময়ে আরেকজন ডাক্তার আছেন, তাঁর ফি বেশি। বুকিং খুলে হ্যাঁ বা না বলুন।', 'Please answer: another doctor', 'Your doctor cannot come on {{date}} at {{time}}. Another doctor is free at the same time and costs more. Open the booking and say yes or no.'],
        'booking.out_moved' => ['ডাক্তার নতুন সময় দিয়েছেন', '{{doctor}} আগের সময়ে আসতে পারছেন না। নতুন সময় {{date}} তারিখে {{time}}। বুকিং খুলে জানান এই সময় চলবে কি না। না চললে পুরো টাকা ফেরত নিতে পারেন।', 'The doctor gave you a new time', '{{doctor}} cannot come at the old time. The new time is {{date}} at {{time}}. Open the booking and say if it fits. If not, you can get everything back.'],
        'booking.doctor_given_away' => ['রোগী অন্য ডাক্তারের কাছে গেছেন', '{{date}} তারিখের {{time}}-এর রোগীকে এখন অন্য একজন ডাক্তার দেখবেন।', 'The patient has another doctor', 'Another doctor now sees the patient of {{date}} at {{time}}.'],
        'booking.doctor_moved_by_us' => ['একটি বুকিং আপনার নতুন সময়ে', 'আপনার একটি বুকিং এখন {{date}} তারিখে {{time}}। রোগীকে জানানো হয়েছে।', 'A booking has its new time', 'One of your bookings is now on {{date}} at {{time}}. The patient has been told.'],
        'booking.office_doctor_often_out' => ['একজন ডাক্তার বারবার আসতে পারছেন না', '{{doctor}} গত ৩০ দিনে কয়েকবার ঠিক করা সময়ে আসতে পারেননি। তাঁর সাথে কথা বলুন।', 'A doctor often cannot come', '{{doctor}} could not come several times in the last 30 days. Please talk to them.'],
    ];

    /**
     * "A doctor now" (plan-WP-12 decision 49), in the app only: the patient is looking at the page. No health word, no speciality, no
     * reason. The `staff.` ones go to the supervisor of the shift and to the office, without a name.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array QUEUE = [
        'booking.queue_in_line' => ['আপনি সারিতে আছেন', 'একজন ডাক্তার খোঁজা হচ্ছে। পাতাটি খোলা রাখুন।', 'You are in the line', 'We are looking for a doctor. Keep the page open.'],
        'booking.queue_paid_too_late' => ['সারিতে দাঁড়ানো যায়নি', 'টাকা আসার আগেই বুকিংটি শেষ হয়ে গেছে। পুরো টাকা ফেরত পাবেন। চাইলে আবার চেষ্টা করুন।', 'You are not in the line', 'The booking had ended before the payment came. You get all of it back. You can try again.'],
        'booking.queue_doctor_found' => ['ডাক্তার পাওয়া গেছে', '{{doctor}} আপনাকে দেখবেন। এখনই পাতাটি খুলুন।', 'A doctor is ready', '{{doctor}} will see you. Open the page now.'],
        'booking.queue_nobody' => ['এখন কোনো ডাক্তার পাওয়া যায়নি', 'সময়মতো কোনো ডাক্তার খালি হননি। আপনার টাকা ফেরত যাবে। অন্য সময়ের জন্য বুক করতে পারেন।', 'No doctor was free', 'No doctor became free in time. Your money goes back. You can book a time instead.'],
        'booking.queue_back_in_line' => ['আবার সারির শুরুতে', 'ডাক্তার আসতে পারেননি। আপনি আবার সারিতে আছেন, আগের অপেক্ষার সময় হিসাবে আছে।', 'Back in the line', 'The doctor could not come. You are in the line again and keep the time you have waited.'],
        'booking.queue_ended' => ['পরামর্শটি বাতিল হয়েছে', 'ডাক্তারের জন্য অপেক্ষা শেষ করা হয়েছে। বিস্তারিত বুকিংয়ে দেখুন।', 'The consult is cancelled', 'The wait for a doctor was ended. Open the booking to see more.'],
        'booking.no_show_patient' => ['আপনাকে পাওয়া যায়নি', 'ডাক্তার অপেক্ষা করেছিলেন, আপনি আসেননি। ভুল মনে হলে আমাদের জানান।', 'You were not there', 'The doctor waited and you did not come. Tell us if this is wrong.'],
        'booking.no_show_doctor' => ['ডাক্তার আসেননি', 'আমরা দুঃখিত। বিস্তারিত বুকিংয়ে দেখুন, আর চাইলে আবার বুক করুন।', 'The doctor did not come', 'We are sorry. Open the booking to see more. You can book again.'],
        'staff.queue_nobody_there' => ['রোগী অপেক্ষায়, ডাক্তার নেই', '{{count}} জন রোগী সারিতে, কোনো ডিউটি ডাক্তার চালু নেই।', 'Patients wait and no doctor is there', '{{count}} patients are in the line and no duty doctor is switched on.'],
        'staff.queue_nobody_left' => ['একজন রোগীকে কেউ নিচ্ছেন না', 'চালু থাকা কোনো ডাক্তার এই রোগীকে নিতে পারছেন না। সারি দেখুন।', 'Nobody takes a patient', 'None of the doctors who are there can take this patient. Look at the line.'],
        'staff.queue_urgent_nobody_left' => ['জরুরি: একজন রোগীকে কেউ নিচ্ছেন না', 'এই রোগী জরুরি বলে সারির শুরুতে আছেন। এখনই সারি দেখুন।', 'Urgent: nobody takes a patient', 'This patient stands first because it is urgent. Look at the line now.'],
        'staff.queue_silent_doctor' => ['ডাক্তার হ্যাঁ বলেছেন, কিছু শুরু হয়নি', 'একজন ডাক্তার রোগী নিয়েছেন, কিন্তু সময় পেরিয়ে গেছে। সারি দেখে ঠিক করুন।', 'A doctor said yes and nothing happened', 'A doctor took a patient and the minutes for it are over. Look at the line and decide.'],
        'staff.doctor_no_shows' => ['একজন ডাক্তার বারবার আসেননি', '৩০ দিনে {{count}} বার একজন ডাক্তার পরামর্শে আসেননি।', 'A doctor did not come several times', 'In 30 days one doctor did not come to {{count}} consults.'],
    ];

    /**
     * The clock before a consult (plan-WP-15 decisions 12 and 14), in the app: a day, an hour and ten minutes. {{hours}} is the
     * time before the start in which a cancelled booking gives no money back.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array REFERRALS = [
        'referral.waits' => ['ডাক্তার আরেকজন ডাক্তার দেখাতে বলেছেন', 'পরামর্শের পর ডাক্তার আপনাকে আরেকজন ডাক্তার দেখাতে বলেছেন। কারণটি পড়ুন, তারপর রাজি কি না জানান।', 'A doctor asks you to see another doctor', 'After the consult your doctor asks you to see another doctor. Read why, then say if you agree.'],
    ];

    public const array REMINDERS = [
        'booking.reminder_day' => ['আগামীকাল আপনার পরামর্শ', '{{doctor}}-এর সাথে {{date}} তারিখে {{time}}-এ। শুরুর আগের {{hours}} ঘণ্টার মধ্যে বাতিল করলে টাকা ফেরত নেই।', 'Your consult is tomorrow', 'With {{doctor}} on {{date}} at {{time}}. If you cancel in the last {{hours}} hours before it, no money comes back.'],
        'booking.reminder_hour' => ['এক ঘণ্টা পর আপনার পরামর্শ', '{{doctor}}-এর সাথে {{time}}-এ। একটু আগে অ্যাপ খুলে রাখুন।', 'Your consult is in an hour', 'With {{doctor}} at {{time}}. Open the app a little earlier.'],
        'booking.reminder_soon' => ['একটু পর আপনার পরামর্শ', '{{minutes}} মিনিট পর শুরু। এখনই অপেক্ষার ঘরে আসতে পারেন।', 'Your consult begins soon', 'It begins in {{minutes}} minutes. You can come to the waiting room now.'],
        // A mark of the setting that is none of the three: no word about how long it still takes.
        'booking.reminder' => ['আপনার পরামর্শ আছে', '{{doctor}}-এর সাথে {{date}} তারিখে {{time}}-এ।', 'You have a consult', 'With {{doctor}} on {{date}} at {{time}}.'],
    ];

    /**
     * plan-WP-17 decisions 24 and 25, in-app only: the end of a consult. No medicine, no illness, no reason.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array CONSULTS = [
        'consult.closed_for_doctor' => ['কলের পর প্রেসক্রিপশন দেওয়া হয়নি', '{{person}}: {{date}} তারিখের কলের পর ডাক্তার প্রেসক্রিপশন দেননি। আপনার টাকা ও নতুন বুকিং এখানে দেখুন।', 'No prescription after the call', '{{person}}: after the call on {{date}} the doctor gave no prescription. Here you see your money and can book again.'],
        'consult.not_signed' => ['একটি পরামর্শ এখনো খোলা', '{{date}} তারিখে {{time}}-এ কল শেষ হয়েছে। রোগী অপেক্ষা করছেন। সই করুন, অথবা প্রেসক্রিপশন ছাড়া শেষ করুন।', 'A consult is still open', 'The call on {{date}} ended at {{time}}. The patient is waiting. Sign, or end it without a prescription.'],
    ];

    /**
     * plan-WP-17 decisions 17, 26, 36, 37 and 39, in the app. No medicine, no illness and no reason; the title names nobody.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array PRESCRIPTIONS = [
        'prescription.signed' => ['নতুন প্রেসক্রিপশন এসেছে', '{{person}}: {{date}} তারিখের প্রেসক্রিপশন এসেছে। প্রথম ডোজের আগে খুলে দেখুন।', 'A new prescription is here', '{{person}}: the prescription of {{date}} is here. Open it before the first dose.'],
        'prescription.changed' => ['একটি প্রেসক্রিপশন বদলানো হয়েছে', '{{person}}: {{date}} তারিখের প্রেসক্রিপশন বদলানো হয়েছে। পরের ডোজের আগে দেখে নিন।', 'A prescription was changed', '{{person}}: the prescription of {{date}} was changed. Look at it before the next dose.'],
        'prescription.cancelled' => ['একটি প্রেসক্রিপশন বাতিল হয়েছে', '{{person}}: {{date}} তারিখের প্রেসক্রিপশন বাতিল করা হয়েছে। এটি আর ব্যবহার করবেন না।', 'A prescription was cancelled', '{{person}}: the prescription of {{date}} was cancelled. Do not use it any more.'],
        'prescription.note' => ['প্রথম ডোজের আগে এটি পড়ুন', '{{person}}: আপনি গোপন রেখেছেন এমন একটি ওষুধের সঙ্গে এই প্রেসক্রিপশন না-ও চলতে পারে। খাওয়ার আগে ডাক্তার বা ফার্মাসিস্টকে জিজ্ঞেস করুন।', 'Read this before the first dose', '{{person}}: this prescription may not go together with a medicine you keep private. Ask your doctor or pharmacist before you take it.'],
        'prescription.quiet_note' => ['প্রেসক্রিপশনে একটি নোট আছে', '{{person}}: আপনি গোপন রেখেছেন এমন একটি ওষুধের সঙ্গে এই প্রেসক্রিপশন না-ও চলতে পারে। খাওয়ার আগে ডাক্তার বা ফার্মাসিস্টকে জিজ্ঞেস করুন।', 'There is a note on a prescription', '{{person}}: this prescription may not go together with a medicine you keep private. Ask your doctor or pharmacist before you take it.'],
        'prescription.visit_due' => ['ডাক্তার দেখানোর সময় হয়েছে', '{{person}}: পরের ভিজিট বুক করুন। ডাক্তারকে না জিজ্ঞেস করে এই ওষুধ বন্ধ করবেন না।', 'It is time for the next visit', '{{person}}: book your visit. Do not stop this medicine without asking your doctor.'],
        'prescription.medicine_time' => ['ওষুধের সময় হয়েছে', '{{person}}: এখন কী খেতে হবে, খুলে দেখুন।', 'Time for your medicine', '{{person}}: open it to see what to take now.'],
        'prescription.shown_to_doctor' => ['একজন রোগী আপনাকে একটি ওষুধের কথা জানিয়েছেন', '{{date}} তারিখের পরামর্শের রোগী আপনাকে আরেকটি ওষুধ দেখিয়েছেন। প্রেসক্রিপশন খুলে মিলিয়ে দেখুন।', 'A patient showed you a medicine', 'The patient of the consult on {{date}} showed you another medicine. Open the prescription and check it.'],
        'prescription.report_sent' => ['একটি রিপোর্ট এসেছে', '{{date}} তারিখের পরামর্শের রোগী রিপোর্ট পাঠিয়েছেন। লিখে উত্তর দিন, অথবা ভিজিটের কথা বলুন।', 'A report was sent to you', 'The patient of the consult on {{date}} sent a report. Answer in writing, or offer a visit.'],
        'prescription.report_answered' => ['ডাক্তার উত্তর দিয়েছেন', '{{person}}: আপনার পাঠানো রিপোর্টের উত্তর এসেছে।', 'The doctor has answered', '{{person}}: there is an answer to the report you sent.'],
        // To the other medical leads and the admins (decision 26): the number, and nothing about anybody.
        'staff.prescription_cancelled_own_side' => ['নিজের পক্ষের একটি প্রেসক্রিপশন বাতিল হয়েছে', 'একজন মেডিকেল লিড {{number}} নম্বর প্রেসক্রিপশন বাতিল করেছেন। রোগী বা ডাক্তার তাঁর নিজের পক্ষের কেউ।', 'A prescription of the own side was cancelled', 'A medical lead cancelled prescription {{number}}. The patient or the doctor belongs to their own side.'],
    ];

    /** The mail to the doctor (plan-WP-15 decision 10): a date and a time, never a patient. key => as SECURITY. */
    public const array DOCTOR_BOOKING_MAIL = [
        'booking.doctor_new' => ['{{brand}}: নতুন বুকিং', '{{date}} তারিখে {{time}}-এ একজন রোগী আপনার সময় নিয়েছেন। বিস্তারিত অ্যাপে।', '{{brand}}: new booking', 'A patient booked your time on {{date}} at {{time}}. The details are in the app.'],
        'booking.doctor_moved' => ['{{brand}}: একটি বুকিং সরানো হয়েছে', 'একজন রোগী নতুন সময় নিয়েছেন: {{date}} তারিখে {{time}}। বিস্তারিত অ্যাপে।', '{{brand}}: a booking was moved', 'A patient chose another time: {{date}} at {{time}}. The details are in the app.'],
        'booking.doctor_cancelled' => ['{{brand}}: একটি বুকিং বাতিল হয়েছে', '{{date}} তারিখের {{time}}-এর বুকিং বাতিল হয়েছে।', '{{brand}}: a booking was cancelled', 'The booking on {{date}} at {{time}} is cancelled.'],
    ];

    /**
     * The video call (plan-WP-16, "Notices"). No name and no speciality: the title stands alone in the notice centre.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}> key => [bn title, bn body, en title, en body]
     */
    public const array CALLS = [
        // plan-WP-24 decision 22: a health worker beside the patient.
        'assist.started' => ['একজন স্বাস্থ্যকর্মী এখন সাহায্য করছেন', '{{name}} {{time}} পর্যন্ত আপনাদের হয়ে ডাক্তার দেখানোর সময় নিতে ও টাকা দেওয়ার পাতা খুলতে পারবেন। রিপোর্ট বা প্রেসক্রিপশন দেখতে পারবেন না। আপনি না চাইলে এখানে শেষ করুন।', 'A health worker is helping now', 'Until {{time}}, {{name}} can book a consult for you and open the page to pay. They cannot see reports or prescriptions. If you do not want this, end it here.'],
        'call.ringing' => ['আপনার ডাক্তার অপেক্ষা করছেন', 'এখনই ভিডিও কলে আসুন।', 'Your doctor is waiting', 'Join the video call now.'],
        'call.doctor_gone' => ['ডাক্তারের সংযোগ কেটে গেছে', 'আপনার সময় ধরে রাখা আছে {{time}} পর্যন্ত। কলের পাতা খুলে রাখুন।', 'The connection to the doctor broke', 'We hold your time until {{time}}. Keep the page of the call open.'],
        'call.invited' => ['একটি ভিডিও কলে আপনাকে ডাকা হয়েছে', 'এসএমএসে পাওয়া কোডটি {{minutes}} মিনিটের মধ্যে লিখুন।', 'You are invited into a video call', 'Type the code from the SMS within {{minutes}} minutes.'],
        'staff.consult_waits' => ['একটি পরামর্শের সিদ্ধান্ত দরকার', 'পরামর্শটি শেষ হয়েছে, কিন্তু যথেষ্ট ছিল কি না জানা নেই।', 'A consult waits for a decision', 'It has ended, and nobody has said whether it was enough.'],
        'recording.ready' => ['কলের রেকর্ড তৈরি', 'রেকর্ডটি {{date}} পর্যন্ত আপনার পাতায় দেখতে পারবেন।', 'The recording of your call is ready', 'You can watch it on your page until {{date}}.'],
        'recording.request_ready' => ['কলের রেকর্ডটি দেখতে পারেন', 'রেকর্ডটি {{date}} পর্যন্ত দেখা যাবে।', 'You can watch the recording of your call', 'It is open until {{date}}.'],
        'recording.request_refused' => ['রেকর্ডের অনুরোধের উত্তর এসেছে', 'অফিস এবার রেকর্ডটি দিতে রাজি হয়নি।', 'Your request for a recording was answered', 'Our office did not agree this time.'],
        'staff.call_not_recorded' => ['একটি কল রেকর্ড হচ্ছে না', 'রেকর্ডার কাজ করছে না, বা জায়গা শেষ। কলটি চলছে।', 'A call is not being recorded', 'The recorder does not work, or the disk is full. The call goes on.'],
    ];

    /**
     * plan-WP-22: an order at a lab or a pharmacy. To the patient's side, then to the partner. Never what was ordered, and by whom: a phone
     * may lie in another hand. As SECURITY.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array ORDERS = [
        'order.accepted' => ['আপনার অর্ডার নেওয়া হয়েছে', 'পার্টনার আপনার অর্ডার নিয়েছে। কখন কী হবে, তা অর্ডারের পাতায় দেখুন।', 'Your order was accepted', 'The partner said yes to your order. Open the order to see what happens when.'],
        'order.ended' => ['আপনার একটি অর্ডার হচ্ছে না', 'অর্ডারটি শেষ হয়ে গেছে, তাই এটি আর হবে না। কারণ এবং আপনার টাকার খবর অর্ডারের পাতায় আছে।', 'One of your orders will not take place', 'The order has ended and will not take place. Open it to see why, and what happens with your money.'],
        'order.report_added' => ['আপনার রিপোর্ট এসেছে', 'ল্যাব আপনার স্বাস্থ্য রেকর্ডে একটি রিপোর্ট যোগ করেছে। অর্ডারের পাতা থেকে সেটি খুলুন।', 'Your report is here', 'The lab added a report to your health record. Open it from the page of the order.'],
        'order.priced' => ['আপনার অর্ডারের দাম জানা গেছে', 'ফার্মেসি জানিয়েছে তাদের কাছে কী আছে এবং দাম কত। অর্ডারের পাতায় দেখে সময়ের মধ্যে টাকা দিন, না চাইলে বাতিল করুন।', 'There is a price for your order', 'The pharmacy has said what it has and for how much. Look at the order, then pay in time or leave it.'],
        'order.paid' => ['একটি অর্ডারের টাকা দেওয়া হয়েছে', 'আপনার বলা দামে অর্ডারটির টাকা দেওয়া হয়েছে। এখন এটি তৈরি করে পাঠান।', 'An order is paid', 'The price you named is paid. Now get the order ready and send it.'],
        'order.came_in' => ['নতুন একটি অর্ডার এসেছে', 'একটি অর্ডার আপনার উত্তরের অপেক্ষায় আছে। খুলে হ্যাঁ বা না বলুন।', 'A new order came in', 'An order waits for your answer. Open it and say yes or no.'],
        'order.waiting' => ['একটি অর্ডার এখনও অপেক্ষায় আছে', 'এই অর্ডারের উত্তর এখনও দেওয়া হয়নি। সময়মতো উত্তর না দিলে অর্ডারটি নিজে থেকেই শেষ হয়ে যাবে।', 'An order is still waiting', 'This order has no answer yet. Without an answer in time it ends by itself.'],
        'order.stopped' => ['একটি অর্ডার শেষ হয়ে গেছে', 'এই অর্ডারের কাজ আর করতে হবে না। কারণ অর্ডারের পাতায় আছে।', 'An order has ended', 'There is nothing more to do for this order. Open it to see why.'],
    ];

    /**
     * The SMS of the notices (plan-WP-15 decisions 5 and 10), key => [bn, en]. Each fits into one part with the longest values.
     * Only the time and "open the app": no doctor, no patient, nothing about an illness. Some are off until an admin switches them
     * on (`notifications.sms_by_notice`). `payment.news` and `support.news` are shared: NoticeRule::$words names them.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array NOTICE_SMS = [
        'assist.started' => ['{{brand}}: স্বাস্থ্যকর্মী আপনাকে সাহায্য করছেন। না চাইলে অ্যাপে থামান।', '{{brand}}: a health worker is helping you now. If you do not want this, open the app and end it.'],
        'call.ringing' => ['{{brand}}: পরামর্শে আপনার জন্য অপেক্ষা চলছে। অ্যাপ খুলে কলে আসুন।', '{{brand}}: your consult is waiting for you. Open the app and join the call.'],
        'call.invited' => ['{{brand}}: ভিডিও কলের কোড {{code}}। {{minutes}} মিনিট চলবে।', '{{brand}}: {{code}} is your code for the video call. Open the app and type it within {{minutes}} minutes.'],
        'booking.confirmed' => ['{{brand}}: পরামর্শ ঠিক হয়েছে: {{date}}, {{time}}। অ্যাপে দেখুন।', '{{brand}}: your consult is booked for {{date}} at {{time}}. Open the app to see it.'],
        'booking.moved' => ['{{brand}}: পরামর্শের নতুন সময় {{date}}, {{time}}। অ্যাপে দেখুন।', '{{brand}}: your consult has a new time: {{date}} at {{time}}. Open the app to see it.'],
        'booking.cancelled' => ['{{brand}}: {{date}}, {{time}}-এর পরামর্শ বাতিল। অ্যাপে দেখুন।', '{{brand}}: your consult on {{date}} at {{time}} is cancelled. Open the app to see more.'],
        'booking.doctor_cannot_come' => ['{{brand}}: {{date}}, {{time}}-এ ডাক্তার নেই। অন্য সময় নিন।', '{{brand}}: the doctor cannot come on {{date}} at {{time}}. Choose another time in the app.'],
        'booking.reminder_day' => ['{{brand}}: আপনার পরামর্শ {{date}}, {{time}}। অ্যাপ খুলুন।', '{{brand}}: your consult is on {{date}} at {{time}}. Open the app.'],
        'booking.reminder_hour' => ['{{brand}}: আপনার পরামর্শ {{time}}-এ শুরু। অ্যাপ খুলুন।', '{{brand}}: your consult begins at {{time}}. Open the app.'],
        'booking.reminder_soon' => ['{{brand}}: {{minutes}} মিনিট পর আপনার পরামর্শ। অ্যাপ খুলুন।', '{{brand}}: your consult begins in {{minutes}} minutes. Open the app.'],
        'booking.doctor_new' => ['{{brand}}: নতুন বুকিং {{date}}, {{time}}। অ্যাপে দেখুন।', '{{brand}}: a new booking on {{date}} at {{time}}. Open the app to see it.'],
        'booking.doctor_moved' => ['{{brand}}: একটি বুকিং সরে এখন {{date}}, {{time}}। অ্যাপে দেখুন।', '{{brand}}: a booking was moved to {{date}} at {{time}}. Open the app to see it.'],
        'booking.doctor_cancelled' => ['{{brand}}: {{date}}, {{time}}-এর বুকিং বাতিল। অ্যাপে দেখুন।', '{{brand}}: the booking on {{date}} at {{time}} is cancelled. Open the app to see more.'],
        'booking.news' => ['{{brand}}: {{date}}, {{time}}-এর পরামর্শের খবর। অ্যাপ খুলুন।', '{{brand}}: there is news about your consult on {{date}} at {{time}}. Open the app.'],
        'consult.closed_for_doctor' => ['{{brand}}: আপনার পরামর্শের খবর আছে। টাকা ও নতুন বুকিং অ্যাপে দেখুন।', '{{brand}}: there is news about your consult. Open the app: it shows your money and a new booking.'],
        'doctor.last_payout_agreed' => ['{{brand}}: আপনার বাকি আয় শিগগির আপনার অ্যাকাউন্টে যাবে।', '{{brand}}: the rest of your earnings will soon be sent to your account.'],
        'doctor.last_payout_paid' => ['{{brand}}: আপনার বাকি আয় অ্যাকাউন্টে পাঠানো হয়েছে।', '{{brand}}: the rest of your earnings was sent to your account.'],
        'doctor.last_payout_failed' => ['{{brand}}: আপনার বাকি আয় পাঠানো যায়নি। অফিসে ফোন করুন।', '{{brand}}: the rest of your earnings could not be sent. Please call our office.'],
        'prescription.news' => ['{{brand}}: জরুরি খবর আছে। এখনই অ্যাপ খুলুন।', 'Important news from {{brand}}. Please open the app now.'],
        'payment.news' => ['{{brand}}: একটি পেমেন্টের খবর আছে। অ্যাপে দেখুন।', '{{brand}}: there is news about a payment. Open the app.'],
        // plan-WP-15 decision 34: to the phones that are woken. How many, and nothing of what was written.
        'staff.danger_words' => ['{{brand}}: বিপদের শব্দ আছে এমন {{count}}টি বার্তা। সাপোর্ট তালিকা খুলুন।', '{{brand}}: {{count}} messages with a danger word are waiting. Open the support list.'],
        // plan-WP-24 decision 16: to the admins and the medical lead, without a word of what happened.
        'staff.incident_waits' => ['{{brand}}: একটি ঘটনা অপেক্ষায় আছে। অফিসের পাতা খুলুন।', '{{brand}}: an incident is waiting for you. Please open the office panel.'],
        // plan-WP-22: not what was ordered.
        'order.ended' => ['{{brand}}: আপনার একটি অর্ডার হচ্ছে না। অ্যাপে দেখুন।', '{{brand}}: one of your orders will not take place. Open the app to see why.'],
        'order.priced' => ['{{brand}}: আপনার অর্ডারের দাম জানা গেছে। অ্যাপে দেখুন।', '{{brand}}: there is a price for your order. Open the app to see it.'],
        'order.waiting' => ['{{brand}}: একটি অর্ডার উত্তরের অপেক্ষায়। সাইন ইন করুন।', '{{brand}}: an order is waiting for your answer. Please sign in.'],
        'support.news' => ['{{brand}}: আমাদের একটি বার্তা আছে। অ্যাপে দেখুন।', '{{brand}}: a message from us is waiting. Open the app.'],
        // plan-WP-18 decision 36 (d): one part in either language, and no word about health.
        'vault.critical_alert.escalated' => ['{{brand}}: আপনার অ্যাকাউন্টে জরুরি বার্তা আছে। সাইন ইন করুন।', '{{brand}}: an important message is waiting in your account. Please sign in.'],
    ];

    /**
     * To whoever sent a file the scanner refused (plan-WP-25 decision 25): no fright, no name of the file, and what to do. As SECURITY.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array FILES = [
        'files.refused' => ['একটি ফাইল নেওয়া যায়নি', 'আপনার পাঠানো একটি ফাইল নিরাপত্তা পরীক্ষায় আটকে গেছে, তাই কেউ এটি খুলতে পারবেন না। আপনার অন্য সব কিছু ঠিক আছে। কাগজটির ছবি তুলুন বা আবার স্ক্যান করুন, রেকর্ডিং হলে আবার রেকর্ড করুন, তারপর নতুন ফাইলটি দিন।', 'A file could not be accepted', 'The safety check stopped a file you sent, so nobody can open it. Everything else of yours is fine. Take a photo of the paper or scan it again, or record it again if it was a recording, and add the new file.'],
        'files.unchecked' => ['একটি ফাইল পরীক্ষা করা যায়নি', 'আপনার পাঠানো একটি ফাইল আমরা শেষ পর্যন্ত পরীক্ষা করতে পারিনি, তাই কেউ এটি খুলতে পারবেন না। সাধারণত এর কারণ, ফাইলটি খুব বড়। আপনার অন্য সব কিছু ঠিক আছে। কাগজটির ছবি তুলুন বা কম মানে আবার স্ক্যান করুন, রেকর্ডিং হলে আবার রেকর্ড করুন, তারপর নতুন ফাইলটি দিন।', 'A file could not be checked', 'We could not check a file you sent to the end, so nobody can open it. Most often it is simply too large. Everything else of yours is fine. Take a photo of the paper or scan it again in a lower quality, or record it again if it was a recording, and add the new file.'],
    ];

    /**
     * To every admin, in the app and by mail (plan-WP-25; main, 31 Dec 2026): what of the backups is red and what to do. No name of a machine,
     * no folder. As SECURITY.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array BACKUPS = [
        'staff.backup_database_red' => ['ডেটাবেসের ব্যাকআপ হচ্ছে না', 'ডেটাবেসের কপি হয়নি বা শেষ হয়নি। অ্যাপ চলছে, কিছু হারায়নি; কিন্তু এখন সার্ভার নষ্ট হলে নতুন তথ্য ফেরানো যাবে না। যিনি সার্ভার দেখেন তাঁকে আজই জানান। তিনি "ব্যাকআপ" নির্দেশিকা থেকে শুরু করবেন।', 'The database is not being backed up', 'The copy of the database was not made or did not finish. The app works and nothing is lost, but if the server broke now, new data could not be brought back. Tell the person who looks after the server today. The guide "Backups" says where to begin.'],
        'staff.backup_files_red' => ['ফাইলের ব্যাকআপ হচ্ছে না', 'রোগী ও ডাক্তারদের ফাইলের কপি হয়নি, বা কোনো ফাইল পাওয়া যায়নি। যিনি সার্ভার দেখেন তাঁকে আজই জানান। তিনি "ব্যাকআপ" নির্দেশিকা থেকে শুরু করবেন।', 'The files are not being backed up', 'The copy of the files of patients and doctors was not made, or a file was not found. Tell the person who looks after the server today. The guide "Backups" says where to begin.'],
        'staff.backup_restore_red' => ['ব্যাকআপ ফিরিয়ে দেখা যায়নি', 'প্রতি সপ্তাহে একটি কপি ফিরিয়ে দেখা হয়। এবার তা হয়নি, বা কপিতে ভুল পাওয়া গেছে। এটি ঠিক না হওয়া পর্যন্ত ব্যাকআপের ওপর ভরসা করবেন না। যিনি সার্ভার দেখেন তাঁকে আজই জানান।', 'A backup could not be restored', 'Every week a copy is restored to see that it can be read. This time that did not happen, or something in it was wrong. Do not rely on the backups until it is solved. Tell the person who looks after the server today.'],
        'staff.backup_deletions_red' => ['মোছার তালিকা বাইরে যাচ্ছে না', 'যা মোছা হয়েছে তার তালিকা প্রতি ঘণ্টায় বাইরে রাখা হয়, যাতে ব্যাকআপ ফেরালে মোছা রোগী ফিরে না আসে। কয়েক ঘণ্টা ধরে তা হচ্ছে না। যিনি সার্ভার দেখেন তাঁকে আজই জানান।', 'The list of deletions is not sent out', 'What was deleted is written down outside every hour, so that a deleted patient does not come back with a restore. For some hours this has not happened. Tell the person who looks after the server today.'],
        'staff.backup_well' => ['ব্যাকআপ আবার ঠিক আছে', 'ব্যাকআপের যে সমস্যার কথা জানানো হয়েছিল তা আর নেই। আপনার কিছু করতে হবে না।', 'The backups are well again', 'The problem with the backups that we told you about is over. There is nothing for you to do.'],
    ];

    /**
     * plan-WP-26 part 26g: a service has stopped, and it is over again. To every admin in the app and by mail; for the call server and the
     * website the same by SMS to the alarm phones (WATCH_SMS). The words for a dead database lie in lang/json/admin_system: these are
     * then out of reach. As SECURITY.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array WATCH = [
        'staff.service_red' => ['একটি সার্ভিস ঠিকমতো চলছে না', '{{service}}: {{time}} থেকে সমস্যা। সার্ভার যিনি দেখেন তাঁকে জানান। "সিস্টেম" পাতায় দেখুন কী হয়েছে, আর আপনি দেখেছেন তা সেখানে জানান।', 'A service is not working', '{{service}}: in trouble since {{time}}. Tell the person who looks after the server. The page "System" shows what is wrong; say there that you have seen it.'],
        'staff.service_well' => ['সার্ভিস আবার ঠিক আছে', '{{service}}: {{time}} থেকে যে সমস্যা ছিল তা শেষ। আপনার কিছু করতে হবে না।', 'The service works again', '{{service}}: the trouble that began at {{time}} is over. There is nothing for you to do.'],
    ];

    /** @var array<string, array{0: string, 1: string}> */
    public const array WATCH_SMS = [
        'staff.service_red' => ['{{brand}}: {{service}} {{time}} থেকে বন্ধ। সার্ভার যিনি দেখেন তাঁকে এখনই ফোন করুন।', '{{brand}}: {{service}} has been down since {{time}}. Call the person who looks after the server now.'],
        'staff.service_well' => ['{{brand}}: {{service}} আবার চলছে।', '{{brand}}: {{service}} works again.'],
    ];

    /**
     * To the staff who read the message log (plan-WP-15 decision 6), in the app and by mail. {{pot}} is the name that the setting
     * `sms.daily_parts` gives it. As SECURITY.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array SMS_POTS = [
        'staff.sms_pot_nearly_full' => ['আজকের এসএমএস প্রায় শেষ', '"{{pot}}" ভাগের আজকের এসএমএসের ৮০ শতাংশ খরচ হয়ে গেছে। মেসেজ লগ দেখুন; দরকার হলে সেটিংস থেকে সীমা বাড়ান।', 'The SMS of today are nearly used up', '80 percent of the SMS of today in the part "{{pot}}" are used. Look at the message log, and raise the limit in the settings if it is needed.'],
        'staff.sms_pot_full' => ['আজকের এসএমএস শেষ', '"{{pot}}" ভাগের আজকের সীমা পার হয়েছে। এই ভাগের এসএমএস আর যাচ্ছে না বা শিগগির থামবে। এখনই মেসেজ লগ দেখুন।', 'The SMS of today are used up', 'The limit of today in the part "{{pot}}" is reached. SMS of this part do not go out any more, or soon will not. Look at the message log now.'],
    ];

    /**
     * plan-WP-15, 15b. To a person: that we answered, never what about; the SMS is `support.news`.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array SUPPORT = [
        'support.answered' => ['সাপোর্ট থেকে উত্তর এসেছে', 'আপনার বার্তার উত্তর দেওয়া হয়েছে। সাপোর্ট পাতায় দেখুন।', 'Support has answered', 'Your message was answered. Read it on the support page.'],
        'complaint.answered' => ['আপনার অভিযোগ নিয়ে খবর আছে', 'আমরা আপনাকে লিখেছি। অভিযোগের পাতায় পড়ুন।', 'News about your complaint', 'We have written to you. Read it on the page of your complaint.'],
        'doctor.question_waiting' => ['আপনার কাছে একটি প্রশ্ন আছে', 'আমাদের দল আপনার কাজ নিয়ে কিছু জানতে চায়। তারিখের মধ্যে উত্তর দিন।', 'A question waits for you', 'Our team asks you something about your work. Please answer before the date.'],
    ];

    /**
     * plan-WP-15 decisions 23 and 34, to the admins, in the app and by mail: a task that cannot wait, no name and no words. As SECURITY.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array SUPPORT_DESK = [
        'staff.danger_words' => ['বিপদের শব্দ আছে এমন বার্তা', '{{count}}টি বার্তায় বিপদের শব্দ আছে, কেউ এখনো দেখেননি। সাপোর্ট তালিকা খুলুন।', 'Messages with a danger word', '{{count}} messages hold a danger word and nobody has looked yet. Open the support list.'],
        'staff.task_late' => ['একটি জরুরি কাজ দেরি হচ্ছে', 'সাপোর্টের একটি জরুরি কাজের সময় পার হয়েছে, কেউ শেষ করেননি। এখনই কাজের তালিকা দেখুন।', 'An urgent task is late', 'The time of an urgent support task is over and nobody has finished it. Look at the task list now.'],
        'staff.task_unreachable' => ['একজনকে তিনবারেও পাওয়া যায়নি', 'সাপোর্ট তিনবার ফোন করেও পায়নি। কী করতে হবে তা ঠিক করুন।', 'Somebody was not reached three times', 'Support called three times and reached nobody. Decide what happens now.'],
    ];

    /**
     * plan-WP-15 decisions 27 and 30, to our people, in-app only: that something waits, never a topic, a word or a name.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array COMPLAINTS = [
        'staff.complaint_waiting' => ['একটি অভিযোগ অপেক্ষায় আছে', 'কেউ এখনো নেননি। খুলে দেখুন ও নিন।', 'A complaint waits', 'Nobody has taken it yet. Open it and take it.'],
        'staff.complaint_news' => ['একটি অভিযোগে নতুন কিছু এসেছে', 'আপনার নেওয়া একটি অভিযোগে নতুন লেখা আছে।', 'News in a complaint', 'Something new stands in a complaint you handle.'],
        'staff.complaint_due_soon' => ['একটি অভিযোগের উত্তর কাল পর্যন্ত', 'এক দিনের মধ্যে উত্তর দিতে হবে।', 'A complaint is due tomorrow', 'It needs our answer within one day.'],
        'staff.complaint_late' => ['একটি অভিযোগের উত্তর দেরি হচ্ছে', 'উত্তরের তারিখ পার হয়েছে, কেউ উত্তর দেননি। আজই দেখুন।', 'A complaint is late', 'The date of our answer is over and nobody has answered. Look at it today.'],
        'staff.complaint_escalated' => ['একটি অভিযোগ ঘটনা হিসেবে দেওয়া হয়েছে', 'খুলে দেখুন কী ঘটেছে।', 'A complaint became an incident', 'Open it and read what happened.'],
        // Decision 32: the contact page, to the admins.
        'staff.contact_spam' => ['যোগাযোগ পাতার একটি অভিযোগ স্প্যাম ধরা হয়েছে', 'একজন অ্যাডমিন এটি স্প্যাম বলে শেষ করেছেন। আপনিও একবার দেখুন।', 'A complaint of the contact page was called spam', 'An admin ended it as spam. Have a look at it too.'],
        'staff.contact_late' => ['যোগাযোগ পাতার একটি বার্তার উত্তর দেরি হচ্ছে', 'এক দিন পার হয়েছে, কেউ উত্তর দেননি। আজই দেখুন।', 'A message of the contact page is late', 'A day is over and nobody has answered. Look at it today.'],
    ];

    /**
     * plan-WP-15 decisions 35 and 36, in-app only: "how was it?" to whoever may answer, and what waits too long to the admins. No name.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array REVIEWS = [
        'review.ask' => ['আপনার পরামর্শ কেমন হলো?', 'চাইলে তারা দিন ও দু কথা লিখুন। এক মিনিটের কম লাগবে।', 'How was your consult?', 'If you like, give stars and write a few words. It takes less than a minute.'],
        'staff.reviews_late' => ['রিভিউ অপেক্ষায় পড়ে আছে', '{{count}}টি রিভিউ সাত দিনের বেশি সময় ধরে অপেক্ষায় আছে। তালিকাটি দেখুন।', 'Reviews wait too long', '{{count}} reviews have waited for more than seven days. Look at the list.'],
    ];

    /**
     * plan-WP-19 decisions 22 and 23, in-app only: a record was opened in an emergency, to the admins and the medical leads, and to the
     * patient's side when the window is over. No name, no reason and no health word.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array EMERGENCY = [
        'staff.emergency_access' => ['জরুরি প্রবেশে একটি রেকর্ড খোলা হয়েছে', 'ডিউটির একজন ডাক্তার এটি খুলেছেন। কারণটি পড়ুন, আর ঠিক ছিল কি না লিখুন।', 'A record was opened in an emergency', 'A doctor on duty opened it. Read the reason and write whether it was right.'],
        // plan-WP-24 decision 16: that one waits, and nothing of it.
        'staff.incident_waits' => ['একটি গুরুতর ঘটনা অপেক্ষায় আছে', 'কাউকে এটি দেখতে হবে। ঘটনাটি এখনই খুলুন।', 'A severe incident is waiting', 'Somebody has to look into it. Open it now.'],
        'staff.emergency_access_late' => ['জরুরি প্রবেশ দেখা বাকি আছে', '{{count}}টি জরুরি প্রবেশ সময়মতো দেখা হয়নি। আজই দেখুন।', 'Emergency accesses wait too long', '{{count}} emergency accesses were not looked at in time. Look at them today.'],
        'record.emergency_opened' => ['জরুরি প্রয়োজনে একটি রেকর্ড খোলা হয়েছিল', 'ডিউটির একজন ডাক্তার {{date}} তারিখ {{time}}টায় রেকর্ডটি দেখেছেন। কে কী দেখেছেন, তা "কে দেখেছেন" পাতায় আছে।', 'A record was opened in an emergency', 'A doctor on duty looked at it on {{date}} at {{time}}. The page "who saw my data" says who and what.'],
    ];

    /**
     * plan-WP-23 decision 28: the health videos, in-app only, general words. No title, no reason and no note.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array VIDEOS = [
        'doctor.video_ready' => ['আপনার ভিডিও তৈরি', 'ভিডিওটি একবার দেখুন, তারপর অনুমোদনের জন্য পাঠিয়ে দিন।', 'Your video is ready', 'Watch it once, then send it for approval.'],
        'doctor.video_failed' => ['একটি ভিডিও প্রস্তুত করা যায়নি', 'কারণ ও কী করতে হবে তা "আমার ভিডিও" পাতায় আছে।', 'A film could not be prepared', 'The reason and what to do are on the page My videos.'],
        'doctor.video_approved' => ['আপনার ভিডিও অনুমোদিত হয়েছে', 'রোগীরা এখন ভিডিওটি দেখতে পারেন।', 'Your video is approved', 'Patients can see it now.'],
        'doctor.video_sent_back' => ['একটি ভিডিও ফেরত এসেছে', 'কী ঠিক করতে হবে তা "আমার ভিডিও" পাতায় লেখা আছে।', 'A video was sent back', 'What to put right is written on the page My videos.'],
        'doctor.video_taken_off' => ['আপনার একটি ভিডিও সরানো হয়েছে', 'রোগীরা এটি আর দেখতে পারেন না। কারণ "আমার ভিডিও" পাতায় আছে।', 'A video of yours was taken off', 'Patients no longer see it. The reason is on the page My videos.'],
        'staff.video_waiting' => ['একটি ভিডিও অনুমোদনের অপেক্ষায়', 'একজন ডাক্তার একটি স্বাস্থ্য ভিডিও পাঠিয়েছেন। দেখে সিদ্ধান্ত দিন।', 'A video waits for approval', 'A doctor has sent a health video. Watch it and decide.'],
        'staff.video_reported' => ['একটি ভিডিও নিয়ে রিপোর্ট এসেছে', 'একটি স্বাস্থ্য ভিডিও নিয়ে জরুরি রিপোর্ট আছে। আজই দেখুন।', 'A video was reported', 'There is an urgent report about a health video. Look at it today.'],
    ];

    /**
     * plan-WP-13 decision 49, in-app only. No sum, no doctor, no speciality and no health word: whoever holds the phone may read it.
     * MoneyNotices sends them to the payer, to finance and to a doctor.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array MONEY = [
        'money.paid' => ['পেমেন্ট হয়ে গেছে', 'আপনার পেমেন্ট পেয়েছি। বিস্তারিত দেখতে পেমেন্টটি খুলুন।', 'Payment received', 'We have your payment. Open it to see the details.'],
        'money.checking' => ['আমরা একটি পেমেন্ট যাচাই করছি', 'আপনার একটি পেমেন্ট আমাদের একজন কর্মী দেখছেন। আবার টাকা দেবেন না, শেষ হলে আমরা জানাব।', 'We are checking a payment', 'One of our staff is looking at your payment. Do not pay again: we tell you when it is done.'],
        'money.wrong_sum' => ['একটি পেমেন্টের টাকা মেলেনি', 'ব্যাংক যে টাকার কথা জানিয়েছে, তা আপনার পেমেন্টের সঙ্গে মেলে না। এই টাকা নিজে থেকেই আপনার কাছে ফেরত যাবে। এখনো পেমেন্ট না হয়ে থাকলে আর আপনার সময়টি রাখা থাকলে আবার টাকা দিতে পারেন।', 'The sum of a payment did not match', 'The sum the bank reports does not match your payment. That money goes back to you by itself. If it is not paid yet and your time is still kept, you may pay again.'],
        'money.refund_on_its_way' => ['টাকা ফেরত আসছে', 'আপনার টাকা ফেরত দেওয়ার সিদ্ধান্ত হয়েছে, টাকা রওনা হচ্ছে। কত এবং কোথায়, তা পেমেন্টটি খুলে দেখুন।', 'Money is coming back', 'A refund was decided and is on its way. Open the payment to see how much and where to.'],
        'money.refund_arrived' => ['টাকা ফেরত দেওয়া হয়েছে', 'ব্যাংক জানিয়েছে, আপনার টাকা ফেরত পাঠানো হয়েছে। হিসাবে দেখাতে কয়েক দিন লাগতে পারে।', 'Money was sent back', 'The bank says your refund was sent. It can take some days until your account shows it.'],
        'money.refund_in_wallet' => ['টাকা আপনার ওয়ালেটে এসেছে', 'ফেরতের টাকা এখন আপনার দরদী ওয়ালেটে আছে।', 'Money is in your wallet', 'Your refund is in your Dorodi wallet now.'],
        'money.refund_delayed' => ['টাকা ফেরত দিতে দেরি হচ্ছে', 'ব্যাংক এখনো টাকা ফেরত নেয়নি। আমরা কাজটি করছি, আপনাকে কিছু করতে হবে না।', 'A refund takes longer', 'The bank has not taken your refund yet. We are on it, there is nothing you need to do.'],
        'money.request_answered' => ['আপনার অনুরোধের উত্তর এসেছে', 'টাকা ফেরতের অনুরোধের উত্তর দেওয়া হয়েছে। পেমেন্টটি খুলে দেখুন।', 'Your request was answered', 'There is an answer to your refund request. Open the payment to read it.'],
        'money.receipt_ready' => ['রসিদ তৈরি', 'আপনার পেমেন্টের রসিদ তৈরি হয়েছে। পেমেন্টটি খুলে নামিয়ে নিন।', 'Your receipt is ready', 'The receipt of your payment is ready. Open the payment to download it.'],
        'money.wallet_payout_sent' => ['ওয়ালেটের টাকা রওনা হয়েছে', 'যে কার্ড বা বিকাশ থেকে টাকা এসেছিল, সেখানেই ফেরত যাচ্ছে। পৌঁছাতে কয়েক দিন লাগতে পারে।', 'Wallet money is on its way', 'It goes back to the card or bKash number it came from. This can take some days.'],
        'money.wallet_payout_paid' => ['ওয়ালেটের টাকা পাঠানো হয়েছে', 'আপনার চাওয়া টাকা পাঠানো হয়েছে। হিসাবে দেখাতে কয়েক দিন লাগতে পারে।', 'Wallet money was sent', 'The money you asked for was sent. It can take some days until your account shows it.'],
        'money.wallet_payout_refused' => ['টাকা তোলার অনুরোধ মানা যায়নি', 'টাকা আপনার ওয়ালেটেই আছে। কারণ জানতে সহায়তায় কথা বলুন।', 'Your request for wallet money was not accepted', 'The money is still in your wallet. Ask our support for the reason.'],
        'money.wallet_payout_back' => ['টাকা আবার আপনার ওয়ালেটে', 'পাঠানো টাকা পৌঁছায়নি, তাই আবার আপনার ওয়ালেটে রাখা হয়েছে। চাইলে অন্য হিসাব দিন।', 'The money is in your wallet again', 'The money we sent did not arrive, so it is in your wallet again. You can give another account.'],
        'money.wallet_changed' => ['আপনার ওয়ালেট বদলেছে', 'আমাদের একজন কর্মী আপনার ওয়ালেটের হিসাব বদলেছেন। ওয়ালেট খুলে দেখুন।', 'Your wallet has changed', 'One of our staff changed the balance of your wallet. Open the wallet to see it.'],
        'money.due_added' => ['কিছু টাকা বাকি আছে', 'একটি পার্থক্য পরে দেওয়ার জন্য রাখা হয়েছে। ওয়ালেট খুলে দেখুন বা দিয়ে দিন।', 'An amount is still to pay', 'A difference was kept to be paid later. Open your wallet to see it or to pay it.'],
        'money.due_paid' => ['বাকি টাকা দেওয়া হয়েছে', 'পরিবারের একজন আপনার বাকি টাকা দিয়ে দিয়েছেন। আপনার আর কিছু করতে হবে না।', 'An open amount was paid', 'Somebody of your family paid the amount you still owed. There is nothing left to do.'],
        'money.due_waived' => ['বাকি টাকা মাফ করা হয়েছে', 'যে টাকা বাকি ছিল, তা আর দিতে হবে না।', 'An open amount was let go', 'You do not have to pay the amount that was still open.'],
        'money.finance_held' => ['একটি পেমেন্ট আটকে আছে', 'একটি পেমেন্ট আপনার সিদ্ধান্তের অপেক্ষায় আছে। টাকার পাতায় দেখুন।', 'A payment is held', 'A payment waits for your decision. See the money pages.'],
        'money.finance_difference' => ['হিসাবে একটি গরমিল', 'আমাদের হিসাব আর ব্যাংকের হিসাব মিলছে না। টাকার পাতায় দেখুন।', 'A difference in the books', 'Our books and those of the bank do not agree. See the money pages.'],
        'money.finance_request' => ['একটি অনুরোধ অপেক্ষায়', 'টাকার একটি বিষয়ে আপনার উত্তর দরকার। টাকার পাতায় দেখুন।', 'A request is waiting', 'A request about money needs an answer. See the money pages.'],
        'perks.tokens_arrived' => ['আপনার টোকেন এসেছে', 'আপনার হিসাবে নতুন টোকেন যোগ হয়েছে।', 'Your tokens have arrived', 'New tokens were added to your account.'],
        'doctor.earnings_ready' => ['আয়ের টাকা তোলা যাবে', 'আপনার আয়ের কিছু টাকা এখন তোলা যাবে। "আমার আয়" পাতায় দেখুন।', 'Earnings are ready', 'Some of your earnings can be withdrawn now. See the page My earnings.'],
        'doctor.withdrawal_approved' => ['টাকা তোলার অনুরোধ অনুমোদিত', 'টাকা পাঠানোর প্রস্তুতি চলছে। পাঠানো হলে আমরা জানাব।', 'Your withdrawal is approved', 'We are getting the transfer ready and tell you when it is sent.'],
        'doctor.withdrawal_refused' => ['টাকা তোলার অনুরোধ ফেরত এসেছে', 'কারণ "আমার আয়" পাতায় লেখা আছে। টাকা আপনার হিসাবেই আছে।', 'Your withdrawal was sent back', 'The reason is on the page My earnings. The money is still yours.'],
        'doctor.withdrawal_paid' => ['আপনার টাকা পাঠানো হয়েছে', 'তোলা টাকা আপনার অ্যাকাউন্টে পাঠানো হয়েছে। ব্যাংকে দেখাতে এক-দুই দিন লাগতে পারে।', 'Your money was sent', 'Your withdrawal was sent to your account. It can take a day or two until the bank shows it.'],
        'doctor.withdrawal_failed' => ['টাকা পৌঁছায়নি', 'ব্যাংক টাকা দিতে পারেনি, তাই টাকা আবার তোলা যাবে। আগে আপনার অ্যাকাউন্টের তথ্য দেখে নিন।', 'The money did not arrive', 'The bank could not pay it, so you can withdraw it again. Check your account details first.'],
        'doctor.last_payout_agreed' => ['আপনার বাকি আয় পাঠানো হচ্ছে', 'আপনার বাকি আয় আপনার দেওয়া অ্যাকাউন্টে পাঠানোর প্রস্তুতি চলছে। পাঠানো হলে আমরা জানাব।', 'The rest of your earnings is on its way', 'We are sending the rest of your earnings to the account you gave us, and tell you when it is sent.'],
        'doctor.last_payout_paid' => ['আপনার বাকি আয় পাঠানো হয়েছে', 'টাকা আপনার অ্যাকাউন্টে পাঠানো হয়েছে। ব্যাংকে দেখাতে এক-দুই দিন লাগতে পারে।', 'The rest of your earnings was sent', 'The money was sent to your account. It can take a day or two until the bank shows it.'],
        'doctor.last_payout_failed' => ['আপনার বাকি আয় পৌঁছায়নি', 'টাকা আপনার অ্যাকাউন্টে পাঠানো যায়নি। টাকা আপনারই আছে। আমাদের অফিসে ফোন করুন।', 'The rest of your earnings did not arrive', 'The money could not be sent to your account. It is still yours. Please call our office.'],
        'money.finance_refund_stuck' => ['একটি ফেরত আটকে আছে', 'ব্যাংক একটি টাকা ফেরত নিচ্ছে না। টাকার পাতায় দেখুন।', 'A refund is stuck', 'The bank does not take a refund. See the money pages.'],
        'money.finance_batch_due' => ['আজ টাকা পাঠানোর দিন', 'অনুমোদিত অনুরোধগুলো এখনো কোনো তালিকায় নেই। টাকার পাতায় তালিকা বানান।', 'A payout batch is due today', 'Requests that were agreed to stand in no batch yet. Make one on the money pages.'],
    ];

    /**
     * plan-WP-20 decision 10, in-app only, to whoever may change the switches of the AI (BudgetNotice).
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const array AI = [
        'staff.ai_budget_reached' => ['AI-এর আজকের টাকা শেষ', 'আজকের সীমা পূর্ণ হয়েছে, তাই AI আজ আর নতুন কাজ নেবে না। বাকি সব আগের মতো চলছে। AI পাতায় দেখুন।', 'The AI has used its money for today', 'The limit of today is reached, so the AI takes no new work today. Everything else goes on as before. See the AI page.'],
    ];

    /**
     * The text messages of the staff pages (plan-WP-09 decisions 36 and 54), key => [bn body, en body]. Sent by
     * StaffTexts through the SmsSender to a staff number: the invite, and after a phone change one to the old number and
     * one to the new. Brand first; no code, PIN or phone number; {{hours}} is the 24 hour sign-in window, {{link}} the
     * admin sign-in address.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array STAFF_SMS = [
        'staff.invite' => [
            'দরদী: আপনাকে কর্মী হিসেবে আমন্ত্রণ জানানো হয়েছে। {{hours}} ঘণ্টার মধ্যে এই নম্বর দিয়ে {{link}} এ সাইন ইন করে নিজের পিন সেট করুন।',
            'Dorodi: you are invited as staff. Sign in within {{hours}} hours at {{link}} with this number and set your own PIN.',
        ],
        'staff.phone_changed_old' => [
            'দরদী: আপনার কর্মী অ্যাকাউন্ট আর এই নম্বর ব্যবহার করছে না। আপনি না চাইলে এখনই একজন অ্যাডমিনকে জানান।',
            'Dorodi: your staff account no longer uses this number. If you did not ask for this, tell an admin now.',
        ],
        'staff.phone_changed_new' => [
            'দরদী: আপনার কর্মী অ্যাকাউন্ট এখন এই নম্বর ব্যবহার করছে। {{hours}} ঘণ্টার মধ্যে {{link}} এ সাইন ইন করে নতুন পিন সেট করুন।',
            'Dorodi: your staff account now uses this number. Sign in within {{hours}} hours at {{link}} and set a new PIN.',
        ],
    ];

    /**
     * The staff texts that also go by email (plan-WP-09 decision 36: "if an email was given, the same through the
     * Notifier's mail log"; verifier round 1, R1-L1), key => [bn title, en title]. The body is the SMS body of
     * STAFF_SMS word for word; the Notifier sends an email row and keeps an in_app row (every Notifier key has one).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array STAFF_MAIL = [
        'staff.invite' => ['দরদী স্টাফ আমন্ত্রণ', 'Dorodi staff invitation'],
    ];

    /**
     * The notices spec/03 also sends by SMS (5.2: the PIN lock "told by SMS log"; 6.2: a new sign-in "push + SMS log";
     * 6.4: the new number after a phone move),
     * key => [bn body, en body]; plan-WP-07 B-V5. Sent by SecurityNotices through the SmsSender. Plain words with the
     * brand first; no code, PIN, ticket, phone number or device name (a device name is typed by whoever signs in, so
     * it never goes into a text message to the owner).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array SECURITY_SMS = [
        'security.pin_locked' => [
            'দরদী: অনেকবার ভুল চেষ্টার কারণে আপনার অ্যাকাউন্টে {{m}} মিনিট সাইন-ইন বন্ধ থাকবে। আপনি না হলে সাপোর্টে যোগাযোগ করুন।',
            'Dorodi: too many wrong tries, so sign-in to your account is paused for {{m}} minutes. If this was not you, contact support.',
        ],
        'security.new_sign_in' => [
            'দরদী: একটি নতুন ডিভাইসে আপনার অ্যাকাউন্টে সাইন ইন হয়েছে। আপনি না হলে অ্যাপের ডিভাইস তালিকা থেকে সেটি সাইন আউট করুন।',
            'Dorodi: your account was signed in on a new device. If this was not you, sign it out from the device list in the app.',
        ],
        // spec/03 6.4, decision 38 "notices to both numbers": the NEW number of a finished phone move (the old one gets
        // `security.phone_change_not_me` with the freeze link). No link, no number.
        'security.phone_changed' => [
            'দরদী: আপনার অ্যাকাউন্ট এখন এই নম্বর ব্যবহার করছে। অন্য সব ডিভাইস সাইন আউট করা হয়েছে। আপনি না করলে সাপোর্টে যোগাযোগ করুন।',
            'Dorodi: your account now uses this number. Every other device was signed out. If this was not you, contact support.',
        ],
        // plan-WP-13 decision 39: where the earnings of a doctor go. No number, no name of a bank.
        'security.payout_account_changed' => [
            'দরদী: আপনার আয়ের টাকা নেওয়ার অ্যাকাউন্ট বদলানো হয়েছে। আপনি না বদলালে এখনই সাপোর্টে যোগাযোগ করুন।',
            'Dorodi: the account your earnings go to was changed. If you did not change it, contact support now.',
        ],
        // plan-WP-13 decision 29: money of the wallet was asked for to an account. No sum and no end of the account: families share a phone.
        'security.wallet_payout_asked' => [
            'দরদী: আপনার ওয়ালেট থেকে একটি ব্যাংক হিসাবে টাকা চাওয়া হয়েছে। আপনি না চেয়ে থাকলে এখনই সাইন ইন করে ওয়ালেটে গিয়ে তা থামান।',
            'Dorodi: money from your wallet was asked for to a bank account. If this was not you, sign in now and stop it in your wallet.',
        ],
        // plan-WP-11 decision 50: an admin reset the PIN of a doctor. No name, no reason, no link.
        'security.own_second_step_reset' => [
            'দরদী: একজন অ্যাডমিন আপনার পিন রিসেট করেছেন। {{hours}} ঘণ্টার মধ্যে সাইন ইন করে নতুন পিন দিন। আপনি এটি চেয়ে না থাকলে এখনই সাপোর্টে যোগাযোগ করুন।',
            'Dorodi: an admin reset your PIN. Sign in within {{hours}} hours and set a new one. If you did not ask for this, contact support now.',
        ],
    ];

    public function run(): void
    {
        $rows = array_map(fn (array $row): array => $row + [
            'key' => self::KEY,
            'channel' => 'in_app',
            'version' => 1,
            'status' => 'published',
            'edited_by' => NotificationTemplate::SEEDED_BY,
            'created_at' => DB::raw('now()'),
            'updated_at' => DB::raw('now()'),
        ], [
            ['locale' => 'bn', 'title' => 'পরীক্ষার বার্তা', 'body' => '{{name}}, এটি একটি পরীক্ষার বার্তা।'],
            ['locale' => 'en', 'title' => 'Test message', 'body' => '{{name}}, this is a test message.'],
        ]);

        DB::table('notification_templates')->insertOrIgnore($rows);

        // plan-WP-07 decision 39: the security notices (group C seeds them; SecurityNotices skips a missing one). Plain
        // words, no code, PIN or full phone number in any of them. `security.phone_change_not_me` is the SMS to the OLD
        // number after a phone move, with the single-use freeze link (R12); it also has an in_app row like every key.
        // SECURITY_SMS adds the sms rows of the notices spec/03 sends by SMS (B-V5).
        $security = [];
        foreach ([...self::SECURITY, ...self::DOCTORS, ...self::DOCTOR_REVIEW, ...self::FEES, ...self::ROSTER, ...self::SWAPS, ...self::BOOKINGS, ...self::QUEUE, ...self::REFERRALS, ...self::REMINDERS, ...self::CALLS, ...self::CONSULTS, ...self::PRESCRIPTIONS, ...self::SMS_POTS, ...self::BACKUPS, ...self::WATCH, ...self::FILES, ...self::SUPPORT, ...self::SUPPORT_DESK, ...self::COMPLAINTS, ...self::REVIEWS, ...self::EMERGENCY, ...self::VIDEOS, ...self::ACCOUNTS, ...self::VAULT, ...self::MONEY, ...self::ORDERS, ...self::AI] as $key => [$bnTitle, $bnBody, $enTitle, $enBody]) {
            foreach ([['bn', $bnTitle, $bnBody], ['en', $enTitle, $enBody]] as [$locale, $title, $body]) {
                $security[] = ['key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'title' => $title, 'body' => $body];
                if ($key === 'security.phone_change_not_me') {
                    $security[] = ['key' => $key, 'channel' => 'sms', 'locale' => $locale, 'title' => null, 'body' => $body];
                }
            }
        }
        foreach ([...self::SECURITY_SMS, ...self::STAFF_SMS, ...self::ACCOUNTS_SMS, ...self::NOTICE_SMS, ...self::WATCH_SMS] as $key => [$bnBody, $enBody]) {
            foreach (['bn' => $bnBody, 'en' => $enBody] as $locale => $body) {
                $security[] = ['key' => $key, 'channel' => 'sms', 'locale' => $locale, 'title' => null, 'body' => $body];
            }
        }
        foreach ([...self::DOCTOR_BOOKING_MAIL, ...self::SMS_POTS, ...self::BACKUPS, ...self::WATCH, ...self::SUPPORT_DESK] as $key => [$bnTitle, $bnBody, $enTitle, $enBody]) {
            $security[] = ['key' => $key, 'channel' => 'email', 'locale' => 'bn', 'title' => $bnTitle, 'body' => $bnBody];
            $security[] = ['key' => $key, 'channel' => 'email', 'locale' => 'en', 'title' => $enTitle, 'body' => $enBody];
        }
        // STAFF_MAIL: the same words by email (and the in_app row the Notifier needs), R1-L1.
        foreach (self::STAFF_MAIL as $key => [$bnTitle, $enTitle]) {
            [$bnBody, $enBody] = self::STAFF_SMS[$key];
            foreach ([['bn', $bnTitle, $bnBody], ['en', $enTitle, $enBody]] as [$locale, $title, $body]) {
                foreach (['in_app', 'email'] as $channel) {
                    $security[] = ['key' => $key, 'channel' => $channel, 'locale' => $locale, 'title' => $title, 'body' => $body];
                }
            }
        }
        DB::table('notification_templates')->insertOrIgnore(array_map(fn (array $row): array => $row + [
            'version' => 1,
            'status' => 'published',
            'edited_by' => NotificationTemplate::SEEDED_BY,
            'created_at' => DB::raw('now()'),
            'updated_at' => DB::raw('now()'),
        ], $security));
        $this->replaceOldTexts();
    }

    /**
     * plan-WP-15 decision 5: no text holds our name as letters, so a new name is in every message at once; and decision 16: no title
     * names a person; and the words of NEW_BODIES. Where our own first version still stands with one of them, the new words become the
     * next free version: somebody may have a draft with a newer number already, and it stays as it is. A text that somebody has changed
     * since is left alone.
     */
    private function replaceOldTexts(): void
    {
        $old = DB::table('notification_templates')->where('version', 1)->where('status', 'published')->where('edited_by', NotificationTemplate::SEEDED_BY)
            ->where(fn ($q) => $q->where('body', '~', implode('|', self::OUR_NAME))->orWhere('title', '~', implode('|', self::OUR_NAME))
                ->orWhere(fn ($title) => $title->where('channel', 'in_app')->whereIn('key', [...array_keys(self::TITLES_WITHOUT_A_NAME), ...array_keys(self::NEW_BODIES)])))->get();
        foreach ($old as $row) {
            DB::transaction(function () use ($row): void {
                // Somebody else may have published a newer text since the list was read: then there is nothing left to do.
                if (DB::table('notification_templates')->where('id', $row->id)->where('status', 'published')->update(['status' => 'retired', 'updated_at' => DB::raw('now()')]) === 0) {
                    return;
                }
                $text = ['key' => $row->key, 'channel' => $row->channel, 'locale' => $row->locale];
                // A plain insert: when it is refused, the change above is undone with it and the old text stays published.
                DB::table('notification_templates')->insert([
                    ...$text, 'version' => (int) DB::table('notification_templates')->where($text)->max('version') + 1, 'status' => 'published',
                    'title' => ($row->channel === 'in_app' ? self::TITLES_WITHOUT_A_NAME[$row->key][$row->locale] ?? null : null) ?? ($row->title === null ? null : str_replace(self::OUR_NAME, '{{brand}}', $row->title)),
                    'body' => ($row->channel === 'in_app' ? self::NEW_BODIES[$row->key][$row->locale] ?? null : null) ?? str_replace(self::OUR_NAME, '{{brand}}', $row->body),
                    'edited_by' => NotificationTemplate::SEEDED_BY, 'created_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()'),
                ]);
            });
        }
    }
}
