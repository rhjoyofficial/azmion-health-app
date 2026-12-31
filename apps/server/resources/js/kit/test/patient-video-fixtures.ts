// Sample props of the health videos of a signed-in patient (plan-WP-23b). No real person, no real advice.
import type { ReportedVideo } from '@/types/admin-videos';
import type {
    PatientVideoPageProps,
    PatientVideosPageProps,
} from '@/types/patient-videos';
import type { SiteVideoCard } from '@/types/site-videos';

const id = (n: number) =>
    `0194b3a0-0000-7000-8000-${String(n).padStart(12, '0')}`;

export const patientCard = (
    n: number,
    over: Partial<SiteVideoCard> = {},
): SiteVideoCard => ({
    title: `Sample video ${n}`,
    href: `/app/videos/${id(n)}`,
    seconds: 184,
    publishedOn: '2027-01-10',
    publisher: { name: 'Dr. Sample Doctor', bmdcNumber: 'A-00000' },
    topic: 'Sample topic',
    picture: null,
    ...over,
});

export const patientVideos = (
    over: Partial<PatientVideosPageProps> = {},
): PatientVideosPageProps => ({
    videos: [patientCard(1), patientCard(2)],
    topics: [
        { key: 'sample_sleep', name: 'Sleep' },
        { key: 'sample_food', name: 'Food' },
    ],
    filters: { q: null, topic: null, language: 'en' },
    listHref: '/app/videos',
    olderCursor: null,
    laterPage: false,
    healthNote: 'General health information, not advice for one person.',
    empty: false,
    ...over,
});

export const patientVideo = (
    over: Partial<PatientVideoPageProps> = {},
): PatientVideoPageProps => {
    const base = `/app/videos/${id(1)}`;

    return {
        title: 'Sample video 1',
        publisher: { name: 'Dr. Sample Doctor', bmdcNumber: 'A-00000' },
        topic: { name: 'Sleep', href: '/app/videos?topic=sample_sleep' },
        publishedOn: '2027-01-10',
        seconds: 184,
        language: 'en',
        healthNote: 'General health information, not advice for one person.',
        description: 'One line.\nAnother line.',
        picture: null,
        bytes: { standard: 56_000_000, lowData: 7_000_000 },
        captionsUrl: `/app/media/video-captions/${id(1)}`,
        more: [patientCard(2)],
        listHref: '/app/videos',
        bookHref: '/app/book/0194b3a0-0000-7000-8000-0000000000d1',
        report: {
            url: `${base}/reports`,
            reasons: ['person_shown', 'unsafe_advice', 'other'],
            maxNoteLength: 500,
        },
        play: `${base}/play`,
        complete: `${base}/complete`,
        ...over,
    };
};

export const reportedVideo = (
    over: Partial<ReportedVideo> = {},
): ReportedVideo => ({
    title: 'Sample video 1',
    href: `/admin/videos/${id(1)}`,
    state: 'published',
    publisher: {
        kind: 'doctor',
        title: 'Dr.',
        name: 'Sample Doctor',
        bmdcNumber: 'A-00000',
        isListed: true,
    },
    isOwn: false,
    people: 2,
    reasons: [
        { reason: 'person_shown', count: 1 },
        { reason: 'other', count: 1 },
    ],
    isUrgent: true,
    firstAt: '2027-01-12T05:00:00Z',
    notes: [
        {
            reason: 'person_shown',
            note: 'Sample note',
            at: '2027-01-12T05:00:00Z',
        },
    ],
    moreNotes: 0,
    answer: `/admin/videos/${id(1)}/reports/answer`,
    version: 'W/"one"',
    canComeOff: true,
    canMarkPerson: true,
    ...over,
});
