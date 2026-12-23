// The binding words of the video pages (plan-WP-10, Glossary), letter by letter in both languages.
import { expect, it } from 'vite-plus/test';
import { messagesFor } from '@/kit/test/render';
import { surfaceLoads } from './surfaces';

const en = messagesFor('en');
const bn = messagesFor('bn');

const GLOSSARY: [key: string, english: string, bangla: string][] = [
    ['nav.patient.videos', 'Health videos', 'স্বাস্থ্য ভিডিও'],
    ['site_videos.search', 'Search the videos', 'ভিডিও খুঁজুন'],
    ['site_videos.all_topics', 'All topics', 'সব বিষয়'],
    ['site_videos.older', 'Older videos', 'আগের ভিডিও'],
    ['site_videos.newest', 'Newest videos', 'সবচেয়ে নতুন ভিডিও'],
    ['site_videos.more', 'More videos', 'আরও ভিডিও'],
    ['site_videos.play', 'Play', 'চালান'],
    ['site_videos.low_data', 'Low data, {mb} MB', 'কম ডেটা, {mb} এমবি'],
    ['site_videos.standard', 'Standard, {mb} MB', 'সাধারণ, {mb} এমবি'],
    ['site_videos.length', 'Length {time}', 'সময় {time}'],
    [
        'site_videos.no_match',
        'No video matches your search',
        'আপনার খোঁজের সাথে কোনো ভিডিও মেলেনি',
    ],
    [
        'site_videos.empty',
        'There are no health videos in English yet',
        'বাংলায় এখনো কোনো স্বাস্থ্য ভিডিও নেই',
    ],
    [
        'site_videos.see_other_language',
        'See the videos in Bangla',
        'ইংরেজি ভিডিওগুলো দেখুন',
    ],
    ['site_videos.all', 'All videos', 'সব ভিডিও'],
    [
        'site_videos.gone',
        'This video is no longer available',
        'এই ভিডিওটি আর নেই',
    ],
    [
        'site_videos.busy',
        'Too many people are watching from your network. Trying again in {n} seconds',
        'আপনার নেটওয়ার্ক থেকে একসাথে অনেকে ভিডিও দেখছেন। {n} সেকেন্ড পরে আবার চেষ্টা হবে',
    ],
    ['site_videos.read_blog', 'Read the health blog', 'স্বাস্থ্য ব্লগ পড়ুন'],
    ['site_videos.failed', 'The video could not be loaded', 'ভিডিওটি আনা যায়নি'],
    ['common.actions.retry', 'Try again', 'আবার চেষ্টা করুন'],
];

it.each(GLOSSARY)('%s', (key, english, bangla) => {
    expect(en[key]).toBe(english);
    // One letter can be written in two ways in Unicode; both look the same.
    expect(bn[key]?.normalize('NFC')).toBe(bangla.normalize('NFC'));
});

it('the website loads them', () => {
    expect(surfaceLoads('site', 'site_videos')).toBe(true);
});
