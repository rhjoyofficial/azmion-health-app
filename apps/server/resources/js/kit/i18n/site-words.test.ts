// The binding words of the public website (plan-WP-10, Glossary): each stands in one word file, in both
// languages, letter by letter. The kit's rule for digits holds here too: a word file never writes
// Bangla digits, the digit setting does.
import { describe, expect, it } from 'vite-plus/test';
import { messagesFor } from '@/kit/test/render';

const en = messagesFor('en');
const bn = messagesFor('bn');

const GLOSSARY: [key: string, english: string, bangla: string][] = [
    ['nav.website.find_doctor', 'Find a doctor', 'ডাক্তার খুঁজুন'],
    ['site.doctors.heading', 'Find a doctor', 'ডাক্তার খুঁজুন'],
    ['site.home.see_doctor_now', 'See a doctor now', 'এখনই ডাক্তার দেখান'],
    ['nav.website.services', 'Services', 'সেবাসমূহ'],
    ['site.services.heading', 'Services', 'সেবাসমূহ'],
    ['nav.website.how_it_works', 'How it works', 'যেভাবে কাজ করে'],
    ['nav.website.faq', 'Questions and answers', 'সাধারণ প্রশ্ন ও উত্তর'],
    ['site.faq.heading', 'Questions and answers', 'সাধারণ প্রশ্ন ও উত্তর'],
    ['nav.website.blog', 'Health blog', 'স্বাস্থ্য ব্লগ'],
    ['site.blog.heading', 'Health blog', 'স্বাস্থ্য ব্লগ'],
    ['nav.footer.legal', 'Legal information', 'আইনি তথ্য'],
    ['site.legal.heading', 'Legal information', 'আইনি তথ্য'],
    ['nav.footer.consent', 'Consent texts', 'সম্মতিপত্র'],
    ['site.legal.consent_heading', 'Consent texts', 'সম্মতিপত্র'],
    ['data.draft', 'Draft', 'খসড়া'],
    [
        'site.legal.draft_line',
        'This text is a draft. It is not final until a lawyer has approved it.',
        'এই লেখাটি খসড়া। আইনজীবীর অনুমোদনের আগে এটি চূড়ান্ত নয়।',
    ],
    ['data.doctor.sample', 'Sample', 'নমুনা'],
    ['site.blog.published_on', 'Published on {date}', 'প্রকাশ: {date}'],
    ['site.blog.published_by', 'Published by {brand}', 'প্রকাশক: {brand}'],
    ['site.blog.older', 'Older posts', 'আগের লেখা'],
    ['site.blog.newest', 'Newest posts', 'সবচেয়ে নতুন লেখা'],
    ['site.doctors.previous', 'Previous', 'আগের পাতা'],
    ['site.doctors.next', 'Next', 'পরের পাতা'],
    ['site.common.copy_link', 'Copy link', 'লিংক কপি করুন'],
    ['site.common.link_copied', 'Link copied', 'লিংক কপি হয়েছে'],
    ['site.common.print', 'Print', 'প্রিন্ট করুন'],
    ['site.doctors.search_name', 'Search by name', 'নাম দিয়ে খুঁজুন'],
    ['site.doctors.speciality', 'Speciality', 'কোন বিষয়ের ডাক্তার'],
    ['site.doctors.strip_heading', 'Our doctors', 'আমাদের ডাক্তাররা'],
    ['site.doctors.language', 'Language', 'ভাষা'],
    ['site.doctors.female', 'Female doctor', 'নারী ডাক্তার'],
    ['site.doctors.male', 'Male doctor', 'পুরুষ ডাক্তার'],
    ['data.doctor.fee_from', 'Fee from {amount}', 'ফি {amount} থেকে'],
    [
        'site.doctors.available_from',
        'Available from (date)',
        'যে তারিখ থেকে সময় চান',
    ],
    ['data.doctor.next_free', 'Next free time', 'পরবর্তী ফাঁকা সময়'],
    ['data.doctor.no_free_time', 'No free time listed', 'এখন কোনো ফাঁকা সময় নেই'],
    ['data.doctor.bmdc', 'BMDC registration no.', 'বিএমডিসি নিবন্ধন নম্বর'],
    ['site.doctors.clear_filters', 'Clear filters', 'ফিল্টার মুছুন'],
    [
        'site.doctors.no_match',
        'No doctor matches your search',
        'আপনার খোঁজের সাথে কোনো ডাক্তার মেলেনি',
    ],
    [
        'site.doctors.being_prepared',
        'The doctor list is being prepared',
        'ডাক্তারদের তালিকা তৈরি হচ্ছে',
    ],
    ['site.doctors.sign_in_to_book', 'Sign in to book', 'বুক করতে সাইন ইন করুন'],
    ['nav.patient.videos', 'Health videos', 'স্বাস্থ্য ভিডিও'],
    ['site.home.get_app', 'Get the app', 'অ্যাপ নামান'],
    ['site.home.coming_soon', 'Coming soon', 'শিগগির আসছে'],
    ['nav.large_text.label', 'Large text', 'বড় লেখা'],
    ['site.faq.search', 'Search the questions', 'প্রশ্ন খুঁজুন'],
    ['site.seo.not_found_title', 'Page not found', 'পাতাটি খুঁজে পাওয়া যায়নি'],
    ['site.legal.version', 'Version {n}', 'সংস্করণ {n}'],
];

describe('the words of the website', () => {
    it.each(GLOSSARY)('%s', (key, english, bangla) => {
        expect(en[key]).toBe(english);
        expect(bn[key]).toBe(bangla);
    });

    it('the page over the limit says the glossary sentence in two parts', () => {
        const both = (words: Record<string, string>, joint: string) =>
            [
                words['feedback.error_page.429.title'],
                words['feedback.error_page.429.message'],
            ].join(joint);

        expect(both(en, '. ')).toBe(
            'Please wait a moment. Pages were opened many times in a short while. Try again in a minute.',
        );
        expect(both(bn, '। ')).toBe(
            'একটু অপেক্ষা করুন। অল্প সময়ে অনেকবার পাতা খোলা হয়েছে। এক মিনিট পরে আবার চেষ্টা করুন।',
        );
    });

    it('one thing has one name: the page that is not there, and the home page', () => {
        expect(bn['feedback.error_page.404.title']).toBe(
            bn['site.seo.not_found_title'],
        );
        for (const key of ['feedback.error_page.home', 'auth.freeze.home']) {
            expect(bn[key]).toContain(bn['site.home.heading']);
        }
    });

    it('site, nav and feedback hold no Bangla digit and no long dash', () => {
        const wrong = [en, bn].flatMap((words) =>
            Object.entries(words).filter(
                ([key, value]) =>
                    /^(site|nav|feedback)\./.test(key) &&
                    /[\u09E6-\u09EF\u2013\u2014]/.test(value),
            ),
        );

        expect(Object.keys(en).some((key) => key.startsWith('site.'))).toBe(
            true,
        );
        expect(wrong).toEqual([]);
    });
});
