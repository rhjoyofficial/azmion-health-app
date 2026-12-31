// The pages of complaints (plan-WP-15 decisions 26 to 30): what a person may still do is what the server said, a danger word goes back as it
// was shown, a step that takes the case away is asked for first, and the doctor reads a question alone. Both languages, Light and Night.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Question from '@/pages/console/questions/one';
import { AdminDesk } from './desk-frame-admin';
import { ConsoleDesk } from './desk-frame-console';
import { DeskComplaints } from './desk-list';
import { DeskComplaint } from './desk-one';
import { OwnComplaintList } from './own-list';
import { OwnComplaint } from './own-one';
import {
    AT,
    CASE_URL,
    OWN_URL,
    caseList,
    caseOne,
    caseRow,
    ownList,
    ownOne,
    questionOne,
} from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const button = (name: string | RegExp) => screen.getByRole('button', { name });
const field = (name: RegExp) => screen.getByRole('textbox', { name });

const asOwn = (url: string) => setPageProps({ auth: { user: null } }, url);

beforeEach(() => {
    vi.clearAllMocks();
});

const pages: [string, () => void, () => ReactElement][] = [
    [
        'the own list',
        () => asOwn(OWN_URL),
        () => <OwnComplaintList page={ownList()} />,
    ],
    [
        'an own one with our answer',
        () => asOwn(`${OWN_URL}/c-1`),
        () => (
            <OwnComplaint
                page={ownOne({
                    state: 'closed',
                    canWrite: false,
                    canAccept: true,
                    reopenUntil: AT,
                })}
            />
        ),
    ],
    [
        'the desk',
        () => setAdminPage('/admin/complaints'),
        () => (
            <DeskComplaints
                Frame={AdminDesk}
                page={caseList({ urgent: [caseRow({ isUrgent: true })] })}
            />
        ),
    ],
    [
        'a case',
        () => setAdminPage(CASE_URL),
        () => (
            <DeskComplaint Frame={AdminDesk} page={caseOne({ urgentAt: AT })} />
        ),
    ],
    [
        'a case of a supervisor',
        () => asOwn('/console/shift-complaints/c-1'),
        () => <DeskComplaint Frame={ConsoleDesk} page={caseOne()} />,
    ],
    [
        'a question',
        () => asOwn('/console/questions/q-1'),
        () => <Question {...questionOne({ visitAt: AT })} />,
    ],
];

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'complaints, %s',
    (_name, look) => {
        it.each(pages)(
            'has no axe violation, %s',
            async (_what, open, page) => {
                open();
                applyTheme(look.theme);
                const { container } = renderKit(page(), {
                    locale: look.locale,
                });

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

describe('the own complaints', () => {
    it('sends the topic, the visit and the words, once each is there', async () => {
        asOwn(OWN_URL);
        const user = userEvent.setup();
        renderKit(<OwnComplaintList page={ownList()} />);
        await user.click(button('Send the complaint'));
        expect(post).not.toHaveBeenCalled();
        expect(screen.getAllByText(/^This field is needed/)).toHaveLength(2);

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^What is it about/ }),
            'no_show',
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Which visit/ }),
            'b-1',
        );
        await user.type(field(/^What happened/), 'Nobody came');
        await user.click(button('Send the complaint'));
        expect(post).toHaveBeenCalledWith(
            OWN_URL,
            {
                topic: 'no_show',
                body: 'Nobody came',
                clinical: false,
                visit: 'b-1',
            },
            expect.objectContaining({
                headers: { 'Idempotency-Key': expect.any(String) as string },
            }),
        );
    });

    it('offers "solved" and "not solved" only while the server says so', async () => {
        asOwn(`${OWN_URL}/c-1`);
        const user = userEvent.setup();
        const answered = {
            state: 'closed',
            canWrite: false,
            canAccept: true,
        } as const;
        const { rerender } = renderKit(
            <OwnComplaint page={ownOne({ ...answered, reopenUntil: AT })} />,
        );
        await user.click(button('No, not solved'));
        await user.type(field(/^What is not solved/), 'It broke again');
        await user.click(button('Send it back to you'));
        expect(post).toHaveBeenCalledWith(
            `${OWN_URL}/c-1/reopen`,
            { body: 'It broke again' },
            expect.any(Object),
        );

        rerender(<OwnComplaint page={ownOne(answered)} />);
        expect(button('Yes, it is solved')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'No, not solved' }),
        ).toBeNull();

        rerender(
            <OwnComplaint page={ownOne({ ...answered, canAccept: false })} />,
        );
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(
            screen.getByText(/^The time to say "not solved" is over/),
        ).toBeVisible();
    });

    it('leaves whoever lost the right with the own words alone', () => {
        asOwn(`${OWN_URL}/c-1`);
        renderKit(
            <OwnComplaint
                page={ownOne({ readsAnswers: false, canWrite: false })}
            />,
        );
        expect(screen.getByText('Nobody came')).toBeVisible();
        expect(screen.getByText(/^You no longer act/)).toBeVisible();
        expect(screen.queryByRole('textbox')).toBeNull();
    });
});

describe('the desk', () => {
    beforeEach(() => setAdminPage(CASE_URL));

    it('gives no link to a case that this reader may not open', () => {
        renderKit(<DeskComplaints Frame={AdminDesk} page={caseList()} />);
        const table = within(screen.getByRole('table'));
        expect(
            table.getByRole('link', { name: 'CMP-2027-000001' }),
        ).toHaveAttribute('href', CASE_URL);
        expect(
            table.queryByRole('link', { name: 'CMP-2027-000002' }),
        ).toBeNull();
    });

    it('sends an answer with the danger word it showed, and asks when the doctor was not heard', async () => {
        const user = userEvent.setup();
        renderKit(
            <DeskComplaint
                Frame={AdminDesk}
                page={caseOne({ urgentAt: AT })}
            />,
        );
        await user.click(
            screen.getByRole('radio', { name: 'Our answer, the work ends' }),
        );
        await user.type(field(/^Your words/), 'We are sorry');
        await user.click(
            screen.getByRole('checkbox', { name: /^The doctor has not/ }),
        );
        await user.click(
            within(
                screen
                    .getByRole('textbox', { name: /^Your words/ })
                    .closest('form') as HTMLElement,
            ).getByRole('button', { name: 'Save' }),
        );
        expect(post).toHaveBeenCalledWith(
            `${CASE_URL}/resolve`,
            { body: 'We are sorry', urgent_at: AT, without_doctor: true },
            expect.any(Object),
        );
    });

    it('asks before a change that can take the case away', async () => {
        const user = userEvent.setup();
        renderKit(<DeskComplaint Frame={AdminDesk} page={caseOne()} />);
        await user.click(button('It is about a treatment'));
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(await screen.findByRole('alertdialog')).getByRole('button', {
                name: 'Save',
            }),
        );
        expect(post).toHaveBeenCalledWith(
            `${CASE_URL}/clinical`,
            { clinical: true },
            expect.any(Object),
        );
    });

    it('has no field for whoever does not handle it', () => {
        renderKit(
            <DeskComplaint
                Frame={AdminDesk}
                page={caseOne({
                    isMine: false,
                    may: {
                        take: true,
                        unmark: false,
                        nameVisit: false,
                        addVisit: false,
                        ask: false,
                    },
                })}
            />,
        );
        expect(button('I take it')).toBeVisible();
        expect(screen.queryByRole('textbox')).toBeNull();
    });

    it('names each change once', () => {
        renderKit(<DeskComplaint Frame={AdminDesk} page={caseOne()} />);
        expect(
            screen.getByText('Changed: who handles it, visit'),
        ).toBeVisible();
    });

    it('shows a visit before it is added for good', async () => {
        const user = userEvent.setup();
        const without = {
            hasVisit: false,
            visitAt: null,
            doctor: null,
            may: {
                take: false,
                unmark: false,
                nameVisit: false,
                addVisit: true,
                ask: false,
            },
        };
        const { rerender } = renderKit(
            <DeskComplaint
                Frame={AdminDesk}
                page={caseOne(without, { visitFound: false })}
            />,
        );
        expect(screen.getByText(/^There is no visit with/)).toBeVisible();

        rerender(
            <DeskComplaint
                Frame={AdminDesk}
                page={caseOne(without, {
                    visitFound: {
                        id: 'b-1',
                        at: AT,
                        doctor: 'Dr. Karim',
                        person: 'Rahima Begum',
                    },
                })}
            />,
        );
        await user.click(button('Add the visit'));
        await user.click(
            within(await screen.findByRole('alertdialog')).getByRole('button', {
                name: 'Add the visit',
            }),
        );
        expect(post).toHaveBeenCalledWith(
            `${CASE_URL}/visit`,
            { visit: 'b-1' },
            expect.any(Object),
        );
    });
});

describe('a question to a doctor', () => {
    beforeEach(() => asOwn('/console/questions/q-1'));

    it('takes one answer', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<Question {...questionOne()} />);
        await user.type(field(/^Your answer/), 'With a greeting');
        await user.click(button('Send the answer'));
        expect(post).toHaveBeenCalledWith(
            '/console/questions/q-1/answer',
            { answer: 'With a greeting' },
            expect.any(Object),
        );

        rerender(
            <Question
                {...questionOne({ answer: 'With a greeting', answeredAt: AT })}
            />,
        );
        expect(screen.queryByRole('textbox')).toBeNull();
    });
});

describe('what the AI wrote about the consult of a case', () => {
    const url = '/admin/consults/n-1/ai?case=complaint&case_id=c-1';
    const words = 'What the AI wrote about this consult';

    it('is a link for whoever may open it', () => {
        setAdminPage(CASE_URL);
        renderKit(
            <DeskComplaint
                Frame={AdminDesk}
                page={caseOne({}, { aidsUrl: url })}
            />,
        );
        expect(screen.getByRole('link', { name: words })).toHaveAttribute(
            'href',
            url,
        );
    });

    it('is not named to anybody else', () => {
        setAdminPage(CASE_URL);
        renderKit(<DeskComplaint Frame={AdminDesk} page={caseOne()} />);
        expect(screen.queryByText(words)).toBeNull();
    });
});

describe('the recording of the call on a case', () => {
    const recording = {
        open: '/admin/recordings/r-1/open',
        close: '/admin/recordings/r-1/close',
        hasPicture: false,
        stepUp: { url: '/step-up', method: 'totp' as const, minutes: 10 },
    };

    it('says nothing when there is none for this reader', () => {
        setAdminPage(CASE_URL);
        renderKit(<DeskComplaint Frame={AdminDesk} page={caseOne()} />);
        expect(screen.queryByText('Recording of the call')).toBeNull();
    });

    it('asks for a reason first, and sends it with the case', async () => {
        setAdminPage(CASE_URL);
        const user = userEvent.setup();
        const fetched = vi.spyOn(globalThis, 'fetch').mockResolvedValue(
            new Response(JSON.stringify({ copy: 'making', films: [] }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        );
        renderKit(
            <DeskComplaint
                Frame={AdminDesk}
                page={caseOne({}, { recording })}
            />,
        );
        expect(screen.getByText('You hear the sound only.')).toBeVisible();
        const reason = field(/^Why do you need it/);
        await user.type(reason, 'short');
        await user.click(button('Go to the recording'));
        expect(screen.getByText('Write at least 10 characters.')).toBeVisible();

        await user.clear(reason);
        await user.type(reason, 'The patient says nobody came');
        await user.click(button('Go to the recording'));
        await user.click(button('Watch the recording'));
        expect(fetched.mock.lastCall?.[0]).toContain(recording.open);
        expect(JSON.parse(fetched.mock.lastCall?.[1]?.body as string)).toEqual({
            case: 'complaint',
            case_id: 'c-1',
            reason: 'The patient says nobody came',
        });
        fetched.mockRestore();
    });
});
