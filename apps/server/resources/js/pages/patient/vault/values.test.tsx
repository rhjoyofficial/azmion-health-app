// The measured values (plan-WP-18 decisions 25, 26, 29 and 36): the marks in words, the form that sends what was typed, and the answer
// to a save that says at once whether a doctor was asked or none is there.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import {
    alertPage,
    glucose,
    history,
    homeForm,
    patientAlert,
    potassium,
    reportForm,
    values,
} from '@/kit/test/vault-value-pages';
import AlertPage from './alert';
import ValueHistory from './value-history';
import Values from './values';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const vault = '/app/people/p1/vault';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, `${vault}/values`);
});

describe.each(looks)('the pages of the values, %s, %s', (locale, theme) => {
    it.each([
        ['the values', <Values key="1" {...values} />],
        [
            'after a save without a doctor',
            <Values
                key="2"
                {...values}
                saved={{
                    count: 1,
                    alert: 'escalated',
                    warnings: [],
                    emergency: patientAlert,
                }}
            />,
        ],
        ['one kind', <ValueHistory key="3" {...history} />],
        ['the message', <AlertPage key="4" {...alertPage} />],
    ])('have no axe violation: %s', async (_name, page) => {
        wear(theme);
        const { container } = renderKit(page, { locale });
        await expectNoAxeViolations(container);
    });
});

describe('the latest values', () => {
    it('marks a dangerous value in words, with or without an alert', () => {
        renderKit(<Values {...values} />);
        const [first, second] = within(
            screen.getByRole('list', { name: 'Latest values' }),
        ).getAllByRole('listitem');

        expect(first).toHaveTextContent('6.80 mmol/L');
        expect(first).toHaveTextContent('Dangerous value');
        expect(first).toHaveTextContent('Outside the range');
        expect(first).toHaveTextContent(
            'Normal range on the report: 3.5 to 5.1',
        );
        expect(first).toHaveTextContent('Copied from a report');
        expect(second).not.toHaveTextContent('Dangerous value');
        expect(second).not.toHaveTextContent('Normal range');
        expect(second).toHaveTextContent('Measured at home');
    });

    it('shows the words of the danger check beside the value', () => {
        renderKit(
            <Values
                {...values}
                values={[
                    {
                        ...potassium,
                        warning: 'No doctor was told about this value.',
                    },
                    glucose,
                ]}
            />,
        );

        expect(
            screen.getByText('No doctor was told about this value.'),
        ).toBeInTheDocument();
    });

    it('has no form for a reader who may not type', () => {
        renderKit(<Values {...values} form={null} />);
        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
    });

    it('says that it is not open yet before anything is typed', () => {
        renderKit(<Values {...values} form={{ ...homeForm, isOpen: false }} />);

        expect(screen.getByText('Not open yet')).toBeInTheDocument();
        expect(screen.queryByRole('textbox')).toBeNull();
    });

    it('leads to the message while no doctor has answered', () => {
        renderKit(<Values {...values} alertUrl={`${vault}/alerts/a1`} />);

        expect(
            screen.getByRole('link', { name: 'Open the message' }),
        ).toHaveAttribute('href', `${vault}/alerts/a1`);
    });
});

describe('the form', () => {
    it('sends only what was typed, as it was typed, with the time of the server', async () => {
        renderKit(<Values {...values} />);
        await userEvent.type(
            screen.getByLabelText('Glucose (mmol/L)'),
            ' ১২.৫0 ',
        );
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            `${vault}/values`,
            {
                source: 'wellness',
                vault_item_id: null,
                values: [
                    {
                        type_id: 't1',
                        number: '12.50',
                        observed_at: '2026-12-30T18:05',
                        ref_low: null,
                        ref_high: null,
                    },
                ],
            },
        ]);
    });

    it('is empty after a save, so that the same number is not saved twice', async () => {
        renderKit(<Values {...values} />);
        const box = screen.getByLabelText('Glucose (mmol/L)');
        await userEvent.type(box, '12.5');
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));
        act(() => {
            post.mock.calls[0]![2]!.onSuccess!({
                component: 'patient/vault/values',
                props: {},
            } as never);
        });

        expect(box).toHaveValue('');
    });

    it('says which unit a box is not for', () => {
        renderKit(<Values {...values} />);

        expect(
            screen.getByLabelText('Glucose (mmol/L)'),
        ).toHaveAccessibleDescription('This box is not for mg/dL.');
    });

    it('sends nothing without a number', async () => {
        renderKit(<Values {...values} />);
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Write at least one number.',
        );
    });

    it('asks for the hour of an older report and makes none up', async () => {
        renderKit(<Values {...values} form={reportForm} />);
        await userEvent.type(screen.getByLabelText('Glucose (mmol/L)'), '12.5');
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getAllByText(
                'Write the day and the time of the measurement.',
            ).length,
        ).toBeGreaterThan(0);

        await userEvent.type(
            screen.getByLabelText(/^Time of the measurement/),
            '9:15 am',
        );
        await userEvent.type(
            screen.getByLabelText(/Normal range on the report, to/),
            '7.8',
        );
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(post.mock.calls[0]![1]).toMatchObject({
            source: 'report',
            vault_item_id: 'i1',
            values: [
                {
                    observed_at: '2026-12-28T09:15',
                    ref_low: null,
                    ref_high: '7.8',
                },
            ],
        });
    });

    it('puts the refusal of the server at the box it is about', async () => {
        signedIn(
            {
                errors: {
                    'values.0.number': 'Please check this number.',
                },
            },
            `${vault}/values`,
        );
        renderKit(<Values {...values} />);
        const pulse = screen.getByLabelText('Pulse (/min)');
        await userEvent.type(pulse, '900');
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(pulse).toHaveAccessibleDescription(/Please check this number\./);
    });
});

describe('a lower pressure that is not below the upper one', () => {
    const words = 'The lower number is usually smaller. Nothing was saved.';
    const save = () =>
        userEvent.click(screen.getByRole('button', { name: 'Save' }));
    const asked = async () => {
        await userEvent.type(screen.getByLabelText('Pulse (/min)'), '72');
        await save();
        signedIn({ errors: { pressure: words } }, `${vault}/values`);
        act(() => {
            post.mock.calls[0]![2]!.onError!({ pressure: words });
            post.mock.calls[0]![2]!.onFinish!({} as never);
        });
    };

    it('is a kind question, and the numbers stay as they were typed', async () => {
        renderKit(<Values {...values} />);
        await asked();
        const dialog = screen.getByRole('alertdialog', {
            name: 'Did you mix the two up?',
        });
        expect(dialog).toHaveTextContent(words);

        await userEvent.click(
            within(dialog).getByRole('button', {
                name: 'Look at the numbers again',
            }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByLabelText('Pulse (/min)')).toHaveValue('72');
        expect(post).toHaveBeenCalledTimes(1);
        await save();
        expect(post.mock.calls[1]![1]).not.toHaveProperty('pressure_checked');
    });

    it('saves the same numbers when the reader says that they are right', async () => {
        renderKit(<Values {...values} />);
        await asked();
        await userEvent.click(
            screen.getByRole('button', { name: 'The numbers are right, save' }),
        );

        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.calls[1]![1]).toEqual({
            ...(post.mock.calls[0]![1] as object),
            pressure_checked: true,
        });
    });
});

describe('the answer to a save', () => {
    it('says that a doctor was asked, and what to do until then', () => {
        renderKit(
            <Values
                {...values}
                saved={{
                    count: 2,
                    alert: 'asked',
                    warnings: [],
                    emergency: null,
                }}
            />,
        );

        expect(screen.getByText('2 values saved.')).toBeInTheDocument();
        expect(
            screen.getByText(
                'We have asked a duty doctor to look at this value',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'If you feel unwell, call 999 or go to a hospital now.',
            ),
        ).toBeInTheDocument();
    });

    it('shows the whole emergency at once when no doctor is there, and not the banner too', () => {
        renderKit(
            <Values
                {...values}
                alertUrl={`${vault}/alerts/a1`}
                saved={{
                    count: 1,
                    alert: 'escalated',
                    warnings: [],
                    emergency: patientAlert,
                }}
            />,
        );

        expect(
            screen.getByText(/This value can be dangerous/),
        ).toBeInTheDocument();
        expect(screen.getByText('Sample Hospital')).toBeInTheDocument();
        expect(screen.getByText('Health line')).toBeInTheDocument();
        expect(screen.queryByText('Open the message')).toBeNull();
    });
});

describe('the page of the message', () => {
    it('says that no doctor has answered, and once one has, when', () => {
        const { unmount } = renderKit(<AlertPage {...alertPage} />);
        expect(
            screen.getByText(
                'No doctor has answered yet. Do not wait for one.',
            ),
        ).toBeInTheDocument();
        unmount();

        renderKit(
            <AlertPage
                {...alertPage}
                alert={{
                    ...patientAlert,
                    message: null,
                    isAnswered: true,
                    answeredAt: '2026-12-30T12:00:00+00:00',
                }}
            />,
        );
        expect(
            screen.getByText(/A doctor has dealt with this value/),
        ).toBeInTheDocument();
        expect(screen.queryByText(/This value can be dangerous/)).toBeNull();
    });

    it('shows a caregiver no empty list of hospitals', () => {
        renderKit(
            <AlertPage
                {...alertPage}
                alert={{
                    ...patientAlert,
                    help: { ...patientAlert.help, hospitals: [] },
                }}
            />,
        );

        expect(screen.queryByText(/hospitals/i)).toBeNull();
        expect(screen.getByText('Health line')).toBeInTheDocument();
    });
});

describe('one kind of value', () => {
    it('deletes only after the question, and only where the server gave the way', async () => {
        renderKit(<ValueHistory {...history} />);
        expect(
            screen.getByRole('link', { name: 'Open the report' }),
        ).toHaveAttribute('href', `${vault}/items/i1`);
        const buttons = screen.getAllByRole('button', {
            name: 'Delete this value',
        });
        expect(buttons).toHaveLength(1);

        await userEvent.click(buttons[0]!);
        expect(visit).not.toHaveBeenCalled();
        await userEvent.click(screen.getByRole('button', { name: 'Delete' }));

        expect(visit).toHaveBeenCalledWith(
            `${vault}/values/v2`,
            expect.objectContaining({ method: 'delete' }),
        );
    });
});
