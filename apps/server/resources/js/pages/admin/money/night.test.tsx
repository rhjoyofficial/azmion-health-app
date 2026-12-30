// The comparison with the bank on the first page of finance (plan-WP-13 decision 42): every state says in
// words how it stands, and a calm sentence never stands beside a red one.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import MoneyHome from './index';
import { home, nights } from './samples';

type State = keyof typeof nights;
const states = Object.keys(nights) as State[];
const night = (word: string, values = {}) =>
    w('en', `money_office.night.${word}`, values);
const show = (state: State) => {
    renderKit(<MoneyHome {...home} night={nights[state]} />);

    return within(screen.getByRole('region', { name: night('title') }));
};

beforeEach(() => {
    setAdminPage('/admin/money', { permissions: ['payments.ledger.read'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the nightly check, %s',
    (_name, { locale, theme }) => {
        it.each(states)('%s is axe clean', async (state) => {
            applyTheme(theme);
            const { container } = renderKit(
                <MoneyHome {...home} night={nights[state]} />,
                { locale },
            );
            await expectNoAxeViolations(container);
        });
    },
);

const DONE = night('done', { night: '14/01/2027' });
const RED = night('red');
const MINUTES = night('took', { minutes: 11 });

it.each<[State, string[]]>([
    ['went well', [DONE, MINUTES]],
    ['never ran', [night('never')]],
    ['running', [night('running')]],
    ['some left', [DONE, night('left', { count: 12 }), night('took_short')]],
    ['limit reached', [DONE, night('limit', { count: '1,310' }), MINUTES]],
    ['red', [RED, MINUTES]],
    ['red with a number', [RED, night('red_left', { count: '1,240' })]],
    [
        'bank shut',
        [
            nights['bank shut'].bankShut,
            RED,
            night('red_left', { count: 58 }),
            MINUTES,
        ],
    ],
])('%s: says this and nothing else', (state, lines) => {
    show(state);
    const block = screen.getByRole('region', { name: night('title') });

    for (const line of lines) {
        expect(block).toHaveTextContent(line);
    }

    // The title, the lines, and the hidden word "Error:" of each red box.
    const length = lines.join('').length + night('title').length;
    const alarms = block.querySelectorAll('[data-tone="danger"]');
    const hidden = [...alarms].reduce(
        (sum, one) =>
            sum + (one.querySelector('.sr-only')?.textContent?.length ?? 0),
        0,
    );
    expect(block.textContent).toHaveLength(length + hidden);
});

// The server says red. A block that believes it alone would be calm here.
it('does not say that there is nothing to do when the bank cannot be asked', () => {
    renderKit(
        <MoneyHome
            {...home}
            night={{ ...nights['went well'], bankShut: 'The switch is off.' }}
        />,
    );

    expect(screen.getByText('The switch is off.')).toBeInTheDocument();
    expect(screen.queryByText(DONE)).toBeNull();
});

it('shows no block while the server sends none', () => {
    renderKit(
        <MoneyHome
            {...home}
            night={undefined}
            redDifferenceCount={undefined}
            differenceCount={3}
        />,
    );

    expect(screen.queryByText(night('title'))).toBeNull();
    expect(document.querySelector('[data-tone="danger"]')).toBeNull();
});

describe('the differences', () => {
    const card = (over: object) => {
        renderKit(<MoneyHome {...home} {...over} />);
        const words = w('en', 'money_office.home.differences');

        return within(screen.getByText(words).closest('li')!);
    };

    it('are a number with its age, and how many are red, and lead to their list', () => {
        const box = card({
            differenceCount: 7,
            differencesSince: '2027-01-03T20:10:00Z',
            redDifferenceCount: 2,
        });

        expect(box.getByText('7')).toBeInTheDocument();
        expect(
            box.getByText(
                w('en', 'money_office.home.oldest', { date: '04/01/2027' }),
            ),
        ).toBeInTheDocument();
        expect(
            box.getByText(
                w('en', 'money_office.home.red_differences', { count: 2 }),
            ),
        ).toBeInTheDocument();
        expect(box.getByRole('link')).toHaveAttribute(
            'href',
            '/admin/money/differences',
        );
    });

    it('have no age and no red word when there are none', () => {
        const box = card({ differenceCount: 0 });

        expect(box.getByText('0')).toBeInTheDocument();
        expect(box.queryByText(/2027|for too long/)).toBeNull();
    });
});
