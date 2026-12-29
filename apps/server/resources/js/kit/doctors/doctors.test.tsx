// The pieces a review is made of (plan-WP-11, group B): who the doctor is, one document with its files, the steps of the
// status, the earlier decisions. The PDF viewer has its own tests; here a stand-in says what it was given.
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ApprovalReviews } from './approval-reviews';
import { CredentialRow } from './credential-row';
import { DoctorIdentity } from './doctor-identity';
import {
    sampleCredential,
    sampleFile,
    sampleIdentity,
    sampleReview,
} from './review-fixtures';
import { StatusSteps } from './status-steps';

vi.mock('@/kit/content/pdf-viewer', () => ({
    PdfViewer: ({
        url,
        label,
        onRenew,
    }: {
        url: string;
        label: string;
        onRenew?: () => void;
    }) => (
        <section aria-label={label} data-testid="pdf" data-url={url}>
            <button type="button" onClick={onRenew}>
                renew
            </button>
        </section>
    ),
}));

const fetched = vi.fn<typeof fetch>();
const renew = vi.fn();
const word = (key: string, values = {}) =>
    w('en', `doctors_admin.${key}`, values);

beforeEach(() => {
    fetched.mockReset();
    renew.mockReset();
    vi.stubGlobal('fetch', fetched);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the pieces of a review, %s',
    (_name, look) => {
        it('say everything in words and have no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <main>
                    <h1>Review</h1>
                    <h2>Doctor</h2>
                    <DoctorIdentity
                        doctor={sampleIdentity}
                        photoName="Karim Uddin"
                    />
                    <CredentialRow
                        credential={sampleCredential({ isRenewal: true })}
                        onRenew={renew}
                    />
                    <StatusSteps
                        steps={[
                            {
                                from: 'approved',
                                to: 'suspended',
                                at: '2026-12-22T06:00:00Z',
                                by: 'Sample Lead',
                                reason: 'Two complaints',
                            },
                            {
                                from: null,
                                to: 'draft',
                                at: '2026-12-01T06:00:00Z',
                                by: null,
                                reason: null,
                            },
                        ]}
                    />
                    <ApprovalReviews reviews={[sampleReview]} />
                </main>,
                { locale: look.locale },
            );
            const say = (key: string) => w(look.locale, `doctors_admin.${key}`);

            for (const key of [
                'identity.sex.male',
                'identity.primary',
                'credential.status.pending',
                'credential.required',
                'credential.renewal',
                'reviews.decision.request_changes',
            ]) {
                expect(screen.getAllByText(say(key)).length).toBeGreaterThan(0);
            }
            await expectNoAxeViolations(container);
        });
    },
);

describe('who a doctor is', () => {
    it('shows each degree with what is known of it, and says what was not given', () => {
        renderKit(
            <DoctorIdentity doctor={sampleIdentity} photoName="Karim Uddin" />,
        );

        expect(
            screen.getByText('MBBS, Sample Medical College, 2012'),
        ).toBeInTheDocument();
        expect(screen.getByText('FCPS')).toBeInTheDocument();
        expect(screen.getByText(word('identity.photo.none'))).toBeVisible();
        expect(screen.getByText(word('identity.none'))).toBeVisible();
    });

    it('shows typed text as text, whatever is typed in it', () => {
        const { container } = renderKit(
            <DoctorIdentity
                doctor={{
                    ...sampleIdentity,
                    bioEn: '<img src=x onerror=alert(1)>',
                }}
                photoName="Karim Uddin"
            />,
        );

        expect(
            screen.getByText('<img src=x onerror=alert(1)>'),
        ).toBeInTheDocument();
        expect(container.querySelector('img')).toBeNull();
    });
});

describe('the documents of a doctor', () => {
    it.each([
        ['en', 1, 'PDF, 1 page'],
        ['en', 2, 'PDF, 2 pages'],
        ['bn', 1, 'পিডিএফ, 1 পাতা'],
        ['bn', 2, 'পিডিএফ, 2 পাতা'],
    ] as const)(
        'counts the pages of a PDF in words: %s, %i',
        (locale, pageCount, words) => {
            renderKit(
                <CredentialRow
                    credential={sampleCredential({
                        files: [sampleFile({ pageCount })],
                    })}
                    onRenew={renew}
                />,
                { locale, digits: 'latin' },
            );

            expect(screen.getByText(words)).toBeInTheDocument();
        },
    );

    it('opens nothing by itself: a file is asked for by a press, and there is no link, frame or new tab', async () => {
        const { container } = renderKit(
            <CredentialRow
                credential={sampleCredential({
                    files: [
                        sampleFile(),
                        sampleFile({
                            kind: 'picture',
                            pageCount: null,
                            link: '/admin/doctors/credential-files/f-2?signature=two',
                        }),
                    ],
                })}
                onRenew={renew}
            />,
        );

        expect(screen.queryByTestId('pdf')).toBeNull();
        expect(container.querySelector('img, a, iframe, embed, object')).toBe(
            null,
        );
        expect(container.innerHTML).not.toContain('credential-files');

        await userEvent.click(
            screen.getByRole('button', { name: /^Open .*PDF, 3 pages/ }),
        );
        expect(screen.getByTestId('pdf')).toHaveAttribute(
            'data-url',
            '/admin/doctors/credential-files/f-1?signature=one',
        );
        expect(container.querySelector('img')).toBeNull();

        await userEvent.click(
            screen.getByRole('button', { name: /^Open .*Picture 2/ }),
        );
        expect(container.querySelector('img')).toHaveAttribute(
            'src',
            '/admin/doctors/credential-files/f-2?signature=two',
        );
        expect(container.querySelector('a, iframe, embed, object')).toBeNull();
        expect(fetched).not.toHaveBeenCalled();
    });

    it('keeps an open document on its own address when the page comes back with a new one', async () => {
        const row = (link: string) => (
            <CredentialRow
                credential={sampleCredential({ files: [sampleFile({ link })] })}
                onRenew={renew}
            />
        );
        const { rerender } = renderKit(row('/f-1?signature=one'));
        await userEvent.click(screen.getByRole('button', { name: /^Open / }));

        rerender(row('/f-1?signature=two'));
        expect(screen.getByTestId('pdf')).toHaveAttribute(
            'data-url',
            '/f-1?signature=one',
        );

        // Only when its time is over does it ask, and then it takes the new one.
        await userEvent.click(screen.getByRole('button', { name: 'renew' }));
        expect(renew).toHaveBeenCalledTimes(1);
        await waitFor(() =>
            expect(screen.getByTestId('pdf')).toHaveAttribute(
                'data-url',
                '/f-1?signature=two',
            ),
        );
    });

    it('asks why before a decided document opens, and sends the reason', async () => {
        fetched.mockResolvedValue(
            new Response(JSON.stringify({ url: '/f-1?signature=asked' }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        );
        renderKit(
            <CredentialRow
                credential={sampleCredential({
                    status: 'verified',
                    files: [
                        sampleFile({
                            link: null,
                            askLink: '/admin/doctors/credential-files/f-1/link',
                        }),
                    ],
                })}
                onRenew={renew}
            />,
        );

        await userEvent.click(screen.getByRole('button', { name: /^Open / }));
        const dialog = screen.getByRole('alertdialog');
        expect(
            within(dialog).getByRole('button', { name: word('file.open') }),
        ).toBeDisabled();
        expect(fetched).not.toHaveBeenCalled();

        await userEvent.type(
            within(dialog).getByRole('textbox'),
            'A patient asked about it',
        );
        await userEvent.click(
            within(dialog).getByRole('button', { name: word('file.open') }),
        );

        await waitFor(() =>
            expect(screen.getByTestId('pdf')).toHaveAttribute(
                'data-url',
                '/f-1?signature=asked',
            ),
        );
        const [url, options] = fetched.mock.calls[0]!;
        expect(url).toBe('/admin/doctors/credential-files/f-1/link');
        expect(JSON.parse(options?.body as string)).toEqual({
            reason: 'A patient asked about it',
        });
    });

    it('says so when the server refuses, and opens nothing', async () => {
        fetched.mockResolvedValue(new Response('{}', { status: 403 }));
        renderKit(
            <CredentialRow
                credential={sampleCredential({
                    status: 'verified',
                    files: [sampleFile({ link: null, askLink: '/ask' })],
                })}
                onRenew={renew}
            />,
        );
        await userEvent.click(screen.getByRole('button', { name: /^Open / }));
        const dialog = screen.getByRole('alertdialog');
        await userEvent.type(within(dialog).getByRole('textbox'), 'Why not');
        await userEvent.click(
            within(dialog).getByRole('button', { name: word('file.open') }),
        );

        expect(await screen.findByRole('alert')).toBeInTheDocument();
        expect(screen.queryByTestId('pdf')).toBeNull();
    });

    it('says beside the choice what the reader has not opened, until it is opened', async () => {
        const files = [
            sampleFile({ isOpened: false }),
            sampleFile({
                kind: 'picture',
                link: '/f-2?signature=two',
                isOpened: false,
            }),
        ];
        renderKit(
            <CredentialRow
                credential={sampleCredential({ files })}
                onRenew={renew}
            >
                <button type="button">Accept</button>
            </CredentialRow>,
        );
        expect(screen.getByText(word('file.not_opened'))).toBeVisible();
        // A word and no wall.
        expect(screen.getByRole('button', { name: 'Accept' })).toBeEnabled();

        await userEvent.click(
            screen.getByRole('button', { name: /^Open .*PDF, 3 pages/ }),
        );
        expect(screen.queryByText(word('file.not_opened'))).toBeNull();
        expect(screen.getByText(word('file.not_all_opened'))).toBeVisible();

        await userEvent.click(
            screen.getByRole('button', { name: /^Open .*Picture 2/ }),
        );
        expect(screen.queryByText(word('file.not_all_opened'))).toBeNull();
    });

    it.each([
        ['there is nothing to choose', undefined, false],
        ['it was opened before', <p key="b">Accept</p>, true],
        ['the reader is who it is about', <p key="b">Accept</p>, null],
    ])('says nothing of it when %s', (_why, children, isOpened) => {
        renderKit(
            <CredentialRow
                credential={sampleCredential({
                    files: [sampleFile({ isOpened })],
                })}
                onRenew={renew}
            >
                {children}
            </CredentialRow>,
        );

        expect(screen.queryByText(word('file.not_opened'))).toBeNull();
    });

    it.each(['same', 'other', 'none'] as const)(
        'says in words how the number on the registration stands to the claimed one: %s',
        (numberMatch) => {
            renderKit(
                <CredentialRow
                    credential={sampleCredential({ numberMatch })}
                    onRenew={renew}
                />,
            );

            expect(
                screen.getByText(word(`match.${numberMatch}`)),
            ).toBeVisible();
        },
    );

    it('says that a document was accepted before and waits again', () => {
        const { rerender } = renderKit(
            <CredentialRow
                credential={sampleCredential({ wasAccepted: true })}
                onRenew={renew}
            />,
        );
        expect(screen.getByText(word('credential.again'))).toBeVisible();

        rerender(
            <CredentialRow credential={sampleCredential()} onRenew={renew} />,
        );
        expect(screen.queryByText(word('credential.again'))).toBeNull();
    });

    it('says which of the two a check note is', () => {
        const { rerender } = renderKit(
            <CredentialRow
                credential={sampleCredential({
                    status: 'verified',
                    checkNote: 'Seen in the register',
                })}
                onRenew={renew}
            />,
        );
        expect(
            screen.getByText(word('credential.note.verified')),
        ).toBeVisible();

        rerender(
            <CredentialRow
                credential={sampleCredential({
                    status: 'rejected',
                    checkNote: 'Not readable',
                })}
                onRenew={renew}
            />,
        );
        expect(
            screen.getByText(word('credential.note.rejected')),
        ).toBeVisible();
    });
});

describe('the steps of a status', () => {
    it('leaves the line about who away when it was not sent, and never invents a name', () => {
        renderKit(
            <StatusSteps
                steps={[
                    {
                        from: 'applied',
                        to: 'under_review',
                        at: '2026-12-22T06:00:00Z',
                    },
                ]}
            />,
        );

        expect(screen.queryByText(/by the doctor/i)).toBeNull();
        expect(screen.getAllByRole('listitem')).toHaveLength(1);
    });
});
