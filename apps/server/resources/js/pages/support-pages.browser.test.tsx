// Support, complaints, the contact page and the emergency page in the real browser (plan-WP-15, 15b): nothing wider than the screen, also with
// text of 130 %, axe with the contrast rule on, targets of 44 px, and a picture of each to look at. At the root of `pages/`, because it goes
// through every area.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import {
    caseList,
    caseOne,
    caseRow,
    ownList,
    ownOne,
    questionOne,
} from '@/kit/complaints/samples';
import { REVIEW_URL, givenReview, ownReviewPage } from '@/kit/reviews/samples';
import { pageOf } from '@/kit/test/admin-fixtures';
import { renderKitPage, siteContentProps } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { siteProps } from '@/kit/test/site-props';
import type { SupportPage } from '@/types/support-pages';
import type { Locale } from '@/types/ui-kit';
import CaseList from './admin/complaints/list';
import CaseOne from './admin/complaints/one';
import Reviews from './admin/reviews/list';
import DoctorNotes from './admin/reviews/notes';
import { pageOf, reviewNumbers, reviewsPage } from './admin/reviews/samples';
import AlarmPhones from './admin/support/alarm-phones';
import ContactList from './admin/support/contact';
import ContactMessage from './admin/support/contact-message';
import Inbox from './admin/support/index';
import {
    contactList,
    contactMessage,
    contactRow,
    inboxPage,
    phonesPage,
    taskRow,
    tasksPage,
    threadPage,
    threadRow,
} from './admin/support/samples';
import Tasks from './admin/support/tasks';
import Thread from './admin/support/thread';
import Questions from './console/questions/index';
import Question from './console/questions/one';
import ShiftComplaints from './console/shift-complaints/list';
import ShiftComplaint from './console/shift-complaints/one';
import OwnReview from './patient/reviews/one';
import ConsoleComplaints from './shared/complaints/console-list';
import PatientComplaints from './shared/complaints/patient-list';
import PatientComplaint from './shared/complaints/patient-one';
import ConsoleSupport from './shared/support/console';
import PatientSupport from './shared/support/patient';
import Contact from './website/contact';
import Emergency from './website/emergency';

const AT = '2027-01-15T06:00:00Z';
const LONG =
    'আমার বাবার বুকে ব্যথা, সকাল থেকে কিছু খেতে পারছেন না।\nMy father has had chest pain since this morning, and the receipt number is DRD-2027-000000123456.';

const chat: SupportPage = {
    hours: { from: '09:00', to: '21:00' },
    isOpen: true,
    phone: '09612-345678',
    help: { number: '999', helplines: [] },
    chat: {
        isClosed: false,
        before: 'l-0',
        lines: [
            { id: 'l-1', isOurs: false, body: LONG, at: AT, by: null },
            {
                id: 'l-2',
                isOurs: true,
                body: 'রসিদটি পেমেন্ট পাতায় আছে। It is on the page Payments.',
                at: AT,
                by: null,
            },
        ],
    },
    callBack: null,
    callTimes: [{ from: '2027-01-15T06:00:00Z', to: '2027-01-15T15:00:00Z' }],
    isDanger: false,
    writeUrl: '/app/support/messages',
    callUrl: '/app/support/call-backs',
};
const danger = {
    isUrgent: true,
    urgentAt: AT,
    lines: [{ id: 'l-1', isOurs: false, body: LONG, at: AT, by: null }],
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    chat: {
        url: '/app/support',
        node: <PatientSupport {...chat} />,
    },
    'chat-danger': {
        url: '/app/support',
        node: (
            <PatientSupport
                {...chat}
                isDanger
                callBack={{ at: AT, isOpen: true }}
            />
        ),
    },
    'chat-new-at-night': {
        url: '/app/support',
        node: <PatientSupport {...chat} chat={null} isOpen={false} />,
    },
    'chat-console': {
        url: '/console/support',
        node: <ConsoleSupport {...chat} />,
    },
    review: {
        url: REVIEW_URL,
        node: <OwnReview {...ownReviewPage()} />,
    },
    'review-given': {
        url: REVIEW_URL,
        node: (
            <OwnReview {...givenReview({ stars: 1, offersComplaint: true })} />
        ),
    },
    reviews: {
        url: '/admin/reviews',
        node: <Reviews {...reviewsPage({ numbers: reviewNumbers })} />,
    },
    'consult-notes': {
        url: '/admin/consult-notes',
        node: (
            <DoctorNotes
                list={pageOf([
                    {
                        id: 'n-1',
                        words: LONG,
                        doctor: 'Dr. Rahima Khatun',
                        givenAt: AT,
                    },
                    { id: 'n-2', words: null, doctor: null, givenAt: AT },
                ])}
            />
        ),
    },
    inbox: {
        url: '/admin/support',
        node: (
            <Inbox
                {...inboxPage({
                    urgent: [threadRow({ id: 't-9', isUrgent: true })],
                    wakesNobody: true,
                    phonesUrl: '/admin/support/alarm-phones',
                })}
            />
        ),
    },
    thread: {
        url: '/admin/support/threads/t-1',
        node: <Thread {...threadPage()} />,
    },
    'thread-danger': {
        url: '/admin/support/threads/t-1',
        node: <Thread {...threadPage(danger)} />,
    },
    'thread-own-side': {
        url: '/admin/support/threads/t-1',
        node: <Thread {...threadPage({ ...danger, isOwnSide: true })} />,
    },
    tasks: {
        url: '/admin/support/tasks',
        node: (
            <Tasks
                {...tasksPage([
                    taskRow(),
                    taskRow({
                        id: 'k-2',
                        kind: 'call_back',
                        phone: null,
                        note: null,
                        bookingUrl: null,
                        isOwnSide: true,
                    }),
                    taskRow({
                        id: 'k-3',
                        kind: 'call_back',
                        bookingUrl: null,
                        isOwnSide: true,
                        isNobodyElse: true,
                    }),
                    taskRow({
                        id: 'k-4',
                        kind: 'danger_message',
                        name: null,
                        phone: null,
                        caseUrl: '/admin/support/threads/t-1',
                        bookingUrl: null,
                    }),
                ])}
            />
        ),
    },
    'alarm-phones': {
        url: '/admin/support/alarm-phones',
        node: <AlarmPhones {...phonesPage()} />,
    },
    'contact-list': {
        url: '/admin/support/contact',
        node: (
            <ContactList
                {...contactList({
                    urgent: [contactRow({ id: 'm-9', isUrgent: true })],
                })}
            />
        ),
    },
    'contact-message': {
        url: '/admin/support/contact/m-1',
        node: (
            <ContactMessage
                {...contactMessage({ words: LONG, urgentAt: AT })}
            />
        ),
    },
    cases: {
        url: '/admin/complaints',
        node: (
            <CaseList
                {...caseList({
                    urgent: [caseRow({ id: 'c-9', isUrgent: true })],
                })}
            />
        ),
    },
    case: {
        url: '/admin/complaints/c-1',
        node: <CaseOne {...caseOne({ words: LONG })} />,
    },
    'shift-cases': {
        url: '/console/shift-complaints',
        node: <ShiftComplaints {...caseList({ fileUrl: null })} />,
    },
    'shift-case': {
        url: '/console/shift-complaints/c-1',
        node: <ShiftComplaint {...caseOne()} />,
    },
    questions: {
        url: '/console/questions',
        node: (
            <Questions
                list={pageOf([
                    {
                        id: 'q-1',
                        askedAt: AT,
                        answerBy: AT,
                        answeredAt: null,
                        isLate: true,
                    },
                ])}
                questionsUrl="/console/questions"
            />
        ),
    },
    question: {
        url: '/console/questions/q-1',
        node: <Question {...questionOne({ visitAt: AT })} />,
    },
    'own-complaints': {
        url: '/app/complaints',
        node: <PatientComplaints {...ownList()} />,
    },
    'own-complaints-console': {
        url: '/console/complaints',
        node: <ConsoleComplaints {...ownList()} />,
    },
    'own-complaint': {
        url: '/app/complaints/c-1',
        node: (
            <PatientComplaint
                {...ownOne({
                    words: LONG,
                    state: 'closed',
                    dueAt: null,
                    canWrite: false,
                    canAccept: true,
                    reopenUntil: '2027-01-29T17:59:59Z',
                    lines: [
                        {
                            id: 'l-1',
                            isOurs: true,
                            body: 'আমরা দুঃখিত। We are sorry, the fee goes back to you.',
                            at: AT,
                            step: 'answered',
                        },
                    ],
                })}
            />
        ),
    },
};

const signedIn = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};

/** Buttons, links and boxes of the page itself that are smaller than a finger. A box to tick is pressed by its whole line. */
function tooSmall(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>(
            'main button:not([role=radio], [role=checkbox]), main a[href], main select, main input:not([type=radio], [type=checkbox])',
        ),
    ]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 1 && height < 43.5 && one.checkVisibility();
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);
}

const LOOKS = [
    { locale: 'bn', width: 390 },
    { locale: 'en', width: 1440 },
] as const;

describe.each(Object.entries(pages))('%s', (name, { url, node }) => {
    it.each(
        LOOKS.flatMap((look) =>
            (['light', 'dark'] as const).map((theme) => ({ ...look, theme })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props: signedIn });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W15B-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with large text, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(node, {
                locale,
                url,
                props: signedIn,
                largeText: true,
            });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});

const sites: Record<string, (locale: Locale) => ReactElement> = {
    contact: (locale) => <Contact {...siteContentProps(locale).contact} />,
    'contact-video': (locale) => (
        <Contact
            {...siteContentProps(locale).contact}
            topic="shown_in_video"
            video={{
                id: 'v-1',
                title: 'জ্বর হলে কী করবেন / What to do in fever',
            }}
        />
    ),
    emergency: (locale) => (
        <Emergency {...siteContentProps(locale).emergency} />
    ),
};

describe.each(Object.entries(sites))('website: %s', (name, node) => {
    const show = (locale: Locale, theme: 'light' | 'dark', largeText = false) =>
        renderKitPage(node(locale), {
            theme,
            locale,
            largeText,
            url: `/${locale}/${name}`,
            props: {
                ...siteProps(locale),
                prefs: {
                    ...siteProps(locale).prefs,
                    theme,
                    large_text: largeText,
                },
            },
        });

    it.each(
        LOOKS.flatMap((look) =>
            (['light', 'dark'] as const).map((theme) => ({ ...look, theme })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await show(locale, theme);

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W15B-site-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with large text, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await show(locale, 'light', true);

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});
