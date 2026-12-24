// RequestStatus (plan-WP-08 decisions 29, 30, 35): words for the seven statuses, the due day and the
// overdue mark while a request is open, the closing day after, and the state of an export's file.
// Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { RequestStatus, isOpenRequest } from './request-status';
import type { RequestStatusCode } from './request-status';

const words: Record<RequestStatusCode, { en: string; bn: string }> = {
    received: { en: 'Received', bn: 'অনুরোধ এসেছে' },
    in_progress: { en: 'In progress', bn: 'কাজ চলছে' },
    waiting_patient: {
        en: 'We need an answer from you',
        bn: 'আপনার উত্তরের অপেক্ষায়',
    },
    switched_off: { en: 'Switched off', bn: 'বন্ধ আছে' },
    done: { en: 'Done', bn: 'সম্পন্ন' },
    refused: { en: 'Refused', bn: 'প্রত্যাখ্যান করা হয়েছে' },
    cancelled: { en: 'Cancelled', bn: 'বাতিল হয়েছে' },
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'request status, %s',
    (_name, look) => {
        it('names every status in words and has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ul>
                    {(Object.keys(words) as RequestStatusCode[]).map(
                        (status) => (
                            <li key={status}>
                                <RequestStatus
                                    status={status}
                                    dueAt="2027-01-05T12:00:00+06:00"
                                    closedAt="2027-01-03T12:00:00+06:00"
                                    overdue={status === 'received'}
                                />
                            </li>
                        ),
                    )}
                </ul>,
                { locale: look.locale },
            );

            for (const status of Object.keys(words) as RequestStatusCode[]) {
                expect(
                    screen.getByText(words[status][look.locale]),
                ).toBeInTheDocument();
            }

            expect(
                screen.getByText(
                    look.locale === 'en' ? 'Overdue' : 'সময় পেরিয়ে গেছে',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('request status', () => {
    it.each([
        ['en', 'We answer by 05/01/2027'],
        ['bn', 'আমরা 05/01/2027-এর মধ্যে উত্তর দেব'],
    ] as const)('a patient reads by when we answer, %s', (locale, text) => {
        renderKit(
            <RequestStatus
                status="in_progress"
                dueAt="2027-01-05T12:00:00+06:00"
            />,
            { locale },
        );

        expect(screen.getByText(text)).toBeInTheDocument();
    });

    it('staff read the due day of an open request', () => {
        renderKit(
            <RequestStatus
                status="in_progress"
                viewer="staff"
                dueAt="2027-01-05T12:00:00+06:00"
                closedAt={null}
            />,
        );

        expect(screen.getByText('Due 05/01/2027')).toBeInTheDocument();
        expect(screen.queryByText('Overdue')).toBeNull();
    });

    it('an open request past its day is marked overdue', () => {
        renderKit(
            <RequestStatus
                status="received"
                viewer="staff"
                dueAt="2026-12-01T12:00:00+06:00"
                overdue
            />,
        );

        expect(screen.getByText('Overdue')).toBeInTheDocument();
        expect(screen.getByText('Due 01/12/2026')).toBeInTheDocument();
    });

    it('a closed request shows the closing day, never due or overdue', () => {
        renderKit(
            <RequestStatus
                status="done"
                dueAt="2026-12-01T12:00:00+06:00"
                overdue
                closedAt="2026-12-03T09:00:00+06:00"
            />,
        );

        expect(screen.getByText('Closed 03/12/2026')).toBeInTheDocument();
        expect(screen.queryByText('Overdue')).toBeNull();
        expect(screen.queryByText(/01\/12\/2026/)).toBeNull();
    });

    it('staff read "waiting for the patient"', () => {
        renderKit(<RequestStatus status="waiting_patient" viewer="staff" />);

        expect(screen.getByText('Waiting for the patient')).toBeInTheDocument();
        expect(screen.queryByText('We need an answer from you')).toBeNull();
    });

    it.each([
        ['queued', 'File waiting to be made'],
        ['running', 'File is being made'],
        ['failed', 'File could not be made'],
        ['expired', 'File link has ended'],
    ] as const)('an export file that is %s says so', (status, text) => {
        renderKit(
            <RequestStatus
                status="in_progress"
                exportFile={{ status, expiresAt: null }}
            />,
        );

        expect(screen.getByText(text)).toBeInTheDocument();
    });

    it('a ready file says until when', () => {
        renderKit(
            <RequestStatus
                status="done"
                exportFile={{
                    status: 'ready',
                    expiresAt: '2026-12-24T18:00:00+06:00',
                }}
            />,
        );

        expect(
            screen.getByText('File ready until 24/12/2026 6:00 pm'),
        ).toBeInTheDocument();
    });

    it('a ready file without an end time just says ready', () => {
        renderKit(
            <RequestStatus
                status="done"
                exportFile={{ status: 'ready', expiresAt: null }}
            />,
        );

        expect(screen.getByText('File ready')).toBeInTheDocument();
    });

    it.each([
        ['en', 'Other status'],
        ['bn', 'অন্য অবস্থা'],
    ] as const)(
        'a status it does not know yet gets a plain badge, %s',
        (locale, text) => {
            renderKit(
                <RequestStatus
                    status={'a_word_of_tomorrow' as RequestStatusCode}
                    dueAt="2026-12-01T12:00:00+06:00"
                    overdue
                />,
                { locale },
            );

            expect(
                screen.getByText(text).closest('[data-tone]'),
            ).toHaveAttribute('data-tone', 'neutral');
            expect(screen.queryByText(/a_word_of_tomorrow/)).toBeNull();
        },
    );

    it.each([
        ['en', 'patient', 'Switched off'],
        ['bn', 'patient', 'বন্ধ আছে'],
        ['en', 'staff', 'Switched off'],
        ['bn', 'staff', 'বন্ধ আছে'],
    ] as const)(
        'an accepted deletion is switched off, never overdue and with no day to answer by: %s, %s',
        (locale, viewer, text) => {
            renderKit(
                <RequestStatus
                    status="switched_off"
                    viewer={viewer}
                    dueAt="2026-12-01T12:00:00+06:00"
                    overdue
                />,
                { locale },
            );

            expect(
                screen.getByText(text).closest('[data-tone]'),
            ).toHaveAttribute('data-tone', 'warning');
            expect(screen.queryByText(/01\/12\/2026/)).toBeNull();
            expect(screen.queryByText('Overdue')).toBeNull();
            expect(screen.queryByText('সময় পেরিয়ে গেছে')).toBeNull();
            expect(isOpenRequest('switched_off')).toBe(false);
        },
    );

    it('knows which statuses are open', () => {
        expect(isOpenRequest('received')).toBe(true);
        expect(isOpenRequest('in_progress')).toBe(true);
        expect(isOpenRequest('waiting_patient')).toBe(true);
        expect(isOpenRequest('done')).toBe(false);
        expect(isOpenRequest('refused')).toBe(false);
        expect(isOpenRequest('cancelled')).toBe(false);
    });
});
