// One patient of the doctor (plan-WP-12 decisions 6, 24 and 27, group D): the answers in the language of
// the page, the recording that is fetched only on play, and what is said when there is nothing.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import ConsoleBooking from './show';
import { onePatient } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } });
});

const listen = (locale: 'bn' | 'en' = 'en') =>
    screen.getByRole('button', { name: w(locale, 'booking.sound.listen') });

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'one patient, %s',
    (_name, { locale, theme }) => {
        it('shows what was written and said, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(
                <ConsoleBooking {...onePatient} />,
                { locale },
            );

            expect(listen(locale)).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('one patient', () => {
    it.each([
        ['en', 'Since when?', 'A few days', 'No answer'],
        ['bn', 'কত দিন ধরে?', 'কয়েক দিন', 'উত্তর নেই'],
    ] as const)(
        'reads the questions in %s',
        (locale, question, answer, none) => {
            renderKit(<ConsoleBooking {...onePatient} />, { locale });

            expect(screen.getByText(question)).toBeInTheDocument();
            expect(screen.getByText(answer)).toBeInTheDocument();
            expect(screen.getByText(none)).toBeInTheDocument();
        },
    );

    it.each(['bn', 'en'] as const)(
        'leads to the call when there is one, in %s',
        (locale) => {
            const link = () =>
                screen.queryByRole('link', {
                    name: w(locale, 'booking_office.own.call'),
                });
            const { unmount } = renderKit(<ConsoleBooking {...onePatient} />, {
                locale,
            });
            expect(link()).toHaveAttribute('href', '/console/consults/c1/call');
            unmount();

            renderKit(<ConsoleBooking {...onePatient} callUrl={null} />, {
                locale,
            });
            expect(link()).not.toBeInTheDocument();
        },
    );

    it('takes the note of the doctor once, after the consult', async () => {
        const url = '/console/consults/c1/feedback';
        const note = () =>
            screen.queryByRole('textbox', {
                name: /^Anything to tell us about this consult/,
            });
        const { unmount } = renderKit(<ConsoleBooking {...onePatient} />);
        expect(note()).toBeNull();
        unmount();

        const { unmount: close } = renderKit(
            <ConsoleBooking {...onePatient} note={{ isSent: false, url }} />,
        );
        const user = userEvent.setup();
        const send = screen.getByRole('button', { name: 'Send the note' });
        await user.click(send);
        expect(post).not.toHaveBeenCalled();
        await user.type(note()!, 'The line broke.');
        await user.click(send);
        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            url,
            { body: 'The line broke.' },
        ]);
        close();

        renderKit(
            <ConsoleBooking {...onePatient} note={{ isSent: true, url }} />,
        );
        expect(note()).toBeNull();
        expect(screen.getByText('We have your note.')).toBeInTheDocument();
    });

    it('keeps the name of the patient out of the title', () => {
        renderKit(<ConsoleBooking {...onePatient} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            /^One patient$/,
        );
    });

    it('fetches no sound before "Listen", and takes a new link by itself when the old one is over', async () => {
        const fetched = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(new Response('', { status: 403 }))
            .mockResolvedValue(new Response('', { status: 404 }));
        vi.stubGlobal('fetch', fetched);
        reload.mockImplementation((options) => {
            const { onSuccess, onFinish } = options as unknown as {
                onSuccess: (page: unknown) => void;
                onFinish: () => void;
            };
            onSuccess({
                props: { voice: { ...onePatient.voice, url: '/new-link' } },
            });
            onFinish();
        });
        renderKit(<ConsoleBooking {...onePatient} />);

        expect(fetched).not.toHaveBeenCalled();
        expect(document.querySelector('audio')).toBeNull();
        await userEvent.click(listen());

        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'booking.sound.gone'),
        );
        expect(fetched.mock.calls.map(([url]) => url)).toEqual([
            onePatient.voice?.url,
            '/new-link',
        ]);
        expect(reload.mock.lastCall?.[0]).toMatchObject({ only: ['voice'] });
        vi.unstubAllGlobals();
    });

    it.each([
        [true, /has written nothing yet/],
        [false, /^The patient has written nothing\.$/],
    ] as const)('says that nothing came, still possible: %s', (still, line) => {
        renderKit(
            <ConsoleBooking
                {...onePatient}
                patientCanWrite={still}
                questions={[]}
                answers={[]}
                voice={null}
            />,
        );

        expect(screen.getByText(line)).toBeInTheDocument();
        expect(screen.getByText('There is no recording.')).toBeInTheDocument();
    });
});

it('says who sent the patient and why, and nothing of it without a referral', () => {
    const { rerender } = renderKit(
        <ConsoleBooking
            {...onePatient}
            referral={{
                kind: 'second_opinion',
                from: 'Dr. Farhana Haque',
                reason: 'Pain in the chest on the stairs.',
                askedAt: '2027-01-15T06:00:00Z',
            }}
        />,
    );
    expect(screen.getByText('Comes for a second opinion')).toBeVisible();
    expect(screen.getByText('Pain in the chest on the stairs.')).toBeVisible();
    expect(screen.getByText(/Dr\. Farhana Haque/)).toBeVisible();

    rerender(<ConsoleBooking {...onePatient} />);
    expect(screen.queryByText('Comes for a second opinion')).toBeNull();
});
