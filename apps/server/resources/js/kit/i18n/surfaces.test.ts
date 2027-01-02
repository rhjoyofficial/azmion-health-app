// Words by area (plan-WP-10, lead decision K5): a page loads the word files of its area only (surfaces.ts).
// Read from the source, not from a few pages: for each page file every module it reaches is read, and a word
// of a file its area does not load fails with the line to add. The keys this reading cannot see are listed below.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import ts from 'typescript';
import { describe, expect, it } from 'vite-plus/test';
import { loadMessages } from './messages';
import { surfaceLoads, wordSurfaceOf } from './surfaces';
import type { WordSurface } from './surfaces';

const jsRoot = resolve('resources/js');
const langRoot = resolve('lang/json');
// `accounts_deletion` is never sent to a page: words the server sends to staff as text (CR-28).
const namespaces = readdirSync(langRoot).filter(
    (name) => name !== 'accounts_deletion',
);
const AREAS = [
    'site',
    'patient',
    'patient_home',
    'patient_money',
    'patient_call',
    'patient_now',
    'patient_videos',
    'patient_orders',
    'patient_review',
    'patient_assist',
    'patient_helper',
    'console',
    'console_call',
    'console_work',
    'admin',
] as const;

const loadedBy = (surface: WordSurface) =>
    namespaces.filter((name) => surfaceLoads(surface, name));
const slashes = (path: string) => path.replaceAll('\\', '/');
const nameOf = (file: string) => slashes(relative(jsRoot, file));

const IMPORT =
    /(?:^|\n)\s*(?:import|export)\s+(type\s)?[^'"`;]*?from\s*['"]([^'"]+)['"]|import\(\s*['"]([^'"]+)['"]|(?:^|\n)import\s*['"]([^'"]+)['"]/g;
// A key starts with the name of its file, also where the rest is filled in: `auth_errors.${code}`.
const WORD = new RegExp(`['"\`](${namespaces.join('|')})\\.[a-z0-9_$]`, 'g');
// The key of a permission in a menu looks like a word (`vault.records.read`) and is none. An item of the staff has a list of them.
const PERMISSION = /\bpermission: '[^']+'|\bpermissions: \[[^\]]*\]/g;
// The name of a live line looks like a word too: useEcho(`doctors.${doctorId}`, ...).
const CHANNEL = /\buseEcho\(\s*(['"`])[^'"`]*\1/g;
const wordsIn = (text: string) => [
    ...new Set(
        [
            ...text.replace(PERMISSION, '').replace(CHANNEL, '').matchAll(WORD),
        ].map((match) => match[1]!),
    ),
];

/**
 * This file holds the menus of three areas, and a page shows the menu of its own area only (`surface`,
 * proven below). So the two other menus are cut out before the file is read for a page.
 */
const MENUS = 'kit/auth/session-timeout-dialog.tsx';
const ACCOUNT_PAGE = 'kit/accounts/account-page.tsx';
const MENU_OF: Partial<Record<WordSurface, string>> = {
    patient: 'patient_web',
    patient_home: 'patient_web',
    patient_money: 'patient_web',
    patient_call: 'patient_web',
    patient_now: 'patient_web',
    patient_videos: 'patient_web',
    patient_orders: 'patient_web',
    patient_review: 'patient_web',
    patient_assist: 'patient_web',
    patient_helper: 'patient_web',
    console: 'console',
    console_call: 'console',
    console_work: 'console',
    admin: 'admin',
    admin_help: 'admin',
};

const parse = (file: string, text: string) =>
    ts.createSourceFile(
        file,
        text,
        ts.ScriptTarget.Latest,
        true,
        file.endsWith('x') ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
    );

function withOwnMenuOnly(file: string, menu: string): string {
    const text = readFileSync(file, 'utf8');
    const others: ts.ObjectLiteralElementLike[] = [];
    const visit = (node: ts.Node) => {
        if (
            ts.isVariableDeclaration(node) &&
            node.name.getText() === 'menus' &&
            node.initializer &&
            ts.isObjectLiteralExpression(node.initializer)
        ) {
            others.push(
                ...node.initializer.properties.filter(
                    (item) => item.name?.getText() !== menu,
                ),
            );
        }

        ts.forEachChild(node, visit);
    };
    visit(parse(file, text));

    if (others.length !== 2) {
        throw new Error(`The menus of the areas are not in ${MENUS} any more.`);
    }

    const own = others.reduceRight(
        (rest, item) => rest.slice(0, item.pos) + rest.slice(item.end),
        text,
    );

    return menu === 'admin'
        ? own
        : own.replace(/import \{ adminNav \} from [^\n]+\n/, '');
}

function fileOf(from: string, target: string): string | undefined {
    if (!/^(@\/|\.)/.test(target)) {
        return undefined;
    }

    const base = target.startsWith('@/')
        ? join(jsRoot, target.slice(2))
        : resolve(dirname(from), target);

    return ['.ts', '.tsx', '/index.ts', '/index.tsx', '']
        .map((end) => base + end)
        .find((path) => /\.tsx?$/.test(path) && existsSync(path));
}

type Look = { words: string[]; imports: string[] };
const looks = new Map<string, Look>();

function look(file: string, surface: WordSurface): Look {
    const menu = nameOf(file) === MENUS ? MENU_OF[surface] : undefined;
    const known = looks.get(`${menu} ${file}`);

    if (known) {
        return known;
    }

    const text = menu
        ? withOwnMenuOnly(file, menu)
        : readFileSync(file, 'utf8');
    const found = {
        words: wordsIn(text),
        // `import type` is gone after the build.
        imports: [...text.matchAll(IMPORT)]
            .filter((match) => match[1] === undefined)
            .map((match) => fileOf(file, match[2] ?? match[3] ?? match[4]!))
            .filter((path) => path !== undefined),
    };
    looks.set(`${menu} ${file}`, found);

    return found;
}

/** Every module the page reaches, with what stands around every page. */
function reachedBy(page: string, surface = wordSurfaceOf(page)): string[] {
    const seen = new Set<string>();
    const next = [
        join(jsRoot, 'pages', `${page}.tsx`),
        join(jsRoot, 'kit/theme/kit-root.tsx'),
        join(jsRoot, 'app.tsx'),
    ];

    while (next.length > 0) {
        const file = next.pop()!;

        if (!seen.has(file)) {
            seen.add(file);
            next.push(...look(file, surface).imports);
        }
    }

    return [...seen];
}

const usedBy = (page: string, surface = wordSurfaceOf(page)) =>
    reachedBy(page, surface).flatMap((file) =>
        look(file, surface).words.map((name) => ({ name, file: nameOf(file) })),
    );

/** One line for each word file the page needs and its area does not load: what is missing, what to do. */
const missing = (page: string, surface = wordSurfaceOf(page)) =>
    usedBy(page, surface)
        .filter(({ name }) => !loadedBy(surface).includes(name))
        .map(
            ({ name, file }) =>
                `${page} uses '${name}' (${file}): add '${name}' to the list '${surface}' in kit/i18n/surfaces.ts`,
        );

const pages = readdirSync(join(jsRoot, 'pages'), { recursive: true })
    .map((path) => slashes(String(path)))
    .filter((path) => path.endsWith('.tsx') && !path.includes('.test.'))
    .map((path) => path.replace(/\.tsx$/, ''));
const pagesOf = (surface: WordSurface) =>
    pages.filter((page) => wordSurfaceOf(page) === surface);

describe('the area of a page', () => {
    it.each<[string, WordSurface]>([
        ['website/home', 'site'],
        ['website/error', 'site'],
        // Opened from a text message, in the frame of the website, with the words of an account.
        ['website/freeze', 'patient'],
        ['website/number-move-object', 'patient'],
        ['patient/home', 'patient_home'],
        ['patient/auth/sign-in', 'patient'],
        ['patient/booking/steps', 'patient'],
        // The pages about money have the words of a patient and their own.
        ['patient/payments/pay', 'patient_money'],
        ['patient/payments/index', 'patient_money'],
        // So have the pages of a call.
        ['patient/calls/call', 'patient_call'],
        ['console/calls/call', 'console_call'],
        ['patient/instant/start', 'patient_now'],
        ['patient/instant/wait', 'patient_now'],
        ['patient/videos/index', 'patient_videos'],
        ['patient/videos/show', 'patient_videos'],
        ['patient/services/lab', 'patient_orders'],
        ['patient/orders/show', 'patient_orders'],
        ['patient/reviews/one', 'patient_review'],
        ['patient/assist/show', 'patient_assist'],
        ['patient/helper/index', 'patient_helper'],
        ['patient/doctor-chats/show', 'patient_helper'],
        ['console/home', 'console'],
        ['console/auth/sign-in', 'console'],
        ['admin/home', 'admin'],
        ['admin/auth/enrol', 'admin'],
        ['admin/hw/index', 'admin_help'],
        ['admin/hw/call', 'admin_help'],
        // The error page of every area has two word files, and the smallest list holds both.
        ['error', 'site'],
        ['dev/ui-kit', 'all'],
        ['dev/messages', 'all'],
        ['a/page/of/no/area', 'all'],
    ])('%s: %s', (page, surface) => {
        expect(wordSurfaceOf(page)).toBe(surface);
    });

    it('every area has pages, and no page but the developer pages loads everything', () => {
        expect(AREAS.filter((area) => pagesOf(area).length === 0)).toEqual([]);
        expect(
            pagesOf('all').filter((page) => !page.startsWith('dev/')),
        ).toEqual([]);
    });
});

describe('each page finds its words', () => {
    it('a file that is not on the list of the area fails, and the message says which line to add', () => {
        expect(missing('admin/home', 'site')).toContain(
            "admin/home uses 'admin_nav' (kit/navigation/admin-nav.ts): add 'admin_nav' to the list 'site' in kit/i18n/surfaces.ts",
        );
        expect(missing('website/freeze', 'site')).toContain(
            "website/freeze uses 'auth' (pages/website/freeze.tsx): add 'auth' to the list 'site' in kit/i18n/surfaces.ts",
        );
    });

    it.each(pages)('%s: every word is in a file its area loads', (page) => {
        expect(missing(page)).toEqual([]);
    });

    it.each(AREAS)('%s: no file on the list that no page uses', (area) => {
        const used = new Set(
            pagesOf(area).flatMap((page) =>
                usedBy(page).map(({ name }) => name),
            ),
        );

        expect(
            loadedBy(area)
                .filter((name) => !used.has(name))
                .map(
                    (name) =>
                        `no page uses '${name}': take it off the list '${area}' in kit/i18n/surfaces.ts`,
                ),
        ).toEqual([]);
    });
});

describe('what the reading rests on', () => {
    it('every key starts with the name of its file', () => {
        const odd = namespaces.flatMap((name) =>
            ['bn', 'en'].flatMap((locale) =>
                Object.keys(wordFile(name, locale)).filter(
                    (key) => !key.startsWith(`${name}.`),
                ),
            ),
        );

        expect(odd).toEqual([]);
    });

    // Reads every file the pages reach: about 2 seconds alone, more than the usual 5 on a busy PC.
    it('a page shows the menu of its own area', () => {
        // The two frames with a menu: AuthWorkArea takes the area, AccountPage is always the patient's.
        const framesOf = (file: string) =>
            [
                ...readFileSync(file, 'utf8').matchAll(
                    /<AuthWorkArea\b[^>]*?\bsurface=("[^"]*"|\{[^}]*\})|<AccountPage\b/g,
                ),
            ].map((match) => match[1] ?? '"patient_web"');
        const wrong = (
            [
                'patient',
                'patient_home',
                'patient_money',
                'patient_call',
                'patient_now',
                'patient_videos',
                'patient_orders',
                'patient_review',
                'patient_assist',
                'patient_helper',
                'console',
                'console_call',
                'admin',
            ] as const
        ).flatMap((area) =>
            pagesOf(area).flatMap((page) =>
                reachedBy(page)
                    .filter((file) => nameOf(file) !== ACCOUNT_PAGE)
                    .flatMap(framesOf)
                    .filter(
                        (surface) =>
                            surface !== `"${MENU_OF[area]}"` &&
                            // SecurityController: the page and the surface come from one route.
                            !(
                                surface === '{props.surface}' &&
                                page === `${area}/settings/security`
                            ),
                    )
                    .map((surface) => `${page}: ${surface}`),
            ),
        );

        expect(wrong).toEqual([]);
        expect(framesOf(join(jsRoot, ACCOUNT_PAGE))).toEqual(['"patient_web"']);
    }, 30_000);
});

// A key in a variable. The reading sees the key where it is written, not where t() gets it. So each such t() is
// listed with the file its keys are written in: the same file, a file the page has in hand, or the server.
const SAME_FILE: Record<string, string[]> = {
    'kit/accounts/consent-row.tsx': ['word'],
    'kit/accounts/scope-picker.tsx': ['scopeKey(scope, shared)'],
    'kit/admin/staff-invite-form.tsx': ['pair'],
    'kit/ai/proposals.tsx': ['key'],
    'kit/auth/code-step.tsx': [
        'key',
        'areaKey[surface]',
        'noticeKey[props.notice]',
    ],
    'kit/auth/sign-in-photo-panel.tsx': [
        'panel.overline',
        'panel.title',
        'panel.body',
    ],
    'kit/display/stat-tile.tsx': ['look.key'],
    'kit/display/status-badge.tsx': ['kit.key'],
    'kit/media/video-player.tsx': ['word'],
    'kit/rules/rule-words.ts': ['wordKey'],
    'pages/admin/history.tsx': ['key'],
    'pages/admin/settings/show.tsx': ['own'],
    'pages/patient/auth/keep-account.tsx': ['key'],
    'pages/patient/home.tsx': ['word'],
    'pages/website/doctors.tsx': ['word'],
    'pages/website/number-move-object.tsx': [
        'asks.title',
        'asks.body',
        'asks.lead',
        'effect',
        'asks.otherwise',
        'asks.confirm',
        'asks.movedTitle',
        'asks.movedBody',
    ],
    'pages/website/videos.tsx': ['word'],
    'pages/admin/money/ledger.tsx': [
        'accountWord(code)',
        'accountWord(account)',
    ],
};
// The only keys the server sends: the menu and the footer of the website. All other words of the server are text.
const SITE_LINKS = 'app/Modules/Web/Support/SiteLinks.php';
// `drawnBy`: only a page with this file shows those keys; the others carry the file for something else in it.
const OTHER_FILE: Record<
    string,
    { keys: string[]; from: string[]; drawnBy?: string }
> = {
    'kit/layouts/lite-layout.tsx': {
        keys: ['node.labelKey'],
        from: ['pages/dev/ui-kit/demo-menus.ts'],
    },
    'kit/navigation/sidebar.tsx': {
        keys: ['node.labelKey'],
        from: [MENUS, 'kit/navigation/admin-nav.ts'],
        // The top bar of the website takes its menu button from the same file.
        drawnBy: 'kit/layouts/work-area-layouts.tsx',
    },
    'kit/navigation/website-footer.tsx': {
        keys: ['column.titleKey', 'link.labelKey'],
        from: ['kit/navigation/website-links.ts', SITE_LINKS],
    },
    'kit/navigation/website-top-bar.tsx': {
        keys: ['link.labelKey'],
        from: ['kit/navigation/website-links.ts', SITE_LINKS],
    },
    'kit/schedule/block-sheet.tsx': {
        keys: ['problem.key'],
        from: ['kit/schedule/plan.ts'],
    },
    'pages/admin/doctors/cards/account-card.tsx': {
        keys: ['problem'],
        from: ['kit/admin/staff-invite-form.tsx'],
    },
    'pages/admin/home.tsx': {
        keys: ['page.labelKey'],
        from: ['kit/navigation/admin-nav.ts'],
    },
    'pages/admin/staff/show.tsx': {
        keys: ['problem'],
        from: ['kit/admin/staff-invite-form.tsx'],
    },
    'pages/patient/account/sharing.tsx': {
        keys: ['scopeKey(scope)', 'scopeKey(scope, true)'],
        from: ['kit/accounts/scope-picker.tsx'],
    },
};

/** True when each key this expression can give starts with the name of a word file. */
function isWritten(key: ts.Expression): boolean {
    if (
        ts.isParenthesizedExpression(key) ||
        ts.isAsExpression(key) ||
        ts.isNonNullExpression(key)
    ) {
        return isWritten(key.expression);
    }

    if (ts.isConditionalExpression(key)) {
        return isWritten(key.whenTrue) && isWritten(key.whenFalse);
    }

    const start = ts.isStringLiteralLike(key)
        ? key.text
        : ts.isTemplateExpression(key)
          ? key.head.text
          : '';

    return namespaces.some((name) => start.startsWith(`${name}.`));
}

function keysInVariables(file: string): string[] {
    const found = new Set<string>();
    const visit = (node: ts.Node) => {
        if (
            ts.isCallExpression(node) &&
            /(^|\.)t$/.test(node.expression.getText()) &&
            !(node.arguments[0] && isWritten(node.arguments[0]))
        ) {
            found.add(node.arguments[0]?.getText() ?? '');
        }

        ts.forEachChild(node, visit);
    };
    visit(parse(file, readFileSync(file, 'utf8')));

    return [...found];
}

describe('a key in a variable', () => {
    const everyFile = [...new Set(pages.flatMap((page) => reachedBy(page)))];

    // Reads every file the pages reach: about 2 seconds alone, more than the usual 5 on a busy PC.
    it('is on the list with the file that holds its keys', () => {
        const listed = Object.fromEntries([
            ...Object.entries(SAME_FILE),
            ...Object.entries(OTHER_FILE).map(([file, { keys }]) => [
                file,
                keys,
            ]),
        ]) as Record<string, string[]>;
        const found = Object.fromEntries(
            everyFile
                .map((file) => [nameOf(file), keysInVariables(file)] as const)
                .filter(([, keys]) => keys.length > 0),
        );

        expect(
            found,
            'A t() with a key in a variable: write in SAME_FILE or OTHER_FILE of surfaces.test.ts where its keys are written.',
        ).toEqual(listed);
    }, 30_000);

    it('t() has no other name, so that no call is overlooked', () => {
        const other = everyFile.filter((file) => {
            const text = readFileSync(file, 'utf8');

            return (
                /\bt:\s*\w+[^{}]*\}\s*=\s*useI18n\(/.test(text) ||
                [...text.matchAll(/(\w+)\??:\s*Translate\b/g)].some(
                    (match) => match[1] !== 't',
                )
            );
        });

        expect(other.map(nameOf)).toEqual([]);
    });

    it.each(Object.keys(SAME_FILE))('%s holds words', (file) => {
        expect(wordsIn(readFileSync(join(jsRoot, file), 'utf8'))).not.toEqual(
            [],
        );
    });

    it.each(Object.entries(OTHER_FILE))(
        '%s: a page that uses it has the keys or their words',
        (file, { from, drawnBy = file }) => {
            const wordsFrom = from
                .filter((source) => source !== SITE_LINKS)
                .map((source) =>
                    wordsIn(readFileSync(join(jsRoot, source), 'utf8')),
                );
            expect(wordsFrom).not.toContainEqual([]);

            const without = pages
                // A gallery page brings its own demo links, and it loads every word file.
                .filter((page) => wordSurfaceOf(page) !== 'all')
                .filter((page) => {
                    const reached = reachedBy(page).map(nameOf);
                    const loaded = loadedBy(wordSurfaceOf(page));

                    return (
                        reached.includes(drawnBy) &&
                        !from.some((source) => reached.includes(source)) &&
                        // The work areas carry the top bar of the website in a shared file, and show their own.
                        !wordsFrom.every((words) =>
                            words.every((name) => loaded.includes(name)),
                        )
                    );
                });

            expect(without).toEqual([]);
        },
    );

    it('the website loads every word the server names in its links', () => {
        const words = wordsIn(readFileSync(resolve(SITE_LINKS), 'utf8'));

        expect(words).toContain('nav');
        expect(words.filter((name) => !surfaceLoads('site', name))).toEqual([]);
    });
});

function wordFile(name: string, locale: string): Record<string, string> {
    return JSON.parse(
        readFileSync(join(langRoot, name, `${locale}.json`), 'utf8'),
    ) as Record<string, string>;
}

describe.each(['bn', 'en'] as const)('what is loaded, %s', (locale) => {
    const keysOf = (names: readonly string[]) =>
        names.flatMap((name) => Object.keys(wordFile(name, locale))).sort();

    it.each([...AREAS, 'all'] as const)(
        '%s: its own files, whole',
        async (surface) => {
            const words = Object.keys(
                await loadMessages(locale, surface),
            ).sort();

            expect(words).toEqual(keysOf(loadedBy(surface)));
        },
    );
});

describe('words that stay with the staff', () => {
    it('the pages about money and about a doctor now have words of their own, and the other pages of a patient do not carry them', () => {
        expect(loadedBy('patient_money')).toContain('payments');
        expect(loadedBy('patient')).not.toContain('payments');
        expect(loadedBy('patient_home')).toContain('home');
        expect(loadedBy('patient')).not.toContain('home');
        expect(loadedBy('patient_now')).toContain('queue');
        expect(loadedBy('patient_videos')).toContain('site_videos');
        expect(loadedBy('patient')).not.toContain('queue');
        expect(loadedBy('patient_orders')).toContain('services');
        expect(loadedBy('patient')).not.toContain('services');
    });

    it('the pages of a call have words of their own, and no other page carries them', () => {
        expect(loadedBy('patient_call')).toContain('call');
        expect(loadedBy('console_call')).toContain('call');
        expect(AREAS.filter((area) => loadedBy(area).includes('call'))).toEqual(
            ['patient_call', 'console_call', 'console_work'],
        );
    });

    it.each([
        'site',
        'patient',
        'patient_home',
        'patient_money',
        'patient_call',
        'patient_now',
        'patient_orders',
        'patient_review',
        'patient_assist',
        'patient_helper',
    ] as const)('%s: no word of the staff', (area) => {
        expect(
            loadedBy(area).filter((name) =>
                /^(admin_|settings_catalogue$|permissions$|dev$)/.test(name),
            ),
        ).toEqual([]);
    });

    // The server sends the names of settings and permissions as text, also to the admin panel.
    it.each(AREAS)('%s: no catalogue', (area) => {
        expect(
            loadedBy(area).filter((name) =>
                ['settings_catalogue', 'permissions', 'dev'].includes(name),
            ),
        ).toEqual([]);
    });

    it('`all` is every file but accounts_deletion', () => {
        expect(loadedBy('all')).toEqual(namespaces);
    });
});
