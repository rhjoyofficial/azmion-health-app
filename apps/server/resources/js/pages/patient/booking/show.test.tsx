// The page of a booking (group B): the money said before the button is the money that is sent back, a move and a cancel leave once,
// and whoever only reads sees no money that goes back and nothing to press.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import {
    alertCall,
    callNotHeld,
    cancelled,
    doctorOut,
    own,
    shared,
    show,
} from './mine-fixtures';
import BookingShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

type Callbacks = {
    onStart?: () => void;
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
    onNetworkError?: () => unknown;
    onHttpException?: (response: { status: number }) => unknown;
};

function answer(run: (callbacks: Callbacks) => void, index = 0) {
    act(() => run((post.mock.calls[index]?.[2] ?? {}) as Callbacks));
}

const cancelButton = () =>
    screen.getByRole('button', { name: 'Cancel this consult' });

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/people/p1/bookings/b1?day=2027-01-18');
});

describe.each(looks)('the page of a booking, %s, %s', (locale, theme) => {
    it.each([
        ['one that is to come', show],
        ['a cancelled one', cancelled],
        ['a call after an alert that was not held', alertCall],
        ['a call that was not held', callNotHeld],
        ['one whose doctor cannot come', doctorOut],
        ['one that was only shared', shared],
    ])('has no axe violation: %s', async (_name, props) => {
        wear(theme);
        const { container } = renderKit(<BookingShow {...props} />, { locale });

        await expectNoAxeViolations(container);
    });
});

describe.each(['bn', 'en'] as const)(
    'a call that was not held, %s',
    (locale) => {
        const link = (key: string) =>
            screen.queryByRole('link', { name: w(locale, key) });
        // The badge alone, for nobody cancelled it.
        const saysNoCancel = (container: HTMLElement) => {
            expect(
                screen.getByText(w(locale, 'booking_mine.not_held.state')),
            ).toBeVisible();
            expect(container).not.toHaveTextContent(
                locale === 'bn' ? 'বাতিল' : /cancel/i,
            );
        };

        it('says that the doctor tried, and what to do now, to whoever may know of the value', () => {
            const { container } = renderKit(<BookingShow {...alertCall} />, {
                locale,
            });

            expect(
                screen.getByText(alertCall.callNotHeld!.title),
            ).toBeVisible();
            expect(
                screen.getByText(alertCall.callNotHeld!.body!),
            ).toBeVisible();
            expect(link('booking_mine.list.book')).toHaveAttribute(
                'href',
                '/app/people/p1/book',
            );
            expect(link('booking_find.danger_line.help')).toHaveAttribute(
                'href',
                '/app/people/p1/emergency',
            );
            expect(link('booking_find.danger_line.call')).toHaveAttribute(
                'href',
                'tel:999',
            );
            expect(link('booking_mine.show.book_again')).toBeNull();
            saysNoCancel(container);
        });

        it.each([
            ['the side', callNotHeld],
            ['a reader', { ...callNotHeld, own: undefined }],
        ])('says one sentence to everybody else: %s', (_who, props) => {
            const { container } = renderKit(<BookingShow {...props} />, {
                locale,
            });

            expect(
                screen.getByText(callNotHeld.callNotHeld!.title),
            ).toBeVisible();
            expect(link('booking_find.danger_line.help')).toBeNull();
            expect(link('booking_find.danger_line.call')).toBeNull();
            saysNoCancel(container);
        });
    },
);

it('leads to the review of the consult only when the server says so', () => {
    const link = () =>
        screen.queryByRole('link', {
            name: w('en', 'booking_mine.show.review'),
        });
    const { unmount } = renderKit(<BookingShow {...show} />);
    expect(link()).toBeNull();
    unmount();

    const own = { ...show.own!, reviewUrl: '/app/consults/c1/review' };
    renderKit(<BookingShow {...show} own={own} />);
    expect(link()).toHaveAttribute('href', '/app/consults/c1/review');
});

describe('the way to the call', () => {
    it.each(['bn', 'en'] as const)('is one button, in %s', (locale) => {
        renderKit(<BookingShow {...show} />, { locale });

        expect(
            screen.getByRole('link', {
                name: w(locale, 'booking_mine.show.call'),
            }),
        ).toHaveAttribute('href', '/app/people/p1/consults/c1/call');
    });

    it.each([
        ['a cancelled one', cancelled],
        ['one that was only shared', shared],
    ])('is not there for %s', (_name, props) => {
        renderKit(<BookingShow {...props} />);

        expect(
            screen.queryByRole('link', {
                name: w('en', 'booking_mine.show.call'),
            }),
        ).not.toBeInTheDocument();
    });
});

describe('cancelling', () => {
    it('says the money before the button and in the dialog, and sends back the share that was shown', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);

        expect(
            screen.getByText('If you cancel now, you get 600৳ of 1,200৳ back.'),
        ).toBeInTheDocument();
        await user.click(cancelButton());

        const dialog = screen.getByRole('alertdialog');
        expect(dialog).toHaveTextContent('you get 600৳ of 1,200৳ back');
        await user.click(
            within(dialog).getByRole('radio', { name: /Into your wallet/ }),
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Yes, cancel it' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            '/app/people/p1/bookings/b1/cancel',
            { share_bp: 5000, refund_to: 'wallet', version: 'v7' },
        ]);
    });

    // VERIFY-13a M3: a mother read "your wallet" about the wallet of her son.
    it.each([
        [
            { who: 'helper', name: 'Karim Uddin' },
            'If you cancel now, 600৳ of 1,200৳ goes back to Karim Uddin.',
            [
                'Back the way it was paid. It can take 5 to 7 working days.',
                'Into the wallet of Karim Uddin, at once.',
            ],
        ],
        [
            { who: 'helper', name: null },
            'If you cancel now, 600৳ of 1,200৳ goes back to whoever paid.',
            [
                'Back the way it was paid. It can take 5 to 7 working days.',
                'Into the wallet of whoever paid, at once.',
            ],
        ],
    ] as const)(
        'says whose money it is when somebody else paid: %o',
        async (paidBy, words, ways) => {
            const user = userEvent.setup();
            renderKit(
                <BookingShow
                    {...show}
                    own={{ ...own, cancel: { ...own.cancel!, paidBy } }}
                />,
            );

            expect(screen.getByText(words)).toBeInTheDocument();
            await user.click(cancelButton());
            const dialog = screen.getByRole('alertdialog');
            expect(within(dialog).getAllByRole('radio')).toHaveLength(2);
            for (const name of ways) {
                expect(
                    within(dialog).getByRole('radio', { name }),
                ).toBeVisible();
            }
            expect(dialog).not.toHaveTextContent(
                /your wallet|you paid|you get/,
            );
        },
    );

    it('sends nothing twice while the first is on its way', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        const yes = screen.getByRole('button', { name: 'Yes, cancel it' });
        await user.click(yes);
        answer((callbacks) => callbacks.onStart?.());
        await user.click(yes);

        expect(post).toHaveBeenCalledTimes(1);
    });

    it.each([
        [
            'an unpaid booking',
            { shareBp: null, shareTaka: null },
            1200,
            'If it is not paid yet, there is nothing to give back.',
        ],
        [
            'a late cancel',
            { shareBp: 0, shareTaka: 0 },
            1200,
            'If you cancel now, no money comes back.',
        ],
        [
            'an early cancel',
            { shareBp: 10000, shareTaka: 1200 },
            1200,
            'If you cancel now, you get all of the fee back: 1,200৳.',
        ],
        [
            'a consult without a fee',
            { shareBp: 10000, shareTaka: 0 },
            0,
            'This consult cost nothing, so there is nothing to give back.',
        ],
    ])(
        '%s says so, asks for no way back when nothing comes back, and sends the same share',
        async (_name, share, feeTaka, words) => {
            const user = userEvent.setup();
            const asksRefundTo = (share.shareTaka ?? 0) > 0;
            renderKit(
                <BookingShow
                    {...show}
                    booking={{ ...show.booking, feeTaka }}
                    own={{
                        ...own,
                        cancel: { ...own.cancel!, ...share, asksRefundTo },
                    }}
                />,
            );
            expect(screen.getByText(words)).toBeInTheDocument();
            await user.click(cancelButton());
            const dialog = screen.getByRole('alertdialog');
            expect(within(dialog).queryAllByRole('radio')).toHaveLength(
                asksRefundTo ? 2 : 0,
            );
            await user.click(
                within(dialog).getByRole('button', { name: 'Yes, cancel it' }),
            );

            expect(post.mock.calls[0]?.[1]).toEqual({
                share_bp: share.shareBp,
                refund_to: asksRefundTo ? 'original_method' : null,
                version: 'v7',
            });
        },
    );

    it.each([
        [460, 'If you cancel now, you get 460৳ of 1,200৳ back.'],
        [0, 'If you cancel now, no money comes back.'],
    ])(
        'names the open amount that is paid from the fee first, and the sum that is left (%i)',
        (shareTaka, words) => {
            renderKit(
                <BookingShow
                    {...show}
                    own={{
                        ...own,
                        cancel: { ...own.cancel!, shareTaka, dueTaka: 40 },
                    }}
                />,
            );

            expect(screen.getByText(words, { exact: false })).toHaveTextContent(
                '40৳ of the fee pays an open amount first.',
            );
        },
    );

    it('says that it worked and puts the focus there, for the button is gone', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        await user.click(
            screen.getByRole('button', { name: 'Yes, cancel it' }),
        );
        answer((callbacks) => callbacks.onStart?.());
        rerender(<BookingShow {...cancelled} />);
        answer((callbacks) => {
            callbacks.onSuccess?.();
            callbacks.onFinish?.();
        });

        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        const said = screen.getByText('The consult is cancelled.');
        expect(said.closest('[role="status"]')).not.toBeNull();
        expect(document.activeElement).toContainElement(said);
        expect(screen.getByText('To give back: 600৳ of 1,200৳.')).toBeVisible();
    });

    it('a dead line is not called a success: it says that nobody knows, and asks again', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        await user.click(
            screen.getByRole('button', { name: 'Yes, cancel it' }),
        );
        answer((callbacks) => {
            callbacks.onStart?.();
            callbacks.onNetworkError?.();
            callbacks.onFinish?.();
        });

        expect(
            screen
                .getByText(/We do not know whether your change arrived/)
                .closest('[role="status"]'),
        ).toHaveAttribute('data-tone', 'warning');
        expect(
            screen.queryByText('The consult is cancelled.'),
        ).not.toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Look at the booking again' }),
        );
        expect(reload).toHaveBeenCalledTimes(1);
    });

    // WALK-W12A-3, 3: Inertia keeps the place of a reload, also when another page comes (the sign-in page).
    it.each([
        ['patient/auth/sign-in', 1],
        ['test', 0],
    ])('opens %s after "look" at its own place', async (component, times) => {
        const user = userEvent.setup();
        const scrollTo = vi
            .spyOn(window, 'scrollTo')
            .mockImplementation(() => {});
        renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        await user.click(
            screen.getByRole('button', { name: 'Yes, cancel it' }),
        );
        answer((callbacks) => {
            callbacks.onStart?.();
            callbacks.onNetworkError?.();
            callbacks.onFinish?.();
        });
        await user.click(
            screen.getByRole('button', { name: 'Look at the booking again' }),
        );
        scrollTo.mockClear();
        act(() =>
            reload.mock.lastCall?.[0]?.onSuccess?.({ component } as never),
        );

        expect(scrollTo).toHaveBeenCalledTimes(times);
        scrollTo.mockRestore();
    });

    it('a server that failed keeps the page, says that nobody knows, and asks again', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        await user.click(
            screen.getByRole('button', { name: 'Yes, cancel it' }),
        );
        let taken: unknown;
        answer((callbacks) => {
            callbacks.onStart?.();
            taken = callbacks.onHttpException?.({ status: 500 });
            callbacks.onFinish?.();
        });

        expect(taken).toBe(false);
        expect(screen.queryByRole('alert')).toBeNull();
        expect(
            screen
                .getByText(w('en', 'booking_mine.lost.failed'))
                .closest('[role="status"]'),
        ).toHaveAttribute('data-tone', 'warning');
        await user.click(
            screen.getByRole('button', { name: 'Look at the booking again' }),
        );
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('a refusal stands at the top in its own words, and has the focus', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        await user.click(
            screen.getByRole('button', { name: 'Yes, cancel it' }),
        );
        answer((callbacks) => {
            callbacks.onStart?.();
            callbacks.onError?.({
                form: 'Less comes back now than was shown.',
            });
            callbacks.onFinish?.();
        });

        const said = screen.getByRole('alert');
        expect(said).toHaveTextContent('Less comes back now than was shown.');
        expect(document.activeElement).toContainElement(said);
    });

    it('a page that was started again because the save was stale says so', () => {
        signedIn({ errors: { stale_write: 'Someone else changed this.' } });
        renderKit(<BookingShow {...show} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Someone else changed this.',
        );
    });

    it('makes no empty box when the page was open too long', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);
        await user.click(cancelButton());
        await user.click(
            screen.getByRole('button', { name: 'Yes, cancel it' }),
        );
        answer((callbacks) => {
            callbacks.onStart?.();
            callbacks.onError?.({ expired: '' });
            callbacks.onFinish?.();
        });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    // WALK-W12A-4, 1: "Let this time go" on an old page. The paid consult opened, and not a word said why.
    it('says why a time was not let go, and what a cancel gives back now', () => {
        signedIn({ errors: { let_go: 'It was already paid.' } });
        const view = renderKit(<BookingShow {...show} />);

        const said = screen.getByRole('alert');
        expect(said).toHaveTextContent(
            'It was already paid.If you cancel now, you get 600৳ of 1,200৳ back.',
        );
        expect(document.activeElement).toContainElement(said);

        // The consult has begun: nothing can be cancelled, and nothing is said about it.
        view.rerender(<BookingShow {...show} own={{ ...own, cancel: null }} />);
        expect(screen.getByRole('alert')).toHaveTextContent(
            /^(Error: )?It was already paid\.$/,
        );
    });

    it('leaves the refusal of the form for the doctor to the form', () => {
        signedIn({ errors: { form: 'The consult has begun.' } });
        renderKit(<BookingShow {...show} />);

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});

describe('moving', () => {
    it('says how often and until when, asks once more with the new time, and sends that time once', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...show} />);

        expect(
            screen.getByText(/You can change the time 2 more times, until/),
        ).toHaveTextContent('17/01/2027');
        const open = screen.getByRole('button', {
            name: 'Change to this time',
        });
        expect(open).toBeDisabled();
        await user.click(screen.getByRole('button', { name: /11:00/ }));
        await user.click(open);
        const dialog = screen.getByRole('alertdialog');
        expect(dialog).toHaveTextContent('Monday 18/01/2027');
        expect(dialog).toHaveTextContent('11:00');
        await user.click(
            within(dialog).getByRole('button', { name: 'Yes, change it' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            '/app/people/p1/bookings/b1/move',
            { slot_id: 's2', version: 'v7' },
        ]);
    });

    it('forgets a picked time that the new day does not have', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<BookingShow {...show} />);
        await user.click(screen.getByRole('button', { name: /11:00/ }));
        await user.click(screen.getByRole('button', { name: /Tue.*19\/01/ }));
        expect(get.mock.calls[0]?.slice(0, 2)).toEqual([
            '/app/people/p1/bookings/b1',
            { day: '2027-01-19' },
        ]);
        rerender(
            <BookingShow
                {...show}
                own={{
                    ...own,
                    move: {
                        ...own.move!,
                        day: '2027-01-19',
                        times: [
                            {
                                id: 's9',
                                startsAt: '2027-01-19T04:00:00Z',
                                endsAt: '2027-01-19T04:30:00Z',
                                modes: ['video'],
                            },
                        ],
                    },
                }}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'Change to this time' }),
        ).toBeDisabled();
    });

    it.each([
        ['no move is left', 0],
        ['it is too late', 1],
    ])('says why there is no other time when %s', (_name, movesLeft) => {
        renderKit(
            <BookingShow
                {...show}
                own={{
                    ...own,
                    move: {
                        ...own.move!,
                        url: null,
                        movesLeft,
                        days: [],
                        times: [],
                    },
                }}
            />,
        );

        expect(
            screen.queryByRole('group', { name: 'Day' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Change to this time' }),
        ).not.toBeInTheDocument();
    });
});

describe('a doctor who cannot come', () => {
    it('offers both ways on and says that all of the fee comes back', async () => {
        const user = userEvent.setup();
        renderKit(<BookingShow {...doctorOut} />);

        expect(
            screen.getByText('Your doctor cannot come at this time'),
        ).toBeVisible();
        expect(
            screen.getByText(
                /When it is cancelled you get all of the fee back/,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'If you cancel now, you get all of the fee back: 1,200৳.',
            ),
        ).toBeInTheDocument();
        expect(screen.getByText(/This change does not count/)).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Choose another time' }),
        ).toHaveAttribute('href', '#another-time');
        await user.click(
            screen.getAllByRole('button', { name: 'Cancel this consult' })[0]!,
        );
        expect(screen.getByRole('alertdialog')).toBeInTheDocument();
    });

    it('promises the fee to the one who paid it, not to whoever reads', () => {
        renderKit(
            <BookingShow
                {...doctorOut}
                own={{
                    ...doctorOut.own!,
                    cancel: {
                        ...doctorOut.own!.cancel!,
                        paidBy: { who: 'helper', name: 'Karim Uddin' },
                    },
                }}
            />,
        );

        expect(
            screen.getByText(
                /When it is cancelled, all of the fee goes back to whoever paid/,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'If you cancel now, all of the fee goes back to Karim Uddin: 1,200৳.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/you get/)).not.toBeInTheDocument();
    });

    it('tells a reader the plain fact, without money or a button', () => {
        renderKit(<BookingShow {...shared} doctorCannotCome />);

        expect(
            screen.getByText('Your doctor cannot come at this time'),
        ).toBeVisible();
        expect(screen.queryByText(/fee back/)).not.toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });
});

it('goes on saying that money for it is looked at when the kept time is over', () => {
    renderKit(
        <BookingShow
            {...show}
            booking={{ ...show.booking, status: 'expired' }}
            own={{
                ...own,
                cancel: null,
                move: null,
                checkedUntil: '2027-01-16T06:00:00Z',
            }}
        />,
    );

    expect(screen.getByText(/by 16\/01\/2027 12:00/)).toHaveTextContent(
        /Do not pay again/,
    );
});

it('a reader sees when and with whom, and nothing to change', () => {
    renderKit(<BookingShow {...shared} />);
    const main = within(screen.getByRole('main'));

    expect(main.getByText('BK-27-0000123')).toBeVisible();
    expect(main.getByText(/Sunday/)).toHaveTextContent('17/01/2027');
    expect(main.queryAllByRole('button')).toHaveLength(0);
    expect(main.queryByText(/booked it/)).not.toBeInTheDocument();
});

it('shows what was told to the doctor, and the consent', () => {
    renderKit(<BookingShow {...show} />);

    expect(screen.getByRole('textbox', { name: /What is wrong/ })).toHaveValue(
        'দুই দিন ধরে জ্বর',
    );
    expect(
        screen.getByText('Consent to a consult by video or phone'),
    ).toBeInTheDocument();
});

it('shows for whom it acts, and why the form is closed to a caregiver with an older agreement', () => {
    renderKit(
        <BookingShow
            {...show}
            barName="Nusrat Jahan"
            own={{
                ...own,
                intake: null,
                voice: null,
                formClosed: 'The form is closed to you.',
            }}
        />,
    );

    expect(screen.getByText(/Nusrat Jahan/)).toBeVisible();
    expect(screen.getByText('The form is closed to you.')).toBeVisible();
    expect(
        screen.queryByRole('textbox', { name: /What is wrong/ }),
    ).not.toBeInTheDocument();
});

it('shows the rules of this booking and who did what', () => {
    renderKit(
        <BookingShow
            {...show}
            own={{
                ...own,
                bookedBy: { who: 'helper', name: 'Karim' },
                movedBy: { who: 'office', name: null },
            }}
            earlier={[
                {
                    from: '2027-01-16T03:00:00Z',
                    to: '2027-01-17T03:00:00Z',
                    movedAt: '2027-01-14T03:00:00Z',
                    doctorCouldNotCome: true,
                },
            ]}
        />,
    );

    expect(screen.getByText(/at least 24 hours before/)).toBeVisible();
    expect(screen.getByText('Later than that: 50% comes back.')).toBeVisible();
    expect(screen.getByText(/In the last 2 hours/)).toBeVisible();
    expect(screen.getByText('Karim booked it.')).toBeVisible();
    expect(screen.getByText('Our office changed the time.')).toBeVisible();
    expect(screen.getByText(/The doctor could not come/)).toBeVisible();
});

it('shows the rules of the line, and none about hours before a start, for "a doctor now"', () => {
    renderKit(
        <BookingShow
            {...show}
            own={{
                ...own,
                rules: {
                    ...own.rules,
                    line: {
                        beforeDoctorBp: 10000,
                        afterDoctorBp: 5000,
                        noDoctorBp: 10000,
                    },
                },
            }}
        />,
    );

    expect(
        screen.getByText(
            'Before a doctor takes you: all of the fee comes back.',
        ),
    ).toBeVisible();
    expect(
        screen.getByText('After a doctor has taken you: 50% comes back.'),
    ).toBeVisible();
    expect(screen.queryByText(/hours before/)).not.toBeInTheDocument();
    expect(screen.queryByText(/can be changed/)).not.toBeInTheDocument();
});

it('says to a helper who may not join the call that somebody else has to', () => {
    renderKit(
        <BookingShow
            {...show}
            own={{
                ...own,
                callUrl: null,
                callClosed: 'You may not join this call.',
            }}
        />,
    );

    expect(screen.getByText('You may not join this call.')).toBeVisible();
    expect(
        screen.queryByRole('link', { name: 'Go to the call' }),
    ).not.toBeInTheDocument();
});

it('leads whoever stands in the line for a doctor to the waiting page', () => {
    const queue = '/app/people/p1/bookings/b1/queue';
    const open = () =>
        screen.queryByRole('link', {
            name: w('en', 'booking_mine.wait.open'),
        });
    const { unmount } = renderKit(<BookingShow {...show} />);

    expect(open()).toBeNull();
    unmount();
    renderKit(<BookingShow {...show} own={{ ...own, waitUrl: queue }} />);
    expect(open()).toHaveAttribute('href', queue);
});
