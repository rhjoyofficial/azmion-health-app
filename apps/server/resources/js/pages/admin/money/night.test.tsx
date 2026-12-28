// The nightly check on the first page of finance (plan-WP-13 decision 42): every state says in words how
// it stands, and "in order" only when every question was asked.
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

it.each<[State, string]>([
    ['went well', 'in_order'],
    ['never ran', 'never'],
    ['not finished', 'red'],
    ['limit reached', 'red'],
    ['bank shut', 'red'],
])('%s: one word says how it stands', (state, word) => {
    const block = show(state);

    for (const one of ['in_order', 'never', 'red', 'unfinished']) {
        expect(block.queryAllByText(night(one))).toHaveLength(
            one === word ? 1 : 0,
        );
    }
});

it('says when it ran and how long it took', () => {
    const block = show('went well');

    expect(block.getByText('14 Jan 2027')).toBeInTheDocument();
    expect(block.getByText(night('minutes', { n: 11 }))).toBeInTheDocument();
    expect(block.queryByText(night('not_asked'))).toBeNull();
});

it('gives no date and no end to a check that never ran', () => {
    const block = show('never ran');

    expect(block.queryByText(night('of'))).toBeNull();
    expect(block.queryByText(night('ended'))).toBeNull();
    expect(block.queryByText(night('took'))).toBeNull();
});

it('says that it has no end, and how many were not asked', () => {
    const block = show('not finished');

    expect(block.getByText(night('no_end'))).toBeInTheDocument();
    expect(block.getByText('1,240')).toBeInTheDocument();
    expect(block.queryByText(night('limit'))).toBeNull();
});

it('says that the limit of a day was the reason', () => {
    const block = show('limit reached');

    expect(block.getByText('310')).toBeInTheDocument();
    expect(block.getByText(night('limit'))).toBeInTheDocument();
    expect(block.getByText(night('seconds', { n: 45 }))).toBeInTheDocument();
});

it('says why the bank cannot be asked, in the words of the server', () => {
    const block = show('bank shut');

    expect(block.getByText(night('shut'))).toBeInTheDocument();
    expect(block.getByText(nights['bank shut'].bankShut)).toBeInTheDocument();
});

// The server says red. A block that believes it alone would call this one in order.
it.each([
    ['the bank is shut', { bankShut: 'The switch is off.' }],
    ['some were not asked', { notAsked: 3 }],
    ['it has no end', { endedAt: null, tookSeconds: null }],
])('is never in order when %s', (_why, but) => {
    renderKit(
        <MoneyHome {...home} night={{ ...nights['went well'], ...but }} />,
    );

    expect(screen.queryByText(night('in_order'))).toBeNull();
});

it('shows no block while the server sends none', () => {
    renderKit(<MoneyHome {...home} night={undefined} />);

    expect(screen.queryByText(night('title'))).toBeNull();
});

describe('the differences', () => {
    const card = (over: object) => {
        renderKit(<MoneyHome {...home} {...over} />);
        const words = w('en', 'money_office.home.differences');

        return within(screen.getByText(words).closest('li')!);
    };

    it('are a number with its age, and how many are red, without a link', () => {
        const box = card({
            differenceCount: 7,
            differencesSince: '2027-01-03T20:10:00Z',
            redDifferenceCount: 2,
        });

        expect(box.getByText('7')).toBeInTheDocument();
        expect(
            box.getByText(
                w('en', 'money_office.home.oldest', { date: '4 Jan 2027' }),
            ),
        ).toBeInTheDocument();
        expect(
            box.getByText(w('en', 'money_office.home.red', { n: 2 })),
        ).toBeInTheDocument();
        expect(box.queryByRole('link')).toBeNull();
    });

    it('have no age and no red word when there are none', () => {
        const box = card({ differenceCount: 0 });

        expect(box.getByText('0')).toBeInTheDocument();
        expect(box.queryByText(/2027|open too long/)).toBeNull();
    });
});
