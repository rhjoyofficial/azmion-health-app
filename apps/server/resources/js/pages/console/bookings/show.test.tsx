// One patient of the doctor (plan-WP-12 decisions 6, 24 and 27, group D): the answers in the language of
// the page, the recording that is fetched only on play, and what is said when there is nothing.
import { router } from '@inertiajs/react';
import { fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import ConsoleBooking from './show';
import { onePatient } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } });
});

const player = (locale: 'bn' | 'en' = 'en') =>
    screen.getByLabelText(w(locale, 'booking_office.own.voice_play'));

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'one patient, %s',
    (_name, { locale, theme }) => {
        it('shows what was written and said, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(
                <ConsoleBooking {...onePatient} />,
                { locale },
            );

            expect(player(locale)).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('one patient', () => {
    it.each([
        ['en', 'Since when?', 'A few days', 'No answer'],
        ['bn', 'কত দিন ধরে?', 'কয়েক দিন', 'উত্তর নেই'],
    ] as const)(
        'reads the questions in %s',
        (locale, question, answer, none) => {
            renderKit(<ConsoleBooking {...onePatient} />, { locale });

            expect(screen.getByText(question)).toBeInTheDocument();
            expect(screen.getByText(answer)).toBeInTheDocument();
            expect(screen.getByText(none)).toBeInTheDocument();
        },
    );

    it('keeps the name of the patient out of the title', () => {
        renderKit(<ConsoleBooking {...onePatient} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            /^One patient$/,
        );
    });

    it('fetches no sound before play, and offers a new link when the old one is over', async () => {
        renderKit(<ConsoleBooking {...onePatient} />);

        expect(player()).toHaveAttribute('preload', 'none');
        expect(player()).toHaveAttribute('controlslist', 'nodownload');
        fireEvent.error(player());
        await userEvent.click(
            screen.getByRole('button', { name: 'Get a new link' }),
        );

        expect(reload.mock.lastCall?.[0]).toMatchObject({ only: ['voice'] });
    });

    it.each([
        ['confirmed', /has written nothing yet/],
        ['completed', /^The patient has written nothing\.$/],
    ] as const)('says that nothing came, %s', (status, line) => {
        renderKit(
            <ConsoleBooking
                {...onePatient}
                booking={{ ...onePatient.booking, status }}
                questions={[]}
                answers={[]}
                voice={null}
            />,
        );

        expect(screen.getByText(line)).toBeInTheDocument();
        expect(screen.getByText('There is no recording.')).toBeInTheDocument();
    });
});
