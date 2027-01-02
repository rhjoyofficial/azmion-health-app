// The word about a dangerous value on the pages of the console that ask the server again by themselves (walk, finding 48): each of them
// asks for the word and for the number in the menu, and only the desk rings.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { waitingValue } from '@/pages/console/duty/samples';
import { WaitingAlerts } from './waiting-alerts';

const source = (page: string) =>
    readFileSync(
        join(process.cwd(), 'resources/js/pages/console', page),
        'utf8',
    );

describe('a page that asks by itself', () => {
    it.each([
        'duty/index.tsx',
        'duty/board.tsx',
        'duty/queue.tsx',
        'home.tsx',
        'chats/index.tsx',
    ])('%s asks for the word and the number, and shows the word', (page) => {
        expect(source(page)).toContain('...ALERT_PARTS');
        expect(source(page)).toContain('<WaitingAlerts />');
    });

    it('the list of the values asks for the number of the menu: the word is the list itself', () => {
        expect(source('critical-alerts/index.tsx')).toContain("'menuCounts'");
    });
});

it.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the word is axe clean, %s',
    async (_name, { locale, theme }) => {
        applyTheme(theme);
        setPageProps({ dutyAlerts: waitingValue }, '/console');
        const { container } = renderKit(<WaitingAlerts />, { locale });

        expect(screen.getByRole('alert')).toBeInTheDocument();
        await expectNoAxeViolations(container);
    },
);

it('is nothing while nothing waits', () => {
    setPageProps({ dutyAlerts: null }, '/console');
    const { container } = renderKit(<WaitingAlerts />);

    expect(container).toBeEmptyDOMElement();
});
