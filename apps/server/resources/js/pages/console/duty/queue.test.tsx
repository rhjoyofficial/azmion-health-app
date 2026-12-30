// The whole line for the supervisor (plan-WP-12 decisions 40 and 41, group G): four looks axe clean, the rows, and the three things a
// supervisor does by hand, each with a reason.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import DutyLine from './queue';
import { hasDoctor, isAsked, line, waits } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
type Options = {
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};
const lastPost = () => post.mock.lastCall?.[2] as unknown as Options;
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const REASON = 'The doctor lost the line';

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        { auth: { user: { name: 'Shift Leader' } } },
        '/console/duty/queue',
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the whole line, %s',
    (_name, { locale, theme }) => {
        it('shows the patients, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<DutyLine {...line} />, { locale });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'duty_desk.line.title'),
                }),
            ).toBeInTheDocument();
            expect(screen.getAllByRole('article')).toHaveLength(3);
            await expectNoAxeViolations(container);
        });
    },
);

it('says of each patient where they stand, and offers only what can be done', () => {
    renderKit(<DutyLine {...line} />);
    const [first, second, third] = screen.getAllByRole('article');

    expect(within(first).getByText('Stands first')).toBeInTheDocument();
    expect(within(first).getByText('You need to look')).toBeInTheDocument();
    expect(within(first).getAllByRole('button')).toHaveLength(1);
    expect(
        within(second).getByText('Patient without a name'),
    ).toBeInTheDocument();
    expect(within(second).getByText(/With Dr\. Three since/)).toBeVisible();
    expect(within(second).getAllByRole('button')).toHaveLength(2);
    expect(within(third).getByText('Asked: Dr. Four')).toBeInTheDocument();
    expect(within(third).queryByRole('button')).toBeNull();
});

it('says when no doctor is free, in place of the button', () => {
    renderKit(<DutyLine {...line} rows={[{ ...waits, offerTo: [] }]} />);
    expect(screen.getByText('No doctor is free now.')).toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: /Offer to a doctor/ }),
    ).toBeNull();
});

it('sends an offer with the chosen doctor and the reason', async () => {
    renderKit(<DutyLine {...line} />);
    await press('Offer to a doctor: Rahima Begum');
    const dialog = screen.getByRole('alertdialog');
    const send = within(dialog).getByRole('button', { name: 'Send the offer' });
    expect(send).toBeDisabled();
    await userEvent.type(
        within(dialog).getByRole('textbox', { name: /Reason/ }),
        REASON,
    );
    await userEvent.click(send);
    expect(within(dialog).getByText('Choose a doctor.')).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();

    await userEvent.selectOptions(
        within(dialog).getByRole('combobox', { name: /Doctor/ }),
        'd-2',
    );
    await userEvent.click(send);
    expect(post.mock.lastCall?.slice(0, 2)).toEqual([
        waits.offerUrl,
        { reason: REASON, doctor_id: 'd-2' },
    ]);
    act(() => {
        lastPost().onSuccess?.();
        lastPost().onFinish?.();
    });
    expect(screen.queryByRole('alertdialog')).toBeNull();
});

it.each([
    ['Back into the line', 'Put back', hasDoctor.backUrl],
    [
        'Did not take place',
        'End it and give the money back',
        hasDoctor.notTakenPlaceUrl,
    ],
])('asks for a reason before "%s"', async (name, confirm, url) => {
    renderKit(<DutyLine {...line} rows={[hasDoctor]} />);
    await press(`${name}: Patient without a name`);
    const dialog = screen.getByRole('alertdialog');
    expect(within(dialog).queryByRole('combobox')).toBeNull();
    await userEvent.type(within(dialog).getByRole('textbox'), REASON);
    await userEvent.click(
        within(dialog).getByRole('button', { name: confirm }),
    );

    expect(post.mock.lastCall?.slice(0, 2)).toEqual([url, { reason: REASON }]);
    act(() => {
        lastPost().onError?.({ form: 'This patient has moved on.' });
        lastPost().onFinish?.();
    });
    expect(screen.queryByRole('alertdialog')).toBeNull();
    expect(screen.getByRole('alert')).toHaveTextContent(
        'This patient has moved on.',
    );
});

it('keeps the window and the words when the page was open too long', async () => {
    renderKit(<DutyLine {...line} rows={[hasDoctor]} />);
    await press('Back into the line: Patient without a name');
    await userEvent.type(screen.getByRole('textbox'), REASON);
    await press('Put back');
    act(() => {
        lastPost().onError?.({ expired: 'expired' });
        lastPost().onFinish?.();
    });

    expect(screen.getByRole('textbox')).toHaveValue(REASON);
});

it('leads to the next patients, and from there back to the start', () => {
    const view = renderKit(<DutyLine {...line} />);
    expect(screen.getByRole('link', { name: 'Next patients' })).toHaveAttribute(
        'href',
        line.nextUrl,
    );
    expect(
        screen.queryByRole('link', { name: 'To the start of the line' }),
    ).toBeNull();
    view.unmount();
    setPageProps({}, '/console/duty/queue?cursor=c2');
    renderKit(<DutyLine {...line} rows={[isAsked]} nextUrl={null} />);

    expect(
        screen.getByRole('link', { name: 'To the start of the line' }),
    ).toHaveAttribute('href', '/console/duty/queue');
    expect(screen.queryByRole('link', { name: 'Next patients' })).toBeNull();
});

it('says that nobody waits', () => {
    renderKit(<DutyLine {...line} rows={[]} nextUrl={null} />);
    expect(screen.getByText('Nobody is in the line')).toBeInTheDocument();
});
