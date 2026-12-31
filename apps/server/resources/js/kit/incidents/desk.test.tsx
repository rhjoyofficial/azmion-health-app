// AD-29, the incidents (plan-WP-24 decisions 16 and 17), in the admin panel and in the console.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import AdminList from '@/pages/admin/incidents/list';
import AdminOne from '@/pages/admin/incidents/one';
import ConsoleList from '@/pages/console/incidents/list';
import ConsoleOne from '@/pages/console/incidents/one';
import { incidentList, incidentOne } from '@/kit/test/incident-samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string, values = {}) =>
    w('en', `incident_desk.${key}`, values);
const button = (key: string) =>
    screen.queryByRole('button', { name: word(key) });
const sent = () => post.mock.lastCall?.slice(0, 2);
const FULL = incidentOne(
    { investigator: 'Lina Lead', isMine: true, state: 'investigating' },
    { action: '/a/action', note: '/a/note' },
);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Lina Lead' } } }, '/admin/incidents');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the incidents, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['the list', () => <AdminList {...incidentList()} />],
            [
                'the list of a supervisor',
                () => <ConsoleList {...incidentList()} />,
            ],
            ['one', () => <AdminOne {...FULL} />],
            ['one for a supervisor', () => <ConsoleOne {...FULL} />],
        ])('is axe clean: %s', async (_what, page) => {
            applyTheme(theme);
            const { container } = renderKit(page(), { locale });
            await expectNoAxeViolations(container);
        });
    },
);

describe('the list', () => {
    it('says who has it and that one person reported and closed it', () => {
        renderKit(<AdminList {...incidentList()} />);
        expect(
            screen.getAllByRole('link', { name: 'IN-2027-000012' })[0],
        ).toHaveAttribute('href', '/admin/incidents/i-1');
        expect(screen.getAllByText(word('nobody')).length).toBeGreaterThan(0);
        expect(screen.getAllByText(word('self_closed'))).toHaveLength(1);
    });
});

describe('one incident', () => {
    it('is taken with the version that was shown', async () => {
        renderKit(<AdminOne {...incidentOne({}, { take: '/a/take' })} />);
        await userEvent.click(
            screen.getByRole('button', { name: word('take') }),
        );
        expect(sent()).toEqual(['/a/take', { version: 'W/"v1"' }]);
    });

    it('offers only what the server says is a step', () => {
        renderKit(<AdminOne {...incidentOne({ state: 'closed' })} />);
        for (const step of [
            'take',
            'take_over',
            'note_save',
            'action_save',
            'close',
            'again',
            'raise',
        ]) {
            expect(button(step)).toBeNull();
        }
        expect(screen.getByText(word('is_closed'))).toBeVisible();
    });

    it('asks for the cause and for what was done, and sends both', async () => {
        renderKit(<AdminOne {...FULL} />);
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(word('cause'), 'u'),
            }),
            'Two papers on one desk',
        );
        await userEvent.click(
            screen.getByRole('button', { name: word('action_save') }),
        );
        expect(post).not.toHaveBeenCalled();
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(word('actions').replace('?', ''), 'u'),
            }),
            'A tray for each',
        );
        await userEvent.click(
            screen.getByRole('button', { name: word('action_save') }),
        );
        expect(sent()).toEqual([
            '/a/action',
            {
                version: 'W/"v1"',
                cause: 'Two papers on one desk',
                actions: 'A tray for each',
            },
        ]);
    });

    it('is said to be worse with a choice and a reason, and the first word stays readable', async () => {
        renderKit(
            <AdminOne
                {...incidentOne(
                    {
                        severity: 'moderate',
                        worse: ['severe', 'death'],
                        events: [
                            {
                                id: 'e-1',
                                from: 'reported',
                                to: 'reported',
                                by: 'Lina Lead',
                                at: '2027-01-15T06:00:00Z',
                                note: 'It was more than it seemed.',
                                worse: { from: 'low', to: 'moderate' },
                            },
                        ],
                    },
                    { raise: '/a/raise' },
                )}
            />,
        );
        expect(
            screen.getByText(
                word('worse_from_to', {
                    from: w('en', 'incident.severity.low'),
                    to: w('en', 'incident.severity.moderate'),
                }),
            ),
        ).toBeVisible();
        const save = () =>
            userEvent.click(
                screen.getByRole('button', { name: word('raise') }),
            );
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(word('raise_why').split('?')[0], 'u'),
            }),
            'The patient died on Thursday.',
        );
        await save();
        expect(post).not.toHaveBeenCalled();
        await userEvent.click(
            screen.getByRole('radio', {
                name: w('en', 'incident.severity.death'),
            }),
        );
        await save();
        expect(sent()).toEqual([
            '/a/raise',
            {
                version: 'W/"v1"',
                note: 'The patient died on Thursday.',
                severity: 'death',
            },
        ]);
    });

    it('names each step of the history, and shows no link to a record', () => {
        const step = (
            id: string,
            from: string,
            to: string,
            note: string | null,
        ) => ({
            id,
            from,
            to,
            by: 'Lina Lead',
            at: '2027-01-15T06:00:00Z',
            note,
            worse: null,
        });
        const { container } = renderKit(
            <AdminOne
                {...incidentOne({
                    events: [
                        ...incidentOne().events,
                        step('e-2', 'reported', 'investigating', null),
                        step(
                            'e-3',
                            'investigating',
                            'investigating',
                            'The pharmacy was asked.',
                        ),
                        step(
                            'e-4',
                            'investigating',
                            'action_taken',
                            'Why and what',
                        ),
                        step('e-5', 'action_taken', 'closed', null),
                        step('e-6', 'closed', 'investigating', 'Once more'),
                    ],
                })}
            />,
        );
        const lines = [
            ...container.querySelectorAll('ol > li > span:first-child'),
        ].map((one) => one.textContent);
        expect(lines).toEqual(
            [
                'reported',
                'taken',
                'note',
                'action_taken',
                'closed',
                'again',
            ].map((key) => word(`event.${key}`)),
        );
        expect(
            container.querySelector(
                'a[href*="people"], a[href*="prescription"]',
            ),
        ).toBeNull();
    });
});
