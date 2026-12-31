// AD-25, AD-26, AD-27, AD-35 list pages (plan-WP-09 decisions 12, 13, 46): one page per kind with
// its versions and, for a manager, "New draft" (title, change note, start from the version in use
// or empty). Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { BASE, indexProps } from '@/kit/rules/test-fixtures';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RuleSetKindProp } from '@/types/admin-pages';
import RuleDataIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(BASE, { sampleMode: true });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'rule data list page, %s',
    (_name, look) => {
        it('has the kind title, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <RuleDataIndex {...indexProps()} />,
                {
                    locale: look.locale,
                },
            );

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: look.locale === 'en' ? 'Danger signs' : 'বিপদের লক্ষণ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getAllByText(
                    look.locale === 'en' ? /Rule data/ : /নিয়মের তথ্য/,
                ).length,
            ).toBeGreaterThan(0);
            expect(
                screen.getByRole('button', {
                    name: look.locale === 'en' ? 'New draft' : 'নতুন খসড়া',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('rule data list page', () => {
    it.each([
        ['medicine_rules', 'Medicine rule data'],
        ['danger_signs', 'Danger signs'],
        ['critical_values', 'Critical lab values'],
        ['helplines', 'Helplines'],
        ['hospitals', 'Hospitals'],
        ['helper_topics', 'Topics of the AI helper'],
        ['medicine_explanations', 'Medicine explanations'],
    ] as const)('%s has its own title', (kind: RuleSetKindProp, title) => {
        renderKit(<RuleDataIndex {...indexProps({ kind })} />);

        expect(
            screen.getByRole('heading', { level: 1, name: title }),
        ).toBeInTheDocument();
    });

    it('starts a draft from the version in use', async () => {
        const user = userEvent.setup();
        renderKit(<RuleDataIndex {...indexProps()} />);

        await user.click(screen.getByRole('button', { name: 'New draft' }));
        const sheet = screen.getByRole('dialog', { name: 'New draft' });
        await user.type(
            within(sheet).getByRole('textbox', { name: /Title/ }),
            'Winter signs',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: /Change note/ }),
            'Adds two signs.',
        );
        await user.click(
            within(sheet).getByRole('switch', {
                name: 'Start from the version in use',
            }),
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Start draft' }),
        );

        expect(post).toHaveBeenCalledWith(
            BASE,
            {
                title: 'Winter signs',
                changeNote: 'Adds two signs.',
                copyActive: true,
            },
            expect.any(Object),
        );
    });

    // The answer is the page of what was just made: it opens at its top.
    it('another page that comes opens at its top', async () => {
        const user = userEvent.setup();
        renderKit(<RuleDataIndex {...indexProps()} />);
        await user.click(screen.getByRole('button', { name: 'New draft' }));
        await user.click(screen.getByRole('button', { name: 'Start draft' }));
        const { preserveScroll } = post.mock.calls.at(-1)![2]!;

        expect(
            (preserveScroll as (page: object) => boolean)({
                component: 'admin/rule-data/show',
                props: {},
            }),
        ).toBe(false);
    });

    it('an empty draft by default', async () => {
        const user = userEvent.setup();
        renderKit(<RuleDataIndex {...indexProps()} />);

        await user.click(screen.getByRole('button', { name: 'New draft' }));
        const sheet = screen.getByRole('dialog', { name: 'New draft' });
        await user.type(
            within(sheet).getByRole('textbox', { name: /Title/ }),
            'A',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: /Change note/ }),
            'B',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Start draft' }),
        );

        expect(post).toHaveBeenCalledWith(
            BASE,
            { title: 'A', changeNote: 'B', copyActive: false },
            expect.any(Object),
        );
    });

    it('a reader gets no New draft button', () => {
        renderKit(
            <RuleDataIndex
                {...indexProps({
                    canManage: false,
                    actions: { createDraft: null },
                })}
            />,
        );

        expect(screen.queryByRole('button', { name: 'New draft' })).toBeNull();
        expect(screen.getByText('Winter signs')).toBeInTheDocument();
    });

    it('shows the server refusal of a copy', () => {
        setAdminPage(BASE, {
            errors: {
                copyActive:
                    'There is no version in use to copy yet. Start an empty draft.',
            },
        });
        renderKit(<RuleDataIndex {...indexProps()} />);

        expect(
            screen.getByText(
                'There is no version in use to copy yet. Start an empty draft.',
            ),
        ).toBeInTheDocument();
    });
});
