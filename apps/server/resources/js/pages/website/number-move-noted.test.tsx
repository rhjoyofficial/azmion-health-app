// The objection link of a way back (plan-WP-08 decision 37, H-1): the account has left this number
// and is asked back, or the other way round. Here "This was not me" does not stop the request:
// support hears that both sides say the account is theirs and calls both numbers. A person who reads
// "this link does not work" or "the request was stopped" after that press would be told a falsehood.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import NumberMoveObject from './number-move-object';

const noted = (
    <NumberMoveObject
        state="noted"
        returns
        actions={{ confirm: null, home: '/' }}
    />
);

useLooks();

beforeEach(() => {
    setPageProps({});
});

describe.each(looks)(
    'number move objection, noted, %s, %s',
    (locale, theme) => {
        it('has one h1 and no axe violation', async () => {
            wear(theme);

            const { container } = renderKit(noted, { locale });

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('number move objection, noted', () => {
    it.each([
        [
            'en',
            'We have told our support team',
            'The request is not stopped yet. Someone else also says this account is theirs. We call both numbers before anything changes.',
            'Keep this phone switched on and answer our call.',
            'Go to the home page',
        ],
        [
            'bn',
            'আমরা সাপোর্ট টিমকে জানিয়েছি',
            'অনুরোধটি এখনো বন্ধ হয়নি। আরেকজনও বলছেন, অ্যাকাউন্টটি তাঁর। কিছু বদলানোর আগে আমরা দুই নম্বরেই ফোন করব।',
            'এই ফোনটি চালু রাখুন এবং আমাদের ফোন ধরুন।',
            'হোম পাতায় যান',
        ],
    ] as const)(
        '%s: says that support knows, that nothing is stopped yet, and the one thing to do',
        (locale, title, body, next, home) => {
            renderKit(noted, { locale });

            expect(screen.getByText(title)).toBeVisible();
            expect(screen.getByText(body)).toBeVisible();
            expect(screen.getByText(next)).toBeVisible();
            expect(screen.getByRole('link', { name: home })).toHaveAttribute(
                'href',
                '/',
            );
            expect(
                within(screen.getByRole('main')).queryByRole('button'),
            ).toBeNull();
        },
    );

    it('never says that the link does not work or that the request was stopped', () => {
        renderKit(noted);

        expect(screen.queryByText('This link does not work')).toBeNull();
        expect(screen.queryByText('The request was stopped')).toBeNull();
        expect(screen.queryByText(/stays on this number/)).toBeNull();
    });
});
