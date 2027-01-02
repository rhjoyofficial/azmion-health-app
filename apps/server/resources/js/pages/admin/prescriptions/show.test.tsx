// The office reads a signed prescription (plan-WP-17 decision 20): nothing before a reason, both parts after it, and one cancel.
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    RxOfficePageProps,
    RxOfficeVersion,
} from '@/types/prescriptions-pages';
import ReadPrescription from './show';

const version: RxOfficeVersion = {
    status: 'signed',
    signedAt: '2027-01-15T06:00:00Z',
    changeReason: null,
    cancelledAt: null,
    cancelReason: null,
    words: {
        number: 'RX-1',
        version: 1,
        date: '2027-01-15',
        label: 'first_visit',
        patient: {
            name: 'Rahima Begum',
            age: '34 years',
            sex: 'female',
            weightKg: null,
        },
        doctor: {
            nameBn: null,
            nameEn: 'Dr. Karim Uddin',
            degrees: 'MBBS',
            bmdcNumber: 'A-12345',
        },
        diagnosis: 'Fever',
        lines: [],
        tests: [],
        adviceBn: null,
        adviceEn: 'Drink enough water',
        followUpOn: null,
    },
    record: {
        facts: {
            allergies: { answer: 'these', said: ['red tablet'] },
            pregnancy: null,
            weight: { kg: null, not_known: true },
        },
        answers: {},
        warnings: [
            {
                code: 'pair:1',
                line: '1',
                text: 'These two do not go together.',
                reason: 'Short time only',
            },
        ],
    },
};
const props: RxOfficePageProps = {
    number: 'RX-1',
    reasonMinChars: 5,
    actions: {
        read: '/admin/prescriptions/p1/read',
        privateWarnings: null,
        cancel: '/admin/prescriptions/p1/cancel',
    },
};
const en = (key: string, values = {}) => w('en', `rx_office.${key}`, values);
const button = (name: string) => screen.getByRole('button', { name });
const answers: Response[] = [];
const fetched = vi.fn(async (_url: string, _options?: RequestInit) => {
    const next = answers.shift();

    if (next === undefined) {
        throw new TypeError('no line');
    }

    return next;
});
const answer = (body: unknown, status = 200) =>
    answers.push(
        new Response(JSON.stringify(body), {
            status,
            headers: {
                'Content-Type':
                    status < 400
                        ? 'application/json'
                        : 'application/problem+json',
            },
        }),
    );

beforeEach(() => {
    vi.clearAllMocks();
    answers.length = 0;
    vi.stubGlobal('fetch', fetched);
    setAdminPage('/admin/prescriptions/p1', { permissions: [] });
});

it('shows no word before the reason, then both parts', async () => {
    const user = userEvent.setup();
    const { container } = renderKit(<ReadPrescription {...props} />);
    expect(fetched).not.toHaveBeenCalled();
    await expectNoAxeViolations(container);

    answer({ versions: [version] });
    await user.type(screen.getByRole('textbox'), 'The patient complains');
    await user.click(button(en('read.send')));

    expect(await screen.findByText('Fever')).toBeInTheDocument();
    expect(container).toHaveTextContent('red tablet');
    expect(container).toHaveTextContent(en('record.not_asked'));
    expect(container).toHaveTextContent(
        en('record.reason', { reason: 'Short time only' }),
    );
    expect(container).not.toHaveTextContent('rx_office.');
    expect(container).not.toHaveTextContent('rx_page.');
    await expectNoAxeViolations(container);
});

it('keeps what was typed when the line is dead', async () => {
    const user = userEvent.setup();
    renderKit(<ReadPrescription {...props} />);
    await user.type(screen.getByRole('textbox'), 'The patient complains');
    await user.click(button(en('read.send')));

    await waitFor(() =>
        expect(screen.getByRole('textbox')).toHaveAccessibleDescription(
            expect.stringContaining(en('not_there')),
        ),
    );
    expect(screen.getByRole('textbox')).toHaveValue('The patient complains');
});

it('offers no cancel without the right', () => {
    renderKit(
        <ReadPrescription
            {...props}
            actions={{ ...props.actions, cancel: null }}
        />,
    );

    expect(
        screen.queryByRole('button', { name: en('cancel.button') }),
    ).toBeNull();
});

it('cancels once, with the reason', async () => {
    const user = userEvent.setup();
    renderKit(<ReadPrescription {...props} />);
    await user.click(button(en('cancel.button')));
    const dialog = await screen.findByRole('alertdialog');
    await user.type(
        within(dialog).getByRole('textbox'),
        'She must not take it',
    );
    answer({ status: 'cancelled' });
    await user.click(
        within(dialog).getByRole('button', { name: en('cancel.confirm') }),
    );

    expect(await screen.findByText(en('cancel.done'))).toBeInTheDocument();
    expect(fetched).toHaveBeenCalledTimes(1);
    expect(fetched.mock.calls[0]?.[0]).toContain(
        '/admin/prescriptions/p1/cancel',
    );
    expect(
        new Headers(fetched.mock.calls[0]?.[1]?.headers).get('Idempotency-Key'),
    ).not.toBeNull();
});
