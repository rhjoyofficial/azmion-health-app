// AD-13 (plan-WP-11 decisions 25 to 29): each part only when the server sent it, what a save sends,
// and that an amount is whole taka within the bounds before it can be sent.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { specialitiesPage } from '@/kit/test/fee-fixtures';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import Specialities from './index';

const { catalogue, fees } = specialitiesPage;

/** What the last visit sent. */
const sent = () => vi.mocked(router).visit.mock.calls.at(-1);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/specialities');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-13, %s',
    (_name, look) => {
        it.each(['list', 'fees'] as const)(
            'the part %s has words for everything and no axe violation',
            async (part) => {
                applyTheme(look.theme);
                const { container } = renderKit(
                    <Specialities
                        catalogue={part === 'list' ? catalogue : null}
                        fees={part === 'fees' ? fees : null}
                    />,
                    { locale: look.locale },
                );

                expect(container.textContent).not.toMatch(/fees\.[a-z]/);
                expect(screen.queryByRole('tab')).toBeNull();
                await expectNoAxeViolations(container);
            },
        );
    },
);

it('shows both parts as tabs when the server sent both', async () => {
    renderKit(<Specialities {...specialitiesPage} />);

    expect(
        screen.getAllByRole('tab').map((tab) => tab.textContent?.trim()),
    ).toEqual([w('en', 'fees.specialities.tab.list'), w('en', 'fees.title')]);
    expect(screen.queryByText('1,500 ৳')).toBeNull();
    await userEvent.click(
        screen.getByRole('tab', { name: w('en', 'fees.title') }),
    );
    expect(screen.getByText('1,500 ৳')).toBeVisible();
});

describe('the list', () => {
    beforeEach(() => {
        renderKit(<Specialities catalogue={catalogue} fees={null} />);
    });

    it('shows a speciality in its department, with both names, its marks and its doctors', () => {
        const medicine = screen
            .getByRole('heading', { name: 'Medicine' })
            .closest('section') as HTMLElement;

        expect(within(medicine).getByText('মেডিসিন')).toBeVisible();
        expect(within(medicine).getByText('হৃদরোগ')).toBeVisible();
        expect(
            within(medicine).getByText(
                w('en', 'fees.speciality.doctors', { n: 3 }),
            ),
        ).toBeVisible();
        // A department that is off takes no new speciality.
        expect(
            screen.queryByRole('button', {
                name: w('en', 'fees.speciality.new_in', {
                    name: 'Old department',
                }),
            }),
        ).toBeNull();
        expect(
            screen.getByRole('link', {
                name: w('en', 'fees.specialities.document_types'),
            }),
        ).toHaveAttribute('href', '/admin/doctor-document-types');
    });

    it('asks for a reason only when a row is switched off, and sends the version', async () => {
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'fees.entry.edit_of', { name: 'Heart' }),
            }),
        );
        const save = screen.getByRole('button', { name: 'Save' });
        expect(save).toBeEnabled();
        expect(
            screen.queryByLabelText(like('en', 'admin_common.reason.label')),
        ).toBeNull();
        await userEvent.click(
            screen.getByRole('switch', { name: w('en', 'fees.entry.active') }),
        );
        expect(save).toBeDisabled();
        await userEvent.type(
            screen.getByLabelText(like('en', 'admin_common.reason.label')),
            'No heart doctor any more',
        );
        await userEvent.click(save);

        expect(sent()?.[0]).toBe('/admin/specialities/s-heart');
        expect(sent()?.[1]).toMatchObject({
            method: 'patch',
            data: {
                name_bn: 'হৃদরোগ',
                name_en: 'Heart',
                department_id: 'd-med',
                is_gp: false,
                sort: 2,
                is_active: false,
                version: 'v-heart',
                reason: 'No heart doctor any more',
            },
        });
    });

    it('says why a main speciality of doctors can not be switched off', async () => {
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'fees.entry.edit_of', {
                    name: 'General practice',
                }),
            }),
        );

        expect(
            screen.getByRole('switch', { name: w('en', 'fees.entry.active') }),
        ).toBeDisabled();
        expect(
            screen.getByText(w('en', 'fees.error.speciality_in_use', { n: 3 })),
        ).toBeVisible();
    });

    it('makes a new speciality in the department it was asked for, and shows a refusal on its field', async () => {
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'fees.speciality.new_in', { name: 'Medicine' }),
            }),
        );
        await userEvent.type(
            screen.getByLabelText(like('en', 'fees.entry.name_bn')),
            'চর্মরোগ',
        );
        await userEvent.type(
            screen.getByLabelText(like('en', 'fees.entry.name_en')),
            'Skin',
        );
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(sent()?.[0]).toBe('/admin/specialities');
        expect(sent()?.[1]?.method).toBe('post');
        expect(sent()?.[1]?.data).toEqual({
            name_bn: 'চর্মরোগ',
            name_en: 'Skin',
            department_id: 'd-med',
            is_gp: false,
            sort: 0,
            is_active: true,
        });
        sent()?.[1]?.onError?.({
            name_en: 'Another one already has this name.',
        });
        expect(
            await screen.findByText(/Another one already has this name/),
        ).toBeVisible();
        expect(
            screen.getByLabelText(like('en', 'fees.entry.name_en')),
        ).toHaveValue('Skin');
    });
});

describe('the fees', () => {
    // A vi.fn() of the test setup: no `this` to lose.
    // oxlint-disable-next-line typescript/unbound-method
    const post = vi.mocked(router).post;

    beforeEach(() => {
        renderKit(<Specialities catalogue={null} fees={fees} />);
    });

    it('shows the price in force, the waiting one with its day in Dhaka, and what is missing', () => {
        const table = screen.getByRole('table', {
            name: w('en', 'fees.table.caption', { name: 'Heart' }),
        });

        expect(within(table).getByText('1,500 ৳')).toBeVisible();
        expect(
            within(table).getByText('1,800 ৳ from 01/02/2027'),
        ).toBeVisible();
        expect(
            within(table).getAllByText(w('en', 'fees.table.none')),
        ).toHaveLength(7);
        expect(
            screen.getAllByText(w('en', 'fees.specialities.missing')),
        ).toHaveLength(1);
    });

    it.each(['12.5', '49', '20001', '-60', '5e2'])(
        'does not send %s taka',
        async (typed) => {
            await userEvent.click(
                screen.getByRole('button', {
                    name: w('en', 'fees.set_of', { name: 'Heart' }),
                }),
            );
            await userEvent.type(
                screen.getByLabelText(like('en', 'fees.field.amount')),
                typed,
            );
            await userEvent.type(
                screen.getByLabelText(like('en', 'admin_common.reason.label')),
                'New price',
            );

            expect(
                screen.getByRole('button', { name: w('en', 'fees.save') }),
            ).toBeDisabled();
        },
    );

    it('sends a whole number of taka, the day only when one is given, and keeps the form after a refusal', async () => {
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'fees.set_of', { name: 'Heart' }),
            }),
        );
        await userEvent.selectOptions(
            screen.getByLabelText(like('en', 'fees.field.mode')),
            'audio',
        );
        await userEvent.type(
            screen.getByLabelText(like('en', 'fees.field.amount')),
            '1,250',
        );
        await userEvent.type(
            screen.getByLabelText(like('en', 'admin_common.reason.label')),
            'New price',
        );
        const save = screen.getByRole('button', { name: w('en', 'fees.save') });
        await userEvent.click(save);

        expect(post.mock.calls[0][0]).toBe('/admin/specialities/s-heart/fees');
        expect(post.mock.calls[0][1]).toEqual({
            booking_kind: 'scheduled',
            mode: 'audio',
            fee_taka: 1250,
            reason: 'New price',
        });
        // A second click while it runs sends nothing.
        await userEvent.click(save);
        expect(post).toHaveBeenCalledTimes(1);

        const options = post.mock.calls[0][2];
        options?.onError?.({ form: 'Another fee is already waiting.' });
        options?.onFinish?.({} as never);
        expect(
            await screen.findByText('Another fee is already waiting.'),
        ).toBeVisible();
        expect(
            screen.getByLabelText(like('en', 'fees.field.amount')),
        ).toHaveValue('1,250');

        await userEvent.type(
            screen.getByLabelText(like('en', 'fees.field.day')),
            '01/02/2027',
        );
        await userEvent.click(save);
        expect(post.mock.calls[1][1]).toMatchObject({
            fee_taka: 1250,
            starts_on: '2027-02-01',
        });
    });

    it('withdraws a waiting price with a reason', async () => {
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'fees.table.withdraw_of', {
                    name: 'Heart',
                    kind: w('en', 'fees.kind.scheduled'),
                    mode: w('en', 'fees.mode.video'),
                }),
            }),
        );
        const dialog = within(screen.getByRole('alertdialog'));
        await userEvent.type(dialog.getByRole('textbox'), 'Too early');
        await userEvent.click(
            dialog.getByRole('button', { name: w('en', 'fees.withdraw') }),
        );

        expect(sent()?.[0]).toBe('/admin/specialities/s-heart/fees/f-next');
        expect(sent()?.[1]).toMatchObject({
            method: 'delete',
            data: { reason: 'Too early' },
        });
    });
});
