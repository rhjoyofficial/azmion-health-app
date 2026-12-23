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
        'security.account_locked' => ['অ্যাকাউন্ট বন্ধ করা হয়েছে', 'আপনার অ্যাকাউন্ট বন্ধ করা হয়েছে। সাহায্যের জন্য সাপোর্টে যোগাযোগ করুন।', 'Account locked', 'Your account was locked. Contact support for help.'],
        // B-N9: to the admins that are left, when an account was frozen from the owner's "this was not me" link.
        'security.account_frozen_by_link' => ['মালিকের লিংক থেকে অ্যাকাউন্ট বন্ধ', 'ফোন নম্বর বদলের পর মালিক "এটা আমি করিনি" লিংক থেকে একটি অ্যাকাউন্ট বন্ধ করেছেন। অডিট লগের সাপোর্ট কাজটি দেখুন।', 'Account frozen from the owner link', 'After a phone number change the owner froze an account from the "this was not me" link. See the support task in the audit log.'],
        'security.recovery_code_used' => ['রিকভারি কোড ব্যবহার হয়েছে', 'একটি রিকভারি কোড দিয়ে সাইন ইন হয়েছে। আপনার অথেনটিকেটর আবার সেট করুন।', 'Recovery code used', 'A recovery code was used to sign in. Set up your authenticator again.'],
        'security.second_step_reset' => ['দ্বিতীয় ধাপ রিসেট', 'একজন অ্যাডমিন একটি অ্যাকাউন্টের দ্বিতীয় ধাপ রিসেট করেছেন।', 'Second step reset', 'An admin reset the second step of an account.'],
        'security.enrol_window_used' => ['প্রথম দ্বিতীয় ধাপ সেট হয়েছে', 'অ্যাডমিনের খোলা সময়ের মধ্যে একটি কর্মী বা ডাক্তার অ্যাকাউন্ট তার প্রথম দ্বিতীয় ধাপ সেট করেছে।', 'First second step set', 'A staff or doctor account set its first second step inside the window an admin opened.'],
        // plan-WP-09 group B: to every admin after a change of the role editor or the staff pages (decisions 33 to 37, 54).
        'security.staff_invited' => ['নতুন কর্মী আমন্ত্রিত', 'একজন অ্যাডমিন একজন নতুন কর্মীকে আমন্ত্রণ জানিয়েছেন। কর্মী তালিকায় দেখুন।', 'New staff invited', 'An admin invited a new staff member. See the staff list.'],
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
    ];

    /** plan-WP-11 decision 51: in-app only, general words. @var array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public const array DOCTORS = [
        'doctor.application_received' => ['আপনার আবেদন জমা হয়েছে', 'একজন যাচাইকারী আপনার আবেদন দেখবেন। উত্তর এলে আপনি বার্তা পাবেন।', 'Your application was sent', 'A reviewer will check your application. You get a message when there is an answer.'],
        'staff.doctor_application_waiting' => ['ডাক্তারের আবেদন যাচাইয়ের অপেক্ষায়', 'একজন ডাক্তারের আবেদন, নথি বা প্রোফাইল পরিবর্তন যাচাইয়ের অপেক্ষায় আছে।', 'A doctor waits for review', 'An application, a document or a profile change of a doctor waits for review.'],
        'doctor.schedule_changed_by_staff' => ['আপনার সময়সূচি বদলানো হয়েছে', 'দরদীর একজন কর্মী আপনার সময়সূচি বদলেছেন। নতুন সময়সূচি দেখে নিন।', 'Your schedule was changed', 'Dorodi staff changed your schedule. Please check the new one.'],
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
     * The duty roster (plan-WP-11 decision 52, group E1), to the doctor concerned. {{date}}, {{from}} and {{to}} are Dhaka
     * time; a doctor taken off a shift gets the notice of a cancelled one.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}> as SECURITY
     */
    public const array ROSTER = [
        'doctor.shift_published' => ['নতুন ডিউটি', '{{date}} তারিখে {{from}} থেকে {{to}} আপনার ডিউটি আছে। "আমার শিফট" পাতায় দেখুন।', 'New duty shift', 'You are on duty on {{date}} from {{from}} to {{to}}. See "My shifts".'],
        'doctor.shift_changed' => ['ডিউটির সময় বদলেছে', 'আপনার ডিউটির নতুন সময়: {{date}}, {{from}} থেকে {{to}}।', 'Duty shift changed', 'The new time of your duty: {{date}}, {{from}} to {{to}}.'],
        'doctor.shift_cancelled' => ['ডিউটি বাতিল', '{{date}} তারিখে {{from}} থেকে {{to}} আপনার ডিউটি বাতিল হয়েছে।', 'Duty shift cancelled', 'Your duty on {{date}} from {{from}} to {{to}} is cancelled.'],
        'doctor.duty_roles_changed' => ['ডিউটির দায়িত্ব বদলেছে', '{{date}} তারিখে আপনার ডিউটির দায়িত্ব বদলানো হয়েছে। প্রশ্ন থাকলে অপারেশনস টিমকে জানান।', 'Duty roles changed', 'Your duty roles were changed on {{date}}. If you have a question, ask the operations team.'],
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
        'security.doctor_approved' => ['একজন ডাক্তার অনুমোদিত হয়েছেন', 'একজন যাচাইকারী একজন ডাক্তারের আবেদন অনুমোদন করেছেন। ডাক্তার তালিকায় দেখুন।', 'A doctor was approved', 'A reviewer approved the application of a doctor. See the doctors list.'],
        'staff.doctor_expiry_failed' => ['ডাক্তারের মেয়াদ দেখার কাজ শেষ হয়নি', 'কোনো কোনো ডাক্তারের নথির মেয়াদ আজ দেখা যায়নি। কারিগরি দলকে এখনই জানান।', 'The check of ended documents failed', 'For some doctors the check of ended documents did not finish today. Tell the technical team now.'],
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
        foreach ([...self::SECURITY, ...self::DOCTORS, ...self::DOCTOR_REVIEW, ...self::FEES, ...self::ROSTER, ...self::SWAPS] as $key => [$bnTitle, $bnBody, $enTitle, $enBody]) {
            foreach ([['bn', $bnTitle, $bnBody], ['en', $enTitle, $enBody]] as [$locale, $title, $body]) {
                $security[] = ['key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'title' => $title, 'body' => $body];
                if ($key === 'security.phone_change_not_me') {
                    $security[] = ['key' => $key, 'channel' => 'sms', 'locale' => $locale, 'title' => null, 'body' => $body];
                }
            }
        }
        foreach ([...self::SECURITY_SMS, ...self::STAFF_SMS] as $key => [$bnBody, $enBody]) {
            foreach (['bn' => $bnBody, 'en' => $enBody] as $locale => $body) {
                $security[] = ['key' => $key, 'channel' => 'sms', 'locale' => $locale, 'title' => null, 'body' => $body];
            }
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
    }
}
