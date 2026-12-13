// CR-12: the brand from settings, read and checked on the server (App\Core\Ui\BrandTheme).
// The Blade view paints it first; after a client-side visit this provider rewrites the same
// <style id="brand-theme"> element, so an admin's colour change shows on the next page load.
import { useEffect, useLayoutEffect } from 'react';
import type { ReactNode } from 'react';
import type { BrandProp } from '@/types/ui-kit';

const NAME = /^--[a-z0-9-]+$/;
const HEX = /^#[0-9A-Fa-f]{6}$/;

let brandName = 'Dorodi';

function setBrandName(name: string): void {
    brandName = name;
}

/** The brand name for the document title (read by createInertiaApp's title callback). */
export function currentBrandName(): string {
    return brandName;
}

/** The Light-only rule; names and values are checked again here (defence in depth). */
export function brandCss(vars: Record<string, string>): string {
    const lines = Object.entries(vars)
        .filter(([name, value]) => NAME.test(name) && HEX.test(value))
        .map(([name, value]) => `    ${name}: ${value};`);

    return [':root:not(.dark) {', ...lines, '}'].join('\n');
}

export function BrandThemeProvider({
    brand,
    children,
}: {
    brand: BrandProp;
    children: ReactNode;
}) {
    // Layout effect: runs before the page's <Head> effects, so the title takes the new name.
    useLayoutEffect(() => {
        setBrandName(brand.name);
    }, [brand.name]);

    useEffect(() => {
        const style = document.getElementById('brand-theme');

        if (style) {
            style.textContent = brandCss(brand.css_vars);
        }
    }, [brand.version, brand.css_vars]);

    return children;
}
