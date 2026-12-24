// The fixture props of the WP-18a pages (kit/test/vault-pages.ts) are what the page builders look at,
// so they must be props the server may really send: every state the plan names is there, and nothing
// a reader may not see has crept into an example. Their types are checked by `tsc`.
import { describe, expect, it } from 'vite-plus/test';
import { vaultPageStates } from './vault-pages';

const all = ['full', 'empty', 'loading', 'error', 'noRight', 'expired'];

/** The states each page can be in (plan-WP-18 and spec/06 WB-25: F, E, L, X, P, and an end that has passed). */
const wanted: Record<keyof typeof vaultPageStates, string[]> = {
    'patient/vault/index': [...all, 'caregiver', 'familyAdult'],
    'patient/vault/item': [
        ...all,
        'caregiver',
        'familyAdult',
        'hidden',
        'originalNotKept',
        'looksTheSame',
        'madeByDoctor',
    ],
    // Nothing to be empty: the form is the page.
    'patient/vault/add': all.filter((state) => state !== 'empty'),
    // Nothing on it ends.
    'patient/vault/timeline': all.filter((state) => state !== 'expired'),
    'patient/vault/shares': all,
    'patient/vault/share-new': all.filter((state) => state !== 'expired'),
    'console/shared-records/index': all,
    // Without a live share there is no page (404), so it is never empty.
    'console/shared-records/person': all.filter((state) => state !== 'empty'),
    'console/shared-records/item': all,
};

type Leaf = { path: string; key: string; value: unknown };

function leaves(value: unknown, path: string, key = ''): Leaf[] {
    if (value !== null && typeof value === 'object') {
        return [
            { path, key, value: null },
            ...Object.entries(value).flatMap(([name, inner]) =>
                leaves(
                    inner,
                    `${path}.${name}`,
                    Array.isArray(value) ? key : name,
                ),
            ),
        ];
    }

    return [{ path, key, value }];
}

const examples = Object.entries(vaultPageStates).flatMap(([page, states]) =>
    Object.entries(states).map(([state, example]) => ({
        page,
        state,
        example,
        found: leaves(example.props, `${page} ${state}`),
    })),
);

describe('fixture props of the vault pages', () => {
    it('has every state of every page', () => {
        for (const [page, states] of Object.entries(wanted)) {
            expect(
                Object.keys(
                    vaultPageStates[page as keyof typeof vaultPageStates],
                ).toSorted(),
                page,
            ).toEqual(states.toSorted());
        }
    });

    it('shows no page where the server answers 404, and one everywhere else', () => {
        for (const { page, state, example } of examples) {
            expect(example.props === null, `${page} ${state}`).toBe(
                example.status === 404,
            );
        }

        expect(vaultPageStates['patient/vault/shares'].noRight.status).toBe(
            404,
        );
        expect(
            vaultPageStates['console/shared-records/item'].expired.status,
        ).toBe(404);
    });

    it('gives the group of the own side to nobody else', () => {
        const others = examples.filter(
            ({ page, state }) =>
                page.startsWith('console/') ||
                state === 'caregiver' ||
                state === 'familyAdult',
        );
        expect(others.length).toBeGreaterThan(10);

        for (const { found } of others) {
            expect(
                found
                    .filter(({ key }) => /^own$|hid|original|dupl/i.test(key))
                    .map(({ path }) => path),
            ).toEqual([]);
        }
    });

    it('holds no phone number, and every picture is a signed link of its own surface', () => {
        for (const { page, found } of examples) {
            for (const { path, value } of found) {
                if (typeof value !== 'string') {
                    continue;
                }

                expect(value, path).not.toMatch(/(?:\+?88)?01[3-9]\d{8}/);

                if (value.includes('/vault/files/')) {
                    const surface = page.startsWith('console/')
                        ? 'console'
                        : 'app';
                    expect(value, path).toMatch(
                        new RegExp(
                            `^/${surface}/vault/files/[\\w-]+\\?expires=\\d+&signature=\\w+$`,
                        ),
                    );
                }
            }
        }
    });

    it('has addresses that only the routes of the plan could give', () => {
        const routes = [
            /^\/app\/people\/[\w-]+\/vault(\?.*)?$/,
            /^\/app\/people\/[\w-]+\/vault\/(add|timeline|items|uploads|shares)$/,
            /^\/app\/people\/[\w-]+\/vault\/items\/[\w-]+$/,
            /^\/app\/people\/[\w-]+\/vault\/shares\/(new(\?item=[\w-]+)?|doctors)$/,
            /^\/app\/people\/[\w-]+\/vault\/shares\/[\w-]+(\/extend)?$/,
            /^\/app\/people\/[\w-]+\/vault\/shares\/doctors\/[\w-]+$/,
            /^\/app\/people\/[\w-]+\/hidden-items(\/[\w-]+)?$/,
            /^\/(app|console)\/vault\/files\//,
            /^\/console\/shared-records(\/[\w-]+(\/items\/[\w-]+)?)?$/,
            /^\/app\/step-up$/,
        ];
        const wrong = examples.flatMap(({ found }) =>
            found
                .filter(
                    ({ value }) =>
                        typeof value === 'string' &&
                        value.startsWith('/') &&
                        !routes.some((route) => route.test(value)),
                )
                .map(({ path, value }) => `${path}: ${String(value)}`),
        );

        expect(wrong).toEqual([]);
    });
});
