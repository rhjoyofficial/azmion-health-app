// Token test (plan-WP-06 decision 1, R16, R24): the generated tokens.css holds exactly what the
// committed Figma export holds, both modes, and every text and icon pair meets WCAG 2.2 AA.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import { contrastRatio } from './contrast';

type Mode = 'Light' | 'Night';

interface FigmaTokens {
    meta: {
        collections: Record<string, { modes: Record<string, number> }>;
        textStyles: number;
        effectStyles: number;
    };
    color: Record<string, string>;
    size: Record<string, number>;
    theme: Record<string, Record<Mode, string>>;
    themeResolved: Record<string, Record<Mode, string>>;
    textStyles: Record<string, unknown>;
    effectStyles: Record<string, unknown>;
}

const tokens = JSON.parse(
    readFileSync(resolve('../../design/tokens/figma-tokens.json'), 'utf8'),
) as FigmaTokens;
const css = readFileSync(resolve('resources/css/tokens.css'), 'utf8');

// Owner decision 13 Dec (plan-WP-06 departure 24): AA values on top of the export.
interface Overrides {
    color: Record<string, string>;
    theme: Record<string, Partial<Record<Mode, string>>>;
}
const overrides = JSON.parse(
    readFileSync(resolve('../../design/tokens/aa-overrides.json'), 'utf8'),
) as Overrides;
const builtColor: Record<string, string> = {
    ...tokens.color,
    ...overrides.color,
};
const builtTheme: Record<string, Record<Mode, string>> = Object.fromEntries(
    Object.entries(tokens.theme).map(([name, modes]) => [
        name,
        { ...modes, ...overrides.theme[name] },
    ]),
);
const resolved = (name: string, mode: Mode) =>
    builtColor[builtTheme[name][mode]];

function block(selector: string): string {
    const start = css.indexOf(`\n${selector} {`);
    expect(start, `block ${selector}`).toBeGreaterThanOrEqual(0);

    return css.slice(start, css.indexOf('\n}', start));
}

function declarations(text: string): Map<string, string> {
    return new Map(
        [...text.matchAll(/^\s+(--[\w-]+):\s*([^;]+);/gm)].map((m) => [
            m[1],
            m[2].trim(),
        ]),
    );
}

const slug = (name: string) => name.replaceAll('/', '-');
const light = declarations(block(':root'));
const night = declarations(block('.dark'));

describe('figma-tokens.json', () => {
    it('holds exactly the counts the export read from Figma', () => {
        const { collections } = tokens.meta;

        expect(Object.keys(tokens.color)).toHaveLength(
            collections.Color.modes.Light,
        );
        expect(Object.keys(tokens.size)).toHaveLength(
            collections.Size.modes.Default,
        );
        expect(Object.keys(tokens.theme)).toHaveLength(
            collections.Theme.modes.Light,
        );
        expect(Object.keys(tokens.theme)).toHaveLength(
            collections.Theme.modes.Night,
        );
        expect(Object.keys(tokens.textStyles)).toHaveLength(
            tokens.meta.textStyles,
        );
        expect(Object.keys(tokens.effectStyles)).toHaveLength(
            tokens.meta.effectStyles,
        );
    });

    it('matches the values read from Figma on 13 Dec with get_variable_defs (plan cross-check)', () => {
        const read: Record<string, string> = {
            'primary/700': '#0A5F59',
            'primary/600': '#0E7C74',
            'primary/100': '#CDEBE6',
            'primary/50': '#E7F5F3',
            'ai/700': '#4636B8',
            'ai/600': '#5B47D6',
            'ai/50': '#F1EEFF',
            'perk/700': '#8A5F00',
            'perk/200': '#F5D98A',
            'perk/50': '#FFF6DE',
            'danger/600': '#C62828',
            'danger/50': '#FDECEC',
            'warning/700': '#B45309',
            'warning/50': '#FFF4E5',
            'success/600': '#1E7B45',
            'success/50': '#E7F6EC',
            'info/600': '#1D5FA8',
            'info/50': '#EAF2FC',
            'ink/900': '#0F1B2A',
            'ink/700': '#344054',
            'ink/500': '#667085',
            'ink/300': '#98A2B3',
            'line/200': '#E4E7EC',
            'bg/100': '#EEF2F4',
            'bg/50': '#F7F9FA',
            white: '#FFFFFF',
            'night/900': '#0B1220',
            'night/700': '#1C2636',
        };

        for (const [name, value] of Object.entries(read)) {
            expect(tokens.color[name], name).toBe(value);
        }
    });

    it('resolves every theme alias to its primitive', () => {
        for (const [name, modes] of Object.entries(tokens.theme)) {
            for (const mode of ['Light', 'Night'] as const) {
                expect(tokens.color[modes[mode]], `${name} ${mode}`).toBe(
                    tokens.themeResolved[name][mode],
                );
            }
        }
    });
});

describe('tokens.css', () => {
    it('declares every primitive with its exported value', () => {
        const primitives = [...light.keys()].filter((k) =>
            k.startsWith('--dorodi-'),
        );

        expect(primitives).toHaveLength(Object.keys(builtColor).length);

        for (const [name, value] of Object.entries(builtColor)) {
            // The formatter writes hex in lower case.
            expect(light.get(`--dorodi-${slug(name)}`), name).toBe(
                value.toLowerCase(),
            );
        }
    });

    it('declares every Theme variable in Light and in Night, pointing at the aliased primitive', () => {
        const themeNames = Object.keys(tokens.theme).map(
            (name) => `--${slug(name)}`,
        );

        expect([...night.keys()].sort()).toEqual([...themeNames].sort());

        for (const [name, modes] of Object.entries(builtTheme)) {
            expect(light.get(`--${slug(name)}`), `${name} Light`).toBe(
                `var(--dorodi-${slug(modes.Light)})`,
            );
            expect(night.get(`--${slug(name)}`), `${name} Night`).toBe(
                `var(--dorodi-${slug(modes.Night)})`,
            );
        }
    });

    it('has one type utility per Figma en/ text style', () => {
        const styles = Object.keys(tokens.textStyles)
            .filter((name) => name.startsWith('en/'))
            .map((name) => name.slice(3));

        expect(styles).toHaveLength(17);

        for (const style of styles) {
            expect(css, style).toContain(`@utility text-${style} {`);
        }
    });

    it('is the current output of build-tokens.mjs (no hand edit)', () => {
        expect(
            css.startsWith('/* GENERATED by scripts/tokens/build-tokens.mjs'),
        ).toBe(true);
    });
});

// Pairs the design uses for text (4.5:1) and for icons, focus rings and field borders (3:1,
// WCAG 1.4.11). text/disabled is exempt (WCAG 1.4.3 inactive components).
const surfaces = [
    'surface/page',
    'surface/card',
    'surface/raised',
    'surface/sunken',
];
const textPairs: [string, string][] = [
    ...[
        'text/primary',
        'text/secondary',
        'text/muted',
        'text/link',
        'text/danger',
    ].flatMap((text) => surfaces.map((s): [string, string] => [text, s])),
    ['text/primary', 'surface/primary-subtle'],
    ['text/secondary', 'surface/primary-subtle'],
    ['text/link', 'surface/primary-subtle'],
    ['text/primary', 'surface/ai-subtle'],
    ['text/on-primary', 'surface/primary'],
    ['text/danger', 'surface/danger-subtle'],
    ['text/warning', 'surface/warning-subtle'],
    ['text/success', 'surface/success-subtle'],
    ['text/info', 'surface/info-subtle'],
    ['text/primary', 'surface/danger-subtle'],
    ['text/primary', 'surface/warning-subtle'],
    ['text/primary', 'surface/success-subtle'],
    ['text/primary', 'surface/info-subtle'],
];
const graphicPairs: [string, string][] = [
    'icon/default',
    'icon/primary',
    'border/focus',
    'border/danger',
    'border/warning',
    'border/success',
    'border/info',
].flatMap((graphic) =>
    ['surface/page', 'surface/card', 'surface/raised'].map(
        (s): [string, string] => [graphic, s],
    ),
);

// R24: a failing Figma pair is never changed silently. The two pairs that failed in Figma are
// fixed by the owner-approved overrides (departure 24); with them, nothing may fail.
const knownOpen: string[] = [];

describe('AA overrides (owner decision 13 Dec)', () => {
    it('are exactly the approved values', () => {
        expect(overrides.color).toEqual({
            'ink/500': '#636D82',
            'danger/400': '#E5484D',
            'warning/700': '#A64C08',
        });
        expect(overrides.theme).toEqual({
            'border/danger': { Night: 'danger/400' },
        });
    });

    it('still differ from the Figma export (delete an entry once Figma carries it)', () => {
        expect(tokens.color['ink/500']).not.toBe(overrides.color['ink/500']);
        expect(tokens.color['danger/400']).toBeUndefined();
        expect(tokens.color['warning/700']).not.toBe(
            overrides.color['warning/700'],
        );
        expect(tokens.theme['border/danger'].Night).not.toBe('danger/400');
    });

    it('fix the pairs that failed in Figma', () => {
        expect(
            contrastRatio(
                resolved('text/muted', 'Light'),
                resolved('surface/sunken', 'Light'),
            ),
        ).toBeGreaterThanOrEqual(4.5);
        expect(
            contrastRatio(
                resolved('border/danger', 'Night'),
                resolved('surface/raised', 'Night'),
            ),
        ).toBeGreaterThanOrEqual(3);
        // Banner "sandbox" (Figma 53:1282): warning/700 title on warning/100, found by axe in the
        // browser (pnpm test:browser), 4.08:1 with the Figma value.
        expect(
            contrastRatio(
                builtColor['warning/700']!,
                builtColor['warning/100']!,
            ),
        ).toBeGreaterThanOrEqual(4.5);
    });
});

describe('contrast of every theme pair (WCAG 2.2 AA)', () => {
    it('meets 4.5:1 for text and 3:1 for graphics in both modes, except the listed open pairs', () => {
        const failing: string[] = [];

        for (const mode of ['Light', 'Night'] as const) {
            const check = (pairs: [string, string][], minimum: number) => {
                for (const [fg, bg] of pairs) {
                    const ratio = contrastRatio(
                        resolved(fg, mode),
                        resolved(bg, mode),
                    );

                    if (ratio < minimum) {
                        failing.push(`${mode} ${fg} on ${bg}`);
                    }
                }
            };

            check(textPairs, 4.5);
            check(graphicPairs, 3);
        }

        expect(failing.sort()).toEqual([...knownOpen].sort());
    });

    it('pins known ratios', () => {
        expect(contrastRatio('#FFFFFF', '#0E7C74')).toBeCloseTo(5.06, 2);
        expect(contrastRatio('#000000', '#FFFFFF')).toBeCloseTo(21, 5);
    });
});

// Verifier round 4, LOW 2: the boundary of a form control (switch track, checkbox and radio
// outline, text field border) is how a user finds the control, so it meets 3:1 (WCAG 2.2 1.4.11)
// against every surface it sits on, in Light and Night. These are the kit tokens hand-written in
// app.css (departures 30 and 31), resolved through the primitives of tokens.css.
describe('kit control boundaries (app.css) meet 3:1', () => {
    const appCss = readFileSync(resolve('resources/css/app.css'), 'utf8');
    const primitives = new Map(
        [...css.matchAll(/(--dorodi-[\w-]+):\s*(#[0-9a-fA-F]{6})/g)].map(
            (m) => [m[1], m[2]],
        ),
    );
    const appBlocks = (selector: string) =>
        [
            ...appCss.matchAll(
                new RegExp(
                    `\\n${selector.replace('.', '\\.')} \\{([^}]*)\\}`,
                    'g',
                ),
            ),
        ]
            .map((m) => declarations(`\n${m[1]}`))
            .reduce(
                (all, next) => new Map([...all, ...next]),
                new Map<string, string>(),
            );
    const kitLight = appBlocks(':root');
    const kitNight = new Map([...kitLight, ...appBlocks('.dark')]);
    const themeLight = light;
    const themeNight = new Map([...light, ...night]);

    const hex = (name: string, mode: Mode): string => {
        const kit = mode === 'Light' ? kitLight : kitNight;
        const theme = mode === 'Light' ? themeLight : themeNight;
        const value = kit.get(name) ?? theme.get(name);
        const variable = value?.match(/^var\((--dorodi-[\w-]+)\)$/)?.[1];
        const colour = variable ? primitives.get(variable) : undefined;

        expect(colour, `${mode} ${name} = ${value}`).toBeDefined();

        return colour!;
    };

    const boundaries = ['--surface-control-off', '--border-control'];
    const surfaces = ['--surface-page', '--surface-card', '--surface-raised'];

    it.each(['Light', 'Night'] as const)('%s', (mode) => {
        const failing = boundaries.flatMap((boundary) =>
            surfaces
                .map((surface) => ({
                    pair: `${boundary} on ${surface}`,
                    ratio: contrastRatio(
                        hex(boundary, mode),
                        hex(surface, mode),
                    ),
                }))
                .filter(({ ratio }) => ratio < 3)
                .map(({ pair, ratio }) => `${pair} ${ratio.toFixed(2)}:1`),
        );

        expect(failing).toEqual([]);
    });
});
