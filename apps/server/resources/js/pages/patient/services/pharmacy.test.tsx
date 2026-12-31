// Medicines for a pharmacy (PA-62, plan-WP-22 decisions 3 to 5): only what is ticked goes, with the yes, and nothing without it.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { pharmacyPage as page } from '@/kit/test/service-samples';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import PharmacyOrder from './pharmacy';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const say = (key: string) => w('en', `services.${key}`);

beforeEach(() => {
    setPageProps({});
    post.mockClear();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the page in %s',
    (_name, look) => {
        it('has nothing against a screen reader', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<PharmacyOrder {...page} />, {
                locale: look.locale,
            });

            await expectNoAxeViolations(container);
        });
    },
);

it('sends the ticked medicines with the yes, and nothing before the yes', async () => {
    const user = userEvent.setup();
    renderKit(<PharmacyOrder {...page} />);
    const send = () =>
        screen.getByRole('button', { name: say('pharmacy.send') });
    await user.click(screen.getByRole('checkbox', { name: /MOXACIL/ }));
    await user.click(screen.getByRole('radio', { name: /Green Pharmacy/ }));
    await user.type(
        screen.getByLabelText(new RegExp(say('lab.address'))),
        'House 7, Road 3',
    );
    expect(send()).toBeDisabled();

    await user.click(
        screen.getByRole('checkbox', { name: w('en', 'auth.agree_required') }),
    );
    await user.click(send());
    expect(post.mock.lastCall?.slice(0, 2)).toEqual([
        page.url,
        {
            version_id: 'v1',
            partner_id: 'p1',
            item_ids: ['i1'],
            upazila_id: 'u1',
            address: 'House 7, Road 3',
            agree: true,
            text_version: 1,
            text_locale: 'en',
            form_id: 'f1',
        },
    ]);
});

it('leads to the order that is under way', () => {
    renderKit(
        <PharmacyOrder
            {...page}
            whyNot="already_sent"
            orderUrl="/app/people/p1/orders/o1"
            pharmacies={null}
        />,
    );

    expect(
        screen.getByRole('link', { name: say('pharmacy.to_order') }),
    ).toHaveAttribute('href', '/app/people/p1/orders/o1');
    expect(
        screen.queryByRole('button', { name: say('pharmacy.send') }),
    ).toBeNull();
});
