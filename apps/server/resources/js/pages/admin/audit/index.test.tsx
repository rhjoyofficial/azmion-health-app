// The audit log (plan-WP-24 decision 18): a time first, a search by POST, a thing of a patient as its kind and id alone, and a reason of
// the medical lead that never stays on the page. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import AuditLog from './index';
import RecordingViews from './recordings';
import { auditPage, auditRow, viewsPage } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const go = () => screen.getByRole('button', { name: 'Search' });
const field = (name: RegExp) => screen.getByLabelText(name);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/audit');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'audit log, %s',
    (_name, look) => {
        it.each([
            ['the list', <AuditLog key="1" {...auditPage()} />],
            [
                'time missing, with a reason asked',
                <AuditLog
                    key="2"
                    {...auditPage({
                        rows: null,
                        asked: null,
                        needsReason: true,
                    })}
                />,
            ],
            [
                'looks at recordings',
                <RecordingViews key="3" {...viewsPage()} />,
            ],
        ])(
            'has no axe violation, %s',
            async (_what, page) => {
                applyTheme(look.theme);
                const { container } = renderKit(page, { locale: look.locale });

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

it('asks for a time before it shows anything', async () => {
    const user = userEvent.setup();
    renderKit(<AuditLog {...auditPage({ rows: null, asked: null })} />);

    expect(screen.getByText('Choose a time first')).toBeVisible();
    await user.click(go());
    expect(post).not.toHaveBeenCalled();
    expect(field(/^First day/)).toBeInvalid();
    expect(field(/^Last day/)).toBeInvalid();
});

it('sends the search in the body of a POST', async () => {
    const user = userEvent.setup();
    renderKit(<AuditLog {...auditPage({ rows: null, asked: null })} />);
    await user.type(field(/^First day/), '01/01/2027');
    await user.type(field(/^Last day/), '31/01/2027');
    await user.selectOptions(field(/^Who did it/), 'Ada Admin');
    await user.type(field(/^Kind of action/), 'setting.changed');
    await user.click(go());

    expect(post).toHaveBeenCalledWith(
        '/admin/audit/search',
        {
            from: '2027-01-01',
            to: '2027-01-31',
            actor: 'u-9',
            action: 'setting.changed',
            kind: null,
            id: null,
        },
        expect.any(Object),
    );
});

it('shows a thing of a patient by its kind and id, and a person by the kind alone', () => {
    renderKit(<AuditLog {...auditPage()} />);
    const [office, patient, person] = within(
        screen.getByRole('list', { name: 'What was done' }),
    ).getAllByRole('listitem');

    expect(office).toHaveTextContent('Nadia Office');
    expect(office).toHaveTextContent('The new price list');
    expect(office).toHaveTextContent('old');
    expect(patient).toHaveTextContent('A patient');
    expect(patient).toHaveTextContent('Booking');
    expect(patient).toHaveTextContent('0194b3a0-0000-7000-8000-0000000000b2');
    expect(person).toHaveTextContent('A person');
    expect(
        within(person!).queryByRole('button', { name: /this thing/ }),
    ).toBeNull();
});

it('says that a reason was written when its words stay out', () => {
    const page = auditPage();
    page.rows!.data = [auditRow({ reason: null, hasReason: true })];
    renderKit(<AuditLog {...page} />);

    expect(screen.getByText(/It was written, but/)).toBeVisible();
});

it('takes who, the action and the thing of a row into the form', async () => {
    const user = userEvent.setup();
    renderKit(<AuditLog {...auditPage()} />);
    await user.click(
        screen.getByRole('button', { name: 'Only what Nadia Office did' }),
    );
    await user.click(
        screen.getByRole('button', { name: 'Only the action setting.changed' }),
    );
    await user.click(
        screen.getByRole('button', { name: /^Only this thing: Setting/ }),
    );

    expect(field(/^Who did it/)).toHaveDisplayValue('Nadia Office');
    expect(field(/^Kind of action/)).toHaveValue('setting.changed');
    expect(field(/^Kind of thing/)).toHaveValue('settings');
    expect(field(/^ID of the thing/)).toHaveValue(
        '0194b3a0-0000-7000-8000-0000000000b1',
    );
    expect(post).not.toHaveBeenCalled();
    expect(go()).toHaveFocus();
    // The list below is still the old one: the page says so.
    expect(
        screen.getByText('Filled in above. Press Search to see only that.'),
    ).toBeVisible();
});

it('asks the medical lead for a reason, and keeps none of it', async () => {
    const user = userEvent.setup();
    const { rerender } = renderKit(
        <AuditLog {...auditPage({ needsReason: true })} />,
    );
    await user.click(go());
    expect(post).not.toHaveBeenCalled();
    await user.type(field(/^Why do you need/), 'A question of the authority');
    await user.click(go());
    expect(post.mock.calls[0]?.[1]).toMatchObject({
        reason: 'A question of the authority',
    });

    setAdminPage('/admin/audit?search=0193-a');
    rerender(<AuditLog {...auditPage({ needsReason: true })} />);
    expect(field(/^Why do you need/)).toHaveValue('');
});

it('says that a search is over, and that nothing was found', () => {
    const { rerender } = renderKit(
        <AuditLog {...auditPage({ rows: null, asked: null, isOver: true })} />,
    );
    expect(screen.getByText('This search is over')).toBeVisible();

    rerender(
        <AuditLog
            {...auditPage({
                rows: {
                    data: [],
                    meta: { limit: 50, has_more: false, next_cursor: null },
                    links: { next: null },
                },
            })}
        />,
    );
    expect(screen.getByText('Nothing found')).toBeVisible();
});

it('says who looked how often, on which basis, and what no decision followed', () => {
    renderKit(<RecordingViews {...viewsPage()} />);

    expect(screen.getByText('Nadia Office · A complaint')).toBeVisible();
    expect(screen.getByText('Looks: 4, recordings: 2')).toBeVisible();
    expect(screen.getByText('Without a decision afterwards: 3')).toBeVisible();
    expect(screen.getByRole('link', { name: 'More rows' })).toHaveAttribute(
        'href',
        '/admin/recording-views?month=2027-01&page=2',
    );
});

it('says when nobody looked', () => {
    renderKit(
        <RecordingViews
            {...viewsPage({ rows: { data: [] }, moreUrl: null })}
        />,
    );

    expect(screen.getByText(/^Nobody of the staff/)).toBeVisible();
});
