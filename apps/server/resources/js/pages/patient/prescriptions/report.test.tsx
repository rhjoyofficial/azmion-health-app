// A report after a consult for the patient's side (plan-WP-17 decision 39): what goes out, what the reader is told when nothing came back.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    RxReport,
    RxReportNewPage,
    RxReportPage,
} from '@/types/prescriptions-report';
import ReportOfPatient from './report';
import ReportNew from './report-new';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const word = (key: string, values = {}) => w('en', `rx_report.${key}`, values);
const form: RxReportNewPage = {
    barName: null,
    person: { name: 'Rahima Begum' },
    until: '2027-02-14T06:00:00Z',
    sharedUntil: '2027-02-14T06:00:00Z',
    papers: {
        data: [
            {
                id: 'i1',
                kind: 'report',
                title: 'Blood test',
                occurredOn: '2027-01-20',
            },
            {
                id: 'i2',
                kind: 'report',
                title: 'X-ray',
                occurredOn: '2027-01-19',
            },
        ],
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
    maxPapers: 1,
    noteMax: 1000,
    answerHours: 48,
    sentUrl: null,
    sendUrl: '/app/consults/c1/report',
    uploadUrl: '/app/people/p1/vault',
    bookUrl: '/app/book',
};
const report: RxReport = {
    sentAt: '2027-01-20T06:00:00Z',
    dueAt: '2027-01-22T06:00:00Z',
    answeredAt: null,
    notes: [{ text: 'The fever is back', at: '2027-01-20T06:00:00Z' }],
    papers: [{ title: 'Blood test', url: '/papers/i1' }],
    answer: null,
    offersVisit: false,
};
const own: RxReportPage = {
    barName: null,
    person: { name: 'Rahima Begum' },
    report,
    moreUrl: '/app/consults/c1/report',
    bookUrl: '/app/book',
    listUrl: '/app/people/p1/prescriptions',
};
beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
    requestJson.mockResolvedValue({ ok: false, status: 0, errors: {} });
});

it('asks for a paper first, sends what is chosen, and never says "sent" when it does not know', async () => {
    const { container } = renderKit(<ReportNew {...form} />, { locale: 'en' });
    await userEvent.click(screen.getByRole('button', { name: word('send') }));
    expect(screen.getByText(word('papers_missing'))).toBeVisible();
    expect(requestJson).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('checkbox', { name: /Blood test/ }));
    expect(screen.getByRole('checkbox', { name: /X-ray/ })).toBeDisabled();
    await userEvent.type(screen.getByRole('textbox'), 'The fever is back');
    await userEvent.click(screen.getByRole('button', { name: word('send') }));

    expect(requestJson).toHaveBeenCalledWith(
        form.sendUrl,
        expect.objectContaining({
            body: { papers: ['i1'], note: 'The fever is back' },
        }),
    );
    expect(await screen.findByRole('alert')).toHaveTextContent(word('unknown'));
    await expectNoAxeViolations(container);
});

it('offers a visit when the free days are over, and no way to send', () => {
    renderKit(<ReportNew {...form} until={null} />, { locale: 'en' });

    expect(screen.queryByRole('button', { name: word('send') })).toBeNull();
    expect(screen.getByRole('link', { name: word('book') })).toHaveAttribute(
        'href',
        '/app/book',
    );
});

it('shows the patient the waiting time, then the answer with name and number', async () => {
    const first = renderKit(<ReportOfPatient {...own} />, { locale: 'en' });
    expect(screen.getByRole('link', { name: word('more') })).toBeVisible();
    expect(
        screen.getByText(word('urgent', { person: 'Rahima Begum' })),
    ).toBeVisible();
    await expectNoAxeViolations(first.container);
    first.unmount();

    renderKit(
        <ReportOfPatient
            {...own}
            moreUrl={null}
            report={{
                ...report,
                answeredAt: '2027-01-21T06:00:00Z',
                answer: {
                    text: 'Go on as before.',
                    doctor: 'Dr. Farhana Haque',
                    number: 'SAMPLE-1',
                },
                offersVisit: true,
            }}
        />,
        { locale: 'en' },
    );
    expect(screen.getByText('Go on as before.')).toBeVisible();
    expect(
        screen.getByText(
            word('signed', { doctor: 'Dr. Farhana Haque', number: 'SAMPLE-1' }),
        ),
    ).toBeVisible();
    expect(screen.getByRole('link', { name: word('book') })).toBeVisible();
    expect(screen.queryByRole('link', { name: word('more') })).toBeNull();
});

it.each([
    [
        'until the window ends',
        form.until,
        'shared',
        { date: '14/02/2027 12:00 pm' },
    ],
    [
        'a time that nobody knows before the sending',
        null,
        'shared_hours',
        { n: 48 },
    ],
    [
        'until the answer is due',
        '2027-02-15T06:00:00Z',
        'shared_late',
        { date: '15/02/2027 12:00 pm' },
    ],
])(
    'says how long the doctor can open the papers: %s',
    async (_, sharedUntil, key, values) => {
        const { container } = renderKit(
            <ReportNew {...form} sharedUntil={sharedUntil} />,
        );
        expect(screen.getByText(word(key, values))).toBeInTheDocument();
        await expectNoAxeViolations(container);
    },
);
