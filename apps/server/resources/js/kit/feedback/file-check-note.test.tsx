// A file nobody may open yet (plan-WP-25 decision 25): what stands in the place of its link, on every page that shows such files.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { Recording } from '@/kit/booking/intake-answers';
import { CredentialRow } from '@/kit/doctors/credential-row';
import { OwnCredentials } from '@/kit/doctors/own-credentials';
import { sampleCredential, sampleFile } from '@/kit/doctors/review-fixtures';
import { degreePdf } from '@/kit/test/doctor-own-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { FileCheckNote } from './file-check-note';

const again = (locale: 'bn' | 'en' = 'en') =>
    screen.getByRole('button', { name: w(locale, 'common.file_check.again') });

describe.each(['bn', 'en'] as const)('in %s', (locale) => {
    it('says that the file is being checked, and after a look that it still is', async () => {
        let over = () => {};
        const look = vi.fn(
            () =>
                new Promise<void>((done) => {
                    over = done;
                }),
        );
        const { container } = renderKit(
            <FileCheckNote check="waiting" onAgain={look} />,
            { locale },
        );

        expect(
            screen.getByText(w(locale, 'common.file_check.waiting')),
        ).toBeVisible();
        expect(screen.getByRole('status')).toBeEmptyDOMElement();
        await userEvent.click(again(locale));
        expect(look).toHaveBeenCalledOnce();
        await act(async () => {
            over();
            await Promise.resolve();
        });
        expect(screen.getByRole('status')).toHaveTextContent(
            w(locale, 'common.file_check.still'),
        );
        await expectNoAxeViolations(container);
    });

    it.each(
        (['refused', 'unchecked'] as const).flatMap((check) => [
            [check, 'own_file', {}] as const,
            [check, 'own_recording', { recording: true }] as const,
            [check, 'reader', { reader: true, recording: true }] as const,
        ]),
    )(
        'says what to do about one that was %s: %s, and offers no button',
        (check, words, props) => {
            renderKit(
                <FileCheckNote
                    check={check}
                    onAgain={() => Promise.resolve()}
                    {...props}
                />,
                { locale },
            );

            expect(
                screen.getByText(
                    w(locale, `common.file_check.${check}.${words}`),
                ),
            ).toBeVisible();
            expect(screen.queryByRole('button')).toBeNull();
        },
    );
});

it.each(['bn', 'en'] as const)(
    'does not speak of a virus or of danger when a file could only not be checked: %s',
    (locale) => {
        const { container } = renderKit(
            <FileCheckNote
                check="unchecked"
                onAgain={() => Promise.resolve()}
            />,
            { locale },
        );

        expect(
            screen.getByText(w(locale, 'common.file_check.unchecked')),
        ).toBeVisible();
        expect(container).not.toHaveTextContent(/virus|danger|ভাইরাস/i);
    },
);

it('tells a doctor that a PDF is being checked, and not that the time for it is over', async () => {
    const [file] = degreePdf.files;
    renderKit(
        <OwnCredentials
            credentials={[
                {
                    ...degreePdf,
                    files: [
                        {
                            ...file!,
                            link: null,
                            openUntil: null,
                            check: 'waiting',
                        },
                    ],
                },
            ]}
        />,
    );

    expect(screen.queryByText(w('en', 'doctors.document.closed'))).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
    // oxlint-disable-next-line typescript/unbound-method
    const reload = vi.mocked(router.reload);
    reload.mockReset();
    await userEvent.click(again());
    expect(reload).toHaveBeenCalledOnce();
});

it('gives a reviewer no way to open a file that is being checked or was refused', async () => {
    const renew = vi.fn(() => Promise.resolve());
    renderKit(
        <CredentialRow
            credential={sampleCredential({
                files: [
                    sampleFile({
                        link: null,
                        askLink: null,
                        check: 'waiting',
                    }),
                    sampleFile({
                        link: null,
                        askLink: null,
                        check: 'refused',
                    }),
                ],
            })}
            onRenew={renew}
        />,
    );

    expect(screen.getAllByRole('button')).toHaveLength(1);
    expect(
        screen.getByText(w('en', 'common.file_check.refused.reader')),
    ).toBeVisible();
    await userEvent.click(again());
    expect(renew).toHaveBeenCalledOnce();
});

it.each([
    ['waiting', 'doctors_admin.file.not_yet_checked'],
    ['refused', 'doctors_admin.file.can_not_accept'],
    ['unchecked', 'doctors_admin.file.can_not_accept'],
] as const)(
    'tells the reviewer beside the choice why a document can not be accepted: %s',
    (check, words) => {
        for (const locale of ['bn', 'en'] as const) {
            const { unmount } = renderKit(
                <CredentialRow
                    credential={sampleCredential({
                        files: [
                            sampleFile({ isOpened: true }),
                            sampleFile({
                                link: null,
                                askLink: null,
                                isOpened: false,
                                check,
                            }),
                        ],
                    })}
                    onRenew={vi.fn()}
                >
                    <p>Accept</p>
                </CredentialRow>,
                { locale },
            );

            expect(screen.getByText(w(locale, words))).toBeVisible();
            // Nobody can open it, so nobody is asked to.
            expect(
                screen.queryByText(
                    w(locale, 'doctors_admin.file.not_all_opened'),
                ),
            ).toBeNull();
            unmount();
        }
    },
);

it('says nothing of it where there is nothing to decide', () => {
    renderKit(
        <CredentialRow
            credential={sampleCredential({
                files: [
                    sampleFile({ link: null, askLink: null, check: 'refused' }),
                ],
            })}
            onRenew={vi.fn()}
        />,
    );

    expect(
        screen.queryByText(w('en', 'doctors_admin.file.can_not_accept')),
    ).toBeNull();
});

it('has the player of a recording as soon as a look brings an address', async () => {
    renderKit(
        <Recording
            voice={{
                url: null,
                check: 'waiting',
                seconds: 42,
                recordedAt: '2027-01-15T05:00:00Z',
            }}
            renew={() => Promise.resolve('/sound')}
        />,
    );

    expect(
        screen.queryByRole('button', { name: w('en', 'booking.sound.listen') }),
    ).toBeNull();
    await userEvent.click(again());
    expect(
        await screen.findByRole('button', {
            name: w('en', 'booking.sound.listen'),
        }),
    ).toBeVisible();
});
