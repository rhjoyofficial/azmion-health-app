// AD-37, the list of the message texts (plan-WP-15 decision 19): the name and the key of each message, its way, its SMS and what
// waits, a link to its page, and no box to type a word into. Both languages, Light and Night, axe clean.
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import MessageTexts from './index';
import { textList } from './samples';

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'message texts, %s',
    (_name, look) => {
        it('shows each message with what waits, and has no axe violation', async () => {
            applyTheme(look.theme);
            setAdminPage('/admin/message-texts');
            const { container } = renderKit(<MessageTexts {...textList()} />, {
                locale: look.locale,
            });
            const table = within(screen.getByRole('table'));
            const isEnglish = look.locale === 'en';

            expect(
                table.getByText(
                    isEnglish ? 'Bangla draft waits' : 'বাংলা খসড়া অপেক্ষায়',
                ),
            ).toBeInTheDocument();
            expect(
                table.getByText(
                    isEnglish ? 'Bangla 1, English 2' : 'বাংলা 1, ইংরেজি 2',
                ),
            ).toBeInTheDocument();
            expect(
                table.getByRole('link', { name: /booking\.confirmed/ }),
            ).toHaveAttribute('href', '/admin/message-texts/b-1');
            await expectNoAxeViolations(container);
        }, 30_000);
    },
);

it('has no box for a word: it would stand in the address', () => {
    setAdminPage('/admin/message-texts');
    renderKit(<MessageTexts {...textList()} />);

    expect(screen.queryByRole('searchbox')).toBeNull();
    expect(screen.queryByRole('textbox')).toBeNull();
});
