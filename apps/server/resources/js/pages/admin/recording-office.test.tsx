// The office pages of recordings (plan-WP-16 decisions 36 to 38): the rules, the requests and the quality reviews. Every page in both
// languages, Light and Night, axe clean; and what each button sends.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    QualityReviewPage,
    QualityReviewsPage,
    RecordingRequestsPage,
    RecordingRulesPage,
} from '@/types/recording-pages';
import QualityReviews from './quality-reviews/index';
import QualityReview from './quality-reviews/show';
import RecordingRequests from './recording-requests';
import RecordingRules from './recording-rules';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const NOW = '2027-01-15T07:00:00Z';
const REASON = 'The lawyer asked us for it';

const rules: RecordingRulesPage = {
    rules: pageOf([
        {
            ruleId: 'r1',
            speciality: { bn: 'মনোরোগ', en: 'Psychiatry' },
            kind: null,
            mode: 'audio_only',
            reason: REASON,
            setByName: 'Ada Admin',
            setAt: NOW,
            isActive: true,
            endUrl: '/admin/recording-rules/r1',
        },
    ]) as RecordingRulesPage['rules'],
    default: 'audio_video',
    specialities: [{ id: 's1', name: { bn: 'মনোরোগ', en: 'Psychiatry' } }],
    kinds: ['instant', 'scheduled'],
    actions: { set: '/admin/recording-rules' },
};

const requests: RecordingRequestsPage = {
    requests: pageOf([
        {
            requestId: 'q1',
            isOwn: false,
            patient: 'Rahima Begum',
            consultAt: NOW,
            reason: 'I want to hear the advice again',
            status: 'requested' as const,
            askedAt: NOW,
            answer: null,
            decideUrl: '/admin/recording-requests/q1/decide',
            deliverUrl: null,
        },
        {
            requestId: 'q2',
            isOwn: false,
            patient: 'Karim Mia',
            consultAt: NOW,
            reason: 'For my new doctor abroad',
            status: 'approved' as const,
            askedAt: NOW,
            answer: null,
            decideUrl: null,
            deliverUrl: '/admin/recording-requests/q2/deliver',
        },
    ]) as RecordingRequestsPage['requests'],
};

const reviews: QualityReviewsPage = {
    reviews: pageOf([
        {
            reviewId: 'v1',
            day: '2027-01-14',
            doctor: 'Farhana Haque',
            status: 'assigned' as const,
            points: null,
            url: '/admin/quality-reviews/v1',
        },
    ]) as QualityReviewsPage['reviews'],
    hasLeads: true,
    withoutLead: 0,
};

const review: QualityReviewPage = {
    reviewId: 'v1',
    day: '2027-01-14',
    doctor: 'Farhana Haque',
    startedAt: NOW,
    questions: ['Did the doctor listen?', 'Was the advice clear?'],
    answers: null,
    points: null,
    remark: null,
    isDone: false,
    form: null,
    urls: {
        save: '/admin/quality-reviews/v1',
        open: '/admin/recordings/c1/open',
        close: '/admin/recordings/c1/close',
        aids: null,
        list: '/admin/quality-reviews',
    },
};

const button = (key: string) =>
    screen.getByRole('button', { name: w('en', key) });
const sent = () => post.mock.calls.at(-1);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/recording-rules', {
        permissions: ['calls.recording_mode.change'],
    });
});

const pages: [string, ReactElement][] = [
    ['rules', <RecordingRules key="r" {...rules} />],
    ['requests', <RecordingRequests key="q" {...requests} />],
    ['reviews', <QualityReviews key="l" {...reviews} />],
    ['one review', <QualityReview key="v" {...review} />],
];

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the office pages of recordings, %s',
    (_name, { locale, theme }) => {
        it.each(pages)('%s: axe clean', async (_page, element) => {
            applyTheme(theme);
            const { container } = renderKit(element, { locale });
            expect(screen.getByRole('heading', { level: 1 })).toBeVisible();
            await expectNoAxeViolations(container);
        });
    },
);

describe('a rule', () => {
    it('is not sent without a place, a mode and a reason', async () => {
        renderKit(<RecordingRules {...rules} />, { locale: 'en' });
        await userEvent.click(button('recording_office.rules.new'));
        await userEvent.click(button('recording_office.rules.save'));

        for (const key of ['where_missing', 'mode_missing']) {
            expect(
                screen.getByText(w('en', `recording_office.rules.${key}`)),
            ).toBeVisible();
        }
        expect(post).not.toHaveBeenCalled();
    });

    it('sends the place, the mode and the reason', async () => {
        renderKit(<RecordingRules {...rules} />, { locale: 'en' });
        await userEvent.click(button('recording_office.rules.new'));
        const sheet = within(screen.getByRole('dialog'));
        await userEvent.selectOptions(
            sheet.getByRole('combobox', {
                name: like('en', 'recording_office.rules.speciality'),
            }),
            's1',
        );
        await userEvent.click(
            sheet.getByRole('radio', {
                name: w('en', 'recording_office.mode.off'),
            }),
        );
        await userEvent.type(sheet.getByRole('textbox'), REASON);
        await userEvent.click(button('recording_office.rules.save'));

        expect(sent()?.[0]).toBe('/admin/recording-rules');
        expect(sent()?.[1]).toEqual({
            speciality_id: 's1',
            kind: null,
            mode: 'off',
            reason: REASON,
        });
    });
});

describe('a request', () => {
    it('offers the decision for a new one and the delivery for an approved one, and nothing else', () => {
        renderKit(<RecordingRequests {...requests} />, { locale: 'en' });
        const [, first, second] = screen.getAllByRole('row');
        expect(within(first).getAllByRole('button').length).toBe(2);
        expect(within(second).getAllByRole('button').length).toBe(1);
    });

    it('shows a request of the own side without a word of it', () => {
        const own = {
            ...requests.requests.data[0],
            isOwn: true,
            patient: '',
            consultAt: null,
            reason: '',
            decideUrl: null,
        };
        renderKit(
            <RecordingRequests
                requests={{ ...requests.requests, data: [own] }}
            />,
            { locale: 'en' },
        );
        const [, row] = screen.getAllByRole('row');
        expect(
            within(row).getByText(w('en', 'recording_office.requests.own')),
        ).toBeVisible();
        expect(within(row).queryByRole('button')).toBeNull();
    });
});

describe('the reviews', () => {
    it('say how many calls no medical lead may judge', () => {
        renderKit(<QualityReviews {...reviews} withoutLead={2} />, {
            locale: 'en',
        });
        expect(
            screen.getByText(
                w('en', 'recording_office.reviews.without_lead', { count: 2 }),
            ),
        ).toBeVisible();
    });
});

describe('a review', () => {
    it('leads to what the AI wrote when the reader may open it, and says nothing of it otherwise', () => {
        const words = w('en', 'recording_office.reviews.aids');
        const url = '/admin/consults/n1/ai?case=quality_sample&case_id=v1';
        const { unmount } = renderKit(<QualityReview {...review} />, {
            locale: 'en',
        });
        expect(screen.queryByRole('link', { name: words })).toBeNull();
        unmount();

        renderKit(
            <QualityReview {...review} urls={{ ...review.urls, aids: url }} />,
            { locale: 'en' },
        );
        expect(screen.getByRole('link', { name: words })).toHaveAttribute(
            'href',
            url,
        );
    });

    it('leads to the form of the booking, and asks for a reason first', async () => {
        const words = w('en', 'recording_office.reviews.form');
        const { unmount } = renderKit(<QualityReview {...review} />, {
            locale: 'en',
        });
        expect(screen.queryByRole('button', { name: words })).toBeNull();
        unmount();

        renderKit(
            <QualityReview
                {...review}
                form={{
                    url: '/admin/bookings/b1/form',
                    reasonMin: 20,
                    reasonMax: 500,
                }}
            />,
            { locale: 'en' },
        );
        await userEvent.click(screen.getByRole('button', { name: words }));
        expect(
            screen.getByRole('button', {
                name: w('en', 'duty_desk.form.read'),
            }),
        ).toBeVisible();
    });

    it('is not saved with an open question, and then sends every answer', async () => {
        renderKit(<QualityReview {...review} />, { locale: 'en' });
        await userEvent.click(button('recording_office.reviews.save'));
        expect(
            screen.getByText(
                w('en', 'recording_office.error.questions_missing'),
            ),
        ).toBeVisible();
        expect(post).not.toHaveBeenCalled();

        for (const yes of screen.getAllByRole('radio', {
            name: w('en', 'recording_office.reviews.is.yes'),
        })) {
            await userEvent.click(yes);
        }
        await userEvent.click(button('recording_office.reviews.save'));
        expect(sent()?.[1]).toEqual({
            answers: {
                'Did the doctor listen?': 'yes',
                'Was the advice clear?': 'yes',
            },
            remark: null,
        });
    });

    it('cannot be changed once it is done', () => {
        renderKit(
            <QualityReview
                {...review}
                isDone
                points={75}
                answers={{
                    'Did the doctor listen?': 'yes',
                    'Was the advice clear?': 'partly',
                }}
                urls={{ ...review.urls, save: null, open: null, close: null }}
            />,
            { locale: 'en' },
        );
        expect(
            screen.queryByRole('button', {
                name: w('en', 'recording_office.reviews.save'),
            }),
        ).toBeNull();
        for (const radio of screen.getAllByRole('radio')) {
            expect(radio).toBeDisabled();
        }
    });
});
