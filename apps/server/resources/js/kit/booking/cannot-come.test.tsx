// "The doctor cannot come" (DC-21, plan-WP-19 decisions 12 to 19): what each of the three ways sends, what is asked before it is sent, and
// every state of the page in four looks.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    lastVisit,
    lineDies,
    serverRefuses,
    visit,
} from '@/kit/booking/visits';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import {
    cannotCome,
    closedFor,
    nobodyFree,
    waiting,
} from '@/pages/console/bookings/samples';
import type { CannotComePage } from '@/types/booking-pages';
import { CannotComeDesk } from './cannot-come';

const say = (key: string) => w('en', `booking_doctor_out.${key}`);
const REASON = 'My child has a high fever';
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const choose = (name: string | RegExp) =>
    userEvent.click(screen.getByRole('radio', { name }));
const write = (words = REASON) =>
    userEvent.type(screen.getByRole('textbox'), words);
/** The button of the page, then the same one in the window. */
const confirm = async (go: string) => {
    await press(say(`go.${go}`));
    const window = screen.getByRole('alertdialog');
    await userEvent.click(
        [...window.querySelectorAll('button')].find(
            ({ textContent }) => textContent === say(`go.${go}`),
        )!,
    );
};

beforeEach(() => {
    visit.mockReset();
    setPageProps(
        { auth: { user: { name: 'Dr. Karim Uddin' } } },
        '/console/bookings/b-1/pass-doctors',
    );
});

const STATES: Record<string, CannotComePage> = {
    choose: cannotCome,
    waits: waiting,
    'nobody free': nobodyFree,
    'not open': {
        ...cannotCome,
        pass: { isOpen: false, doctors: [], nextUrl: null },
    },
    'too late': closedFor('too_late'),
    'a doctor now': closedFor('by_the_hour'),
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the doctor cannot come, %s',
    (_name, { locale, theme }) => {
        it.each(Object.entries(STATES))(
            '%s, axe clean',
            async (_state, page) => {
                applyTheme(theme);
                const { container } = renderKit(<CannotComeDesk {...page} />, {
                    locale,
                });

                expect(
                    screen.getByText(w(locale, 'booking_doctor_out.consult')),
                ).toBeVisible();
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('the three ways', () => {
    it('gives the patient to a doctor of the same price, with the price that was shown', async () => {
        renderKit(<CannotComeDesk {...cannotCome} />);
        await choose(/ফারহানা হক/);
        await write();
        await confirm('pass');

        const [url, options] = lastVisit();
        expect(url).toBe('/console/bookings/b-1/cannot-come');
        expect(options).toMatchObject({
            method: 'post',
            data: {
                action: 'pass',
                slot_id: 's-same',
                fee_taka: 500,
                reason: REASON,
                once_key: cannotCome.onceKey,
                version: 'W/"v7"',
            },
        });
    });

    it('says before the press that a dearer doctor is a question to the patient', async () => {
        renderKit(<CannotComeDesk {...cannotCome} />);
        await choose(/আনিসুর/);
        await write();
        await press(say('go.ask'));

        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'costs 300৳ more. The patient is asked now.',
        );
        expect(visit).not.toHaveBeenCalled();
    });

    it('sends another own time without a price, and a cancel without a time', async () => {
        const { unmount } = renderKit(<CannotComeDesk {...cannotCome} />);
        await choose(say('what.reschedule'));
        await userEvent.click(screen.getByRole('button', { name: /10:00/ }));
        await write();
        await confirm('reschedule');
        expect(lastVisit()[1]?.data).toEqual({
            action: 'reschedule',
            slot_id: 't-1',
            reason: REASON,
            once_key: cannotCome.onceKey,
            version: 'W/"v7"',
        });
        unmount();

        renderKit(<CannotComeDesk {...cannotCome} />);
        await choose(say('what.cancel'));
        await write();
        await confirm('cancel');
        expect(lastVisit()[1]?.data).toEqual({
            action: 'cancel',
            reason: REASON,
            once_key: cannotCome.onceKey,
            version: 'W/"v7"',
        });
    });

    it('asks for the doctor and for the reason before anything is asked or sent', async () => {
        renderKit(<CannotComeDesk {...cannotCome} />);
        await write('ill');
        await press(say('go.pass'));

        expect(screen.getByText(say('choose_doctor'))).toBeVisible();
        expect(screen.getByText(say('reason_missing'))).toBeVisible();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(visit).not.toHaveBeenCalled();
    });

    it('keeps what was written when the server refuses or the line dies', async () => {
        renderKit(<CannotComeDesk {...cannotCome} />);
        await choose(/ফারহানা হক/);
        await write();
        await confirm('pass');
        serverRefuses({ slot: 'This time was just taken.' });
        expect(
            await screen.findByText('This time was just taken.'),
        ).toBeVisible();
        expect(screen.getByRole('textbox')).toHaveValue(REASON);

        await confirm('pass');
        lineDies();
        expect(await screen.findByText(say('lost'))).toBeVisible();
        expect(screen.getByRole('textbox')).toHaveValue(REASON);
    });

    it('offers no pass while it is not open, and starts with another time', () => {
        renderKit(<CannotComeDesk {...STATES['not open']} />);

        expect(
            screen.getByRole('radio', { name: say('what.pass') }),
        ).toBeDisabled();
        expect(
            screen.getByRole('radio', { name: say('what.reschedule') }),
        ).toBeChecked();
    });

    it('says why nothing can be done, with nothing to press', () => {
        renderKit(<CannotComeDesk {...closedFor('by_the_hour')} />);

        expect(screen.getByText(say('closed.by_the_hour'))).toBeVisible();
        expect(screen.queryAllByRole('button')).toEqual([]);
    });

    it('names the doctor to the office, and the patient only to the doctor', () => {
        renderKit(
            <CannotComeDesk
                {...cannotCome}
                doctor={waiting.offer!.doctor}
                booking={{
                    ...cannotCome.booking,
                    patientName: null,
                    number: 'BK-27-0000123',
                }}
            />,
        );

        expect(screen.getByText('BK-27-0000123')).toBeVisible();
        expect(screen.queryByText(say('patient'))).toBeNull();
    });
});
