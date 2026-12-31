// Disclosure (plan-WP-10 decision 21): a real button with aria-expanded inside a heading; the body is
// hidden while closed.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Disclosure } from './disclosure';

const words = {
    en: { question: 'How do I join a call?', answer: 'Press the button.' },
    bn: { question: 'কীভাবে কলে যোগ দেব?', answer: 'বোতামটি চাপুন।' },
};

describe('Disclosure', () => {
    it('is closed at first: the button says so and the body is hidden', () => {
        renderKit(
            <Disclosure title={words.en.question}>
                {words.en.answer}
            </Disclosure>,
        );

        const button = screen.getByRole('button', { name: words.en.question });
        expect(button).toHaveAttribute('aria-expanded', 'false');
        expect(screen.getByText(words.en.answer)).not.toBeVisible();
        expect(button.getAttribute('aria-controls')).toBe(
            screen.getByText(words.en.answer).id,
        );
    });

    it('opens and closes with a click, Enter and Space', async () => {
        const user = userEvent.setup();
        renderKit(
            <Disclosure title={words.en.question}>
                {words.en.answer}
            </Disclosure>,
        );
        const button = screen.getByRole('button', { name: words.en.question });
        const body = screen.getByText(words.en.answer);

        await user.click(button);
        expect(button).toHaveAttribute('aria-expanded', 'true');
        expect(body).toBeVisible();

        await user.keyboard('{Enter}');
        expect(button).toHaveAttribute('aria-expanded', 'false');
        expect(body).not.toBeVisible();

        await user.keyboard(' ');
        expect(body).toBeVisible();
        expect(button).toHaveFocus();
    });

    it('tells whoever asks when it opens and closes', async () => {
        const user = userEvent.setup();
        const said: boolean[] = [];
        renderKit(
            <Disclosure
                title={words.en.question}
                onOpenChange={(open) => said.push(open)}
            >
                {words.en.answer}
            </Disclosure>,
        );
        const button = screen.getByRole('button', { name: words.en.question });

        await user.click(button);
        await user.click(button);
        expect(said).toEqual([true, false]);
    });

    it('opens on its own: two rows do not touch each other', async () => {
        const user = userEvent.setup();
        renderKit(
            <>
                <Disclosure title="One">First body</Disclosure>
                <Disclosure title="Two">Second body</Disclosure>
            </>,
        );

        await user.click(screen.getByRole('button', { name: 'Two' }));
        expect(screen.getByText('First body')).not.toBeVisible();
        expect(screen.getByText('Second body')).toBeVisible();
    });

    it('can start open, with the title at the level the page needs', () => {
        renderKit(
            <Disclosure title={words.en.question} headingLevel={2} defaultOpen>
                {words.en.answer}
            </Disclosure>,
        );

        expect(
            screen.getByRole('heading', { level: 2, name: words.en.question }),
        ).toBeInTheDocument();
        expect(screen.getByText(words.en.answer)).toBeVisible();
    });

    it.each(['en', 'bn'] as const)('no axe violation, %s', async (locale) => {
        const { container } = renderKit(
            <main>
                <h1>FAQ</h1>
                <Disclosure title={words[locale].question} headingLevel={2}>
                    {words[locale].answer}
                </Disclosure>
                <Disclosure
                    title={words[locale].question}
                    headingLevel={2}
                    defaultOpen
                >
                    {words[locale].answer}
                </Disclosure>
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});
