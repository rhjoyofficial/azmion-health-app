// WCAG 2.x contrast for #RRGGBB colours. The same formula as App\Core\Color\Contrast on the
// server; used by the token test and the gallery swatches. Rendering never trusts it alone:
// brand colours are checked on the server before they reach the page (plan-WP-06 decision 12).

function channel(value: number): number {
    const c = value / 255;

    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
}

/** Relative luminance of a #RRGGBB colour (0 black to 1 white). */
export function luminance(hex: string): number {
    const match = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex);

    if (!match) {
        throw new Error(`Not a #RRGGBB colour: ${hex}`);
    }

    const [r, g, b] = match
        .slice(1)
        .map((part) => channel(Number.parseInt(part, 16)));

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** Contrast ratio between two colours, 1 to 21. */
export function contrastRatio(a: string, b: string): number {
    const la = luminance(a);
    const lb = luminance(b);

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}
