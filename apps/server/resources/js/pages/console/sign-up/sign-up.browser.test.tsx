// The pages of the doctor sign-up in the real browser (plan-WP-11 decisions 5 and 6): the number, the code, closed, the
// account. A doctor does this on a phone, before anybody can help.
import type { ReactElement } from 'react';
import { describe, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import type { SignUpStartPageProps } from '@/types/doctors-pages';
import SignUpAccount from './account';
import SignUpStart from './start';

const start: SignUpStartPageProps = {
    isOpen: true,
    step: 'phone',
    documentsNeeded: [
        { bn: 'বিএমডিসি নিবন্ধন সনদ', en: 'BMDC registration certificate' },
        { bn: 'জাতীয় পরিচয়পত্র', en: 'National ID card' },
    ],
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/console/sign-up/code',
        verifyCode: '/console/sign-up/verify',
        signIn: '/console/sign-in',
    },
};

const pages: [string, ReactElement][] = [
    ['number', <SignUpStart key="number" {...start} />],
    [
        'code',
        <SignUpStart
            key="code"
            {...start}
            step="code"
            phoneMasked="*******678"
        />,
    ],
    ['closed', <SignUpStart key="closed" {...start} isOpen={false} />],
    [
        'account',
        <SignUpAccount
            key="account"
            phoneMasked="*******678"
            sexes={['female', 'male', 'other']}
            languages={['bn', 'en', 'hi', 'ur', 'ar']}
            pinLength={6}
            problem={null}
            actions={{
                submit: '/console/sign-up/account',
                cancel: '/console/sign-up/cancel',
            }}
        />,
    ],
];

describe.each(pages)('%s', (name, element) => {
    it.each(
        combinations.flatMap((look) =>
            [390, 1440].map((width) => ({ ...look, width })),
        ),
    )('$width $locale $theme', async ({ width, locale, theme }) => {
        await page.viewport(width, 900);
        await renderKitPage(element, { locale, theme });
        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W11-sign-up-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        '360 wide with large text, %s',
        async (locale) => {
            await renderNarrow(element, { locale });
            await expectFitsNarrow();
        },
    );
});
