// One report after a consult for the doctor (plan-WP-17 decision 39): one answer, never nothing, and never "sent" when nobody knows.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    RxReport,
    RxReportAnswerPage,
} from '@/types/prescriptions-report';
import ReportForDoctor from './show';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const word = (key: string, values = {}) => w('en', `rx_report.${key}`, values);
const report: RxReport = {
    sentAt: '2027-01-20T06:00:00Z',
    dueAt: '2027-01-22T06:00:00Z',
    answeredAt: null,
    notes: [{ text: 'The fever is back', at: '2027-01-20T06:00:00Z' }],
    papers: [{ title: 'Blood test', url: '/papers/i1' }],
    answer: null,
    offersVisit: false,
};
const desk: RxReportAnswerPage = {
    patient: { name: 'Rahima Begum' },
    report,
    textMax: 2000,
    answerUrl: '/console/reports/r1/answer',
    consultUrl: '/console/consults/c1/prescription',
    listUrl: '/console/reports',
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
    requestJson.mockResolvedValue({ ok: false, status: 0, errors: {} });
});

it('takes the answer of the doctor: words, a visit or both, never nothing, and one press goes out once', async () => {
    let done: (answer: unknown) => void = () => {};
    requestJson.mockReturnValue(
        new Promise((resolve) => {
            done = resolve;
        }),
    );
    const { container } = renderKit(<ReportForDoctor {...desk} />, {
        locale: 'en',
    });
    const send = screen.getByRole('button', { name: word('desk.send') });
    await userEvent.click(send);
    expect(screen.getByText(word('desk.text_missing'))).toBeVisible();
    expect(requestJson).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('checkbox'));
    await userEvent.click(send);
    await userEvent.click(send);
    expect(requestJson).toHaveBeenCalledTimes(1);
    expect(requestJson).toHaveBeenCalledWith(
        desk.answerUrl,
        expect.objectContaining({ body: { text: null, offersVisit: true } }),
    );
    done({ ok: false, status: 500, errors: {} });
    await waitFor(() =>
        expect(screen.getByRole('alert')).toHaveTextContent(
            word('desk.unknown'),
        ),
    );
    await expectNoAxeViolations(container);
});

it('has no form any more when it is answered', () => {
    renderKit(
        <ReportForDoctor
            {...desk}
            answerUrl={null}
            report={{
                ...report,
                answeredAt: '2027-01-21T06:00:00Z',
                offersVisit: true,
            }}
        />,
        { locale: 'en' },
    );

    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.getByText(word('desk.visit_offered'))).toBeVisible();
});
