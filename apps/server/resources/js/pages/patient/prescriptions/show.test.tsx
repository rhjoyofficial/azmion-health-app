// One signed prescription for the patient's side (plan-WP-17 decisions 17, 36 and 37): what is always there, what only some may do, and that
// each press goes out once.
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { RxPatientPaper } from '@/types/prescriptions-patient';
import PrescriptionOfPatient from './show';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const caregiver: RxPatientPaper = {
    barName: 'Rahima Begum',
    isOwn: false,
    listUrl: '/app/people/p1/prescriptions',
    person: { name: 'Rahima Begum', hasLogin: true },
    words: {
        number: 'RX-2027-000001',
        version: 1,
        date: '2027-01-15',
        label: 'new',
        patient: {
            name: 'Rahima Begum',
            age: '34 years',
            sex: 'female',
            weightKg: null,
        },
        doctor: {
            nameBn: null,
            nameEn: 'Dr. Farhana Haque',
            degrees: 'MBBS',
            bmdcNumber: 'SAMPLE-1',
        },
        diagnosis: 'Fever',
        lines: [
            {
                name: 'SAMPLE TABLET',
                contents: [{ name: 'paracetamol', strength: '500 mg' }],
                strength: '500 mg',
                route: 'oral',
                routeText: 'by mouth',
                typed: false,
                continues: false,
                pictures: [],
                cells: [
                    {
                        picture: 'morning',
                        drawing: null,
                        label: 'Morning',
                        value: '1',
                        boxes: [],
                    },
                ],
                sentenceBn: 'রোজ সকালে ১টি',
                sentenceEn: '1 tablet every morning',
                ownWords: null,
            },
        ],
        tests: [],
        adviceBn: null,
        adviceEn: null,
        followUpOn: null,
    },
    state: 'valid',
    endedOn: null,
    cancelReason: null,
    changeReason: null,
    newestUrl: null,
    today: [
        {
            index: 0,
            state: 'on',
            begins: '2027-01-16',
            last: '2027-01-20',
            next: null,
        },
    ],
    firstDay: null,
    pdf: { isReady: true, url: '/app/prescriptions/r1/versions/1/pdf' },
    versions: [
        {
            version: 1,
            date: '2027-01-15',
            isShown: true,
            url: '/app/prescriptions/r1/versions/1',
        },
    ],
    reportUrl: null,
    pharmacyUrl: null,
    bookUrl: null,
    officePhone: '+880 9600 000000',
    startUrl: null,
    firstDayFrom: '2027-01-15',
    reminders: [],
    notes: [],
};

const own: RxPatientPaper = {
    ...caregiver,
    barName: null,
    isOwn: true,
    startUrl: '/app/prescriptions/r1/start',
    reminders: [
        {
            index: 0,
            isOn: true,
            waits: true,
            times: ['08:00', '21:00'],
            minutesBefore: 30,
            url: '/app/medicine-reminders/b1',
        },
    ],
    notes: [
        {
            medicine: 'SAMPLE TABLET',
            otherMedicine: 'PRIVATE TABLET',
            isSerious: true,
            isRead: false,
            isShown: false,
            readUrl: '/app/private-conflicts/n1/read',
            showUrl: '/app/private-conflicts/n1/show',
        },
    ],
};

const show = (props: RxPatientPaper, locale: 'bn' | 'en' = 'en') =>
    renderKit(<PrescriptionOfPatient {...props} />, { locale });

const press = (key: string) =>
    userEvent.click(screen.getByRole('button', { name: w('en', key) }));

beforeEach(() => {
    vi.clearAllMocks();
    requestJson.mockResolvedValue({ ok: true, status: 204, data: null });
    setPageProps({ auth: { user: { name: 'Rahima Begum' } } });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the prescription of a patient, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['the own one with a note', own],
            ['for a caregiver', caregiver],
            ['a changed one', { ...own, changeReason: 'It was too strong' }],
            [
                'a cancelled one',
                {
                    ...caregiver,
                    state: 'cancelled',
                    endedOn: '2027-01-16',
                    cancelReason: 'It was too strong',
                    today: [],
                },
            ],
        ] as const)('%s: axe clean', async (_what, props) => {
            applyTheme(theme);
            const { container } = show(props as RxPatientPaper, locale);
            await expectNoAxeViolations(container);
        });
    },
);

it.each(['en', 'bn'] as const)(
    'says what is different and why, before the medicines, in %s',
    (locale) => {
        show({ ...own, changeReason: 'It was too strong' }, locale);

        const why = screen.getByText(
            w(locale, 'rx_my.change.reason', { reason: 'It was too strong' }),
        );
        expect(why).toBeVisible();
        expect(screen.getByText(w(locale, 'rx_my.change.title'))).toBeVisible();
        expect(
            why.compareDocumentPosition(
                screen.getByText(w(locale, 'rx_my.medicines.title')),
            ) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).not.toBe(0);
    },
);

it('says nothing of a change where there was none, and leads from the old one to the reason', () => {
    const { unmount } = show(own);
    expect(screen.queryByText(w('en', 'rx_my.change.title'))).toBeNull();
    unmount();

    show({
        ...own,
        state: 'replaced',
        endedOn: '2027-01-16',
        newestUrl: '/app/prescriptions/rx-1',
        today: [],
    });
    expect(
        screen.getByRole('link', {
            name: 'Open the newest version. It says what is different and why.',
        }),
    ).toHaveAttribute('href', '/app/prescriptions/rx-1');
});

it('says to everybody who should open it before the first dose, and to a caregiver nothing more', () => {
    show(caregiver);

    expect(
        screen.getByText(
            w('en', 'rx_my.first_dose.own', { person: 'Rahima Begum' }),
        ),
    ).toBeVisible();
    expect(screen.queryByText(w('en', 'rx_my.note.title'))).toBeNull();
    expect(screen.queryByText(w('en', 'rx_my.bells.title'))).toBeNull();
    expect(screen.queryByText(w('en', 'rx_my.start.title'))).toBeNull();
});

it('does not ask somebody to open in the own login what they have just opened there', () => {
    show(own);

    expect(document.querySelector('[data-first-dose]')).toBeNull();
});

it('answers the note, once for two quick taps', async () => {
    // The answer is still on its way when the second tap comes.
    requestJson.mockReturnValue(new Promise(() => {}));
    show(own);
    const read = screen.getByRole('button', {
        name: w('en', 'rx_my.note.read'),
    });
    await userEvent.dblClick(read);

    expect(requestJson).toHaveBeenCalledTimes(1);
    expect(requestJson).toHaveBeenCalledWith(
        '/app/private-conflicts/n1/read',
        expect.objectContaining({
            method: 'POST',
            headers: { 'Idempotency-Key': expect.any(String) },
        }),
    );
});

it('has no button for what was answered already', () => {
    show({
        ...own,
        notes: [
            {
                ...own.notes[0],
                isRead: true,
                isShown: true,
                readUrl: null,
                showUrl: null,
            },
        ],
    });

    expect(screen.getByText(w('en', 'rx_my.note.was_shown'))).toBeVisible();
    expect(
        screen.queryByRole('button', { name: w('en', 'rx_my.note.read') }),
    ).toBeNull();
    expect(
        screen.queryByRole('button', { name: w('en', 'rx_my.note.show') }),
    ).toBeNull();
});

it('sends the first day, and shows the words of a refusal', async () => {
    requestJson.mockResolvedValue({
        ok: false,
        status: 422,
        errors: { day: 'Choose the day the prescription was written.' },
        code: null,
        message: null,
    });
    show({ ...own, firstDay: '2027-01-17' });
    await press('rx_my.start.save');

    expect(requestJson).toHaveBeenCalledWith(
        '/app/prescriptions/r1/start',
        expect.objectContaining({ body: { day: '2027-01-17' } }),
    );
    expect(
        await screen.findByText('Choose the day the prescription was written.'),
    ).toBeVisible();
});

it('switches a bell off with the times it has, and says when it waits', async () => {
    show(own);
    const bell = screen.getByRole('form', { name: 'SAMPLE TABLET 500 mg' });
    expect(within(bell).getByText(w('en', 'rx_my.bells.waits'))).toBeVisible();
    await userEvent.click(within(bell).getByRole('switch'));

    await waitFor(() =>
        expect(requestJson).toHaveBeenCalledWith(
            '/app/medicine-reminders/b1',
            expect.objectContaining({
                method: 'PATCH',
                body: { isOn: false, times: ['08:00', '21:00'] },
            }),
        ),
    );
});

it('leads to the next visit and to the report only when it was given the way', () => {
    const next = { ...caregiver.words, followUpOn: '2027-02-15' };
    const { unmount } = renderKit(
        <PrescriptionOfPatient {...caregiver} words={next} />,
        { locale: 'en' },
    );
    expect(
        screen.queryByRole('link', { name: w('en', 'rx_report.book') }),
    ).toBeNull();
    expect(
        screen.queryByRole('link', { name: w('en', 'rx_report.title') }),
    ).toBeNull();
    unmount();

    renderKit(
        <PrescriptionOfPatient
            {...caregiver}
            words={next}
            bookUrl="/app/people/p1/book?doctor=d1"
            reportUrl="/app/consults/c1/report"
        />,
        { locale: 'en' },
    );
    expect(
        screen.getByRole('link', { name: w('en', 'rx_report.book') }),
    ).toHaveAttribute('href', '/app/people/p1/book?doctor=d1');
    expect(
        screen.getByRole('link', { name: w('en', 'rx_report.title') }),
    ).toHaveAttribute('href', '/app/consults/c1/report');
});
