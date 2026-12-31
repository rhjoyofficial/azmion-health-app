// The list of misuse (plan-WP-25, AD-24): the list without a name, one line with the people behind it, and a decision with a note that
// does nothing by itself. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import Fraud from './index';
import { fraudPage, fraudRow, fraudSignalPage } from './samples';
import FraudSignal from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/fraud', { permissions: ['foundation.fraud.work'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the list of misuse, %s',
    (_name, look) => {
        it('has no axe violation and no word without a translation', async () => {
            applyTheme(look.theme);
            const list = renderKit(<Fraud {...fraudPage()} />, {
                locale: look.locale,
            });

            expect(list.container.textContent).not.toContain('admin_fraud.');
            await expectNoAxeViolations(list.container);
            list.unmount();

            const one = renderKit(<FraudSignal {...fraudSignalPage()} />, {
                locale: look.locale,
            });

            expect(one.container.textContent).not.toContain('admin_fraud.');
            await expectNoAxeViolations(one.container);
        }, 30_000);
    },
);

it('says that the two rules about devices see the app only, and that nothing is locked', () => {
    renderKit(<Fraud {...fraudPage()} />);

    expect(
        screen.getByText(
            'The two rules about devices see only the app. The website sends no mark of the device, so what happens in a browser is not in this list.',
        ),
    ).toBeVisible();
    expect(screen.getByText(/Nobody is locked by this list/)).toBeVisible();
    expect(
        screen.getByRole('link', { name: /Many people on one device/ }),
    ).toHaveAttribute('href', '/admin/fraud/f-1');
});

it('blames nobody for a flood of codes', () => {
    renderKit(
        <FraudSignal
            {...fraudSignalPage({
                line: {
                    ...fraudRow({
                        signal: 'otp_flood',
                        kind: 'number',
                        amount: 21,
                    }),
                    isAboutDevice: false,
                    network: null,
                    facts: [],
                },
                people: [],
            })}
        />,
    );

    expect(
        screen.getByText(/Somebody asked for many codes for one number/),
    ).toBeVisible();
    expect(
        screen.getByText(/It does not say that the owner of the number did it/),
    ).toBeVisible();
    expect(screen.queryByText('Rahima Begum')).toBeNull();
});

it('shows the people family by family, and that the mark of a device is only a hint', () => {
    renderKit(<FraudSignal {...fraudSignalPage({ morePeople: 4 })} />);
    const first = screen.getByText('Household 1').closest('li') as HTMLElement;

    expect(within(first).getByText('Rahima Begum')).toBeVisible();
    expect(within(first).getByText('Karim Ali')).toBeVisible();
    expect(within(first).queryByText('Jamal Mia')).toBeNull();
    expect(screen.getByText('And 4 more')).toBeVisible();
    expect(screen.getByText(/A hint, not a proof/)).toBeVisible();
});

it('decides with a note of ten letters', async () => {
    const user = userEvent.setup();
    renderKit(<FraudSignal {...fraudSignalPage()} />);
    await user.click(screen.getByRole('button', { name: 'Nothing wrong' }));
    const dialog = within(screen.getByRole('alertdialog'));

    expect(dialog.getByText(/quiet for 90 days/)).toBeVisible();
    await user.type(dialog.getByRole('textbox'), 'too short');
    await user.click(dialog.getByRole('button', { name: 'Nothing wrong' }));
    expect(post).not.toHaveBeenCalled();

    await user.type(dialog.getByRole('textbox'), ', now long enough');
    await user.click(dialog.getByRole('button', { name: 'Nothing wrong' }));
    expect(post).toHaveBeenCalledWith(
        '/admin/fraud/f-1/decide',
        { as: 'dismissed', note: 'too short, now long enough' },
        expect.anything(),
    );
});

it('says plainly when no login was found, and never that all is well', () => {
    renderKit(
        <FraudSignal
            {...fraudSignalPage({
                people: [],
                isNobodyFound: true,
                decideUrl: null,
            })}
        />,
    );
    expect(
        screen.getByText(/We found no login for this device any more/),
    ).toBeVisible();
    expect(screen.getByText(/Only an admin decides this one/)).toBeVisible();
    expect(screen.queryByText('This line is about no login.')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Nothing wrong' })).toBeNull();
});

it('has no button for who may only read, for the own side, and after a decision', () => {
    const none = () => {
        expect(screen.queryByRole('button', { name: 'Confirmed' })).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Nothing wrong' }),
        ).toBeNull();
    };
    const reader = renderKit(
        <FraudSignal {...fraudSignalPage({ decideUrl: null })} />,
    );
    none();
    reader.unmount();

    const own = renderKit(
        <FraudSignal
            {...fraudSignalPage({
                decideUrl: null,
                people: [],
                isOwnSide: true,
            })}
        />,
    );
    none();
    expect(screen.getByText(/A colleague decides this one/)).toBeVisible();
    own.unmount();

    renderKit(
        <FraudSignal
            {...fraudSignalPage({
                decideUrl: null,
                line: {
                    ...fraudSignalPage().line,
                    status: 'confirmed',
                },
                decision: {
                    byName: 'Ann Office',
                    at: '2027-06-03T10:00:00+06:00',
                    note: 'One person with nine logins',
                    quietUntil: '2027-09-01T10:00:00+06:00',
                },
            })}
        />,
    );
    none();
    expect(screen.getByText('One person with nine logins')).toBeVisible();
    expect(screen.getByText(/^Ann Office, /)).toBeVisible();
});
