// A busy Button in a real browser: with the real CSS it still has its own name, it does not jump in
// size, its words are not seen under the ring, and axe is clean.
import { cleanup, screen } from '@testing-library/react';
import { Check } from 'lucide-react';
import { expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { Button } from './button';

const WORDS = { bn: 'আমার অ্যাকাউন্ট রাখুন', en: 'Keep my account' };

function BusyPage({ words, loading }: { words: string; loading: boolean }) {
    return (
        <main className="p-4">
            <h1>Busy</h1>
            <Button icon={Check} loading={loading}>
                {words}
            </Button>
        </main>
    );
}

it.each(combinations)(
    'keeps its name and its size while it is busy ($locale, $theme)',
    async ({ locale, theme }) => {
        const words = WORDS[locale];

        await renderKitPage(<BusyPage words={words} loading={false} />, {
            locale,
            theme,
        });

        const rest = screen.getByRole('button').getBoundingClientRect();

        cleanup();
        await renderKitPage(<BusyPage words={words} loading />, {
            locale,
            theme,
        });

        const busy = screen.getByRole('button');
        const box = busy.getBoundingClientRect();

        expect(busy).toHaveAttribute('aria-busy', 'true');
        expect(box.width).toBe(rest.width);
        expect(box.height).toBe(rest.height);
        expect(screen.getByText(words)).not.toBeVisible();
        expect(
            page.getByRole('button', { name: words, exact: true }).element(),
        ).toBe(busy);
        await expectNoAxeViolationsAll();
    },
);
