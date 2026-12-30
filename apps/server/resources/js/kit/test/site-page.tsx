// Shows a content page of the website in a component test, with the props the server would send, and the
// checks every one of them must pass (plan-WP-10 decisions 6, 38, 39 and lead decision G9).
import { screen, within } from '@testing-library/react';
import type { ComponentType, JSX } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import type { Locale } from '@/types/ui-kit';
import { LOOKS, applyTheme, lookName } from './admin';
import { renderKit } from './render';
import { expectNoAxeViolations, setPageProps } from './setup';
import { siteContentProps } from './site-fixtures-content';
import type { SiteContentProps } from './site-fixtures-content';
import { siteProps } from './site-props';

export function showSitePage<Name extends keyof SiteContentProps>(
    Page: ComponentType<SiteContentProps[Name]>,
    name: Name,
    {
        locale = 'en',
        props = {},
    }: { locale?: Locale; props?: Partial<SiteContentProps[Name]> } = {},
) {
    setPageProps(siteProps(locale), `/${locale}`);

    const all = {
        ...siteContentProps(locale)[name],
        ...props,
    } as SiteContentProps[Name] & JSX.IntrinsicAttributes;

    return renderKit(<Page {...all} />, { locale });
}

export const main = () => within(screen.getByRole('main'));

/** The levels of the headings inside the page, in order. */
const levels = () =>
    main()
        .getAllByRole('heading')
        .map((element) => Number(element.tagName.slice(1)));

/** The words of the page without the cards of doctors: the fee of a doctor is a fact, not a promise. */
function wordsOf(page: HTMLElement): string {
    const copy = page.cloneNode(true) as HTMLElement;
    for (const link of copy.querySelectorAll('a[href*="/doctors/"]')) {
        link.closest('li')?.remove();
    }

    return copy.textContent ?? '';
}

/** What the website never promises (lead decision G9), in both languages. */
const PROMISES =
    /(refund|money back|free follow|within \d+ minutes|in \d+ minutes|checked by a doctor|৳|BDT|রিফান্ড|টাকা ফেরত|ফ্রি|মিনিটে|যাচাই করেছেন)/i;

export function describeSitePage<Name extends keyof SiteContentProps>(
    Page: ComponentType<SiteContentProps[Name]>,
    name: Name,
): void {
    describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
        `${name}: %s`,
        (_name, look) => {
            it('one h1, headings in order, real links, no promise, axe clean', async () => {
                applyTheme(look.theme);
                const { container } = showSitePage(Page, name, {
                    locale: look.locale,
                });

                expect(
                    screen.getAllByRole('heading', { level: 1 }),
                ).toHaveLength(1);
                const order = levels();
                expect(order[0]).toBe(1);
                order.forEach((level, index) => {
                    if (index > 0) {
                        expect(level).toBeLessThanOrEqual(
                            order[index - 1]! + 1,
                        );
                    }
                });
                for (const link of main().queryAllByRole('link')) {
                    expect(link.getAttribute('href')).toMatch(
                        /^(\/(bn|en)([/#?]|$)|\/app\b|tel:\+?\d+$|mailto:[^?]+$|https:\/\/www\.google\.com\/maps\/|#)/,
                    );
                }
                const text = wordsOf(screen.getByRole('main'));
                expect(text).not.toMatch(PROMISES);
                // A word of the word files, never a bare key.
                expect(text).not.toMatch(
                    /\b(site|nav|feedback|data|common)\.[a-z_]+/,
                );
                await expectNoAxeViolations(container);
            });
        },
    );
}
