// "I lost my old number", what group D2 added for the person (plan-WP-08 decision 37):
// - nobody is told whether the old number has an account, so a mistyped number would wait for ever:
//   the last step says what to do when no word comes (review RW8D2, L-8);
// - after a support move the old PIN is gone: the last step says that a new one is asked (M-5);
// - a new number that has an account already (`phone_move_unavailable`) starts the page over: it
//   says why in plain words, that nothing was sent, and what to do.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { LostNumberPageProps } from '@/types/accounts-pages';
import LostNumber from './lost-number';

const props: LostNumberPageProps = {
    step: 'number',
    newPhoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    maxUploadMb: 10,
    evidenceKinds: ['nid_photo', 'birth_certificate'],
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/app/lost-number/code',
        verifyCode: '/app/lost-number/verify',
        submit: '/app/lost-number',
        changeNumber: '/app/lost-number/change-number',
        signIn: '/app/sign-in',
    },
};

beforeEach(() => {
    setPageProps({});
});

describe('lost number, after sending', () => {
    it.each([
        [
            'en',
            'If you hear nothing within 3 days, check the numbers and send the request again, or call support.',
            'When your account has moved, sign in with the new number. You will be asked to set a new PIN.',
        ],
        [
            'bn',
            '3 দিনের মধ্যে কোনো খবর না পেলে নম্বরগুলো মিলিয়ে দেখে আবার অনুরোধ পাঠান, অথবা সাপোর্টে ফোন করুন।',
            'অ্যাকাউন্টটি নতুন নম্বরে এলে সেই নম্বর দিয়ে সাইন ইন করুন। তখন নতুন একটি পিন সেট করতে বলা হবে।',
        ],
    ] as const)(
        '%s: says what to do when no word comes, and that a new PIN is asked after the move',
        (locale, silence, pin) => {
            renderKit(
                <LostNumber
                    {...props}
                    step="done"
                    newPhoneMasked="*******678"
                />,
                { locale },
            );

            const main = within(screen.getByRole('main'));

            expect(main.getByText(silence)).toBeVisible();
            expect(main.getByText(pin)).toBeVisible();
        },
    );
});

describe('lost number, a new number that has an account already', () => {
    it.each([
        [
            'en',
            'This new number already has an account, so another account cannot move to it. Use a different new number, or contact support.',
            'Your request was not sent. Start again: type your new number and we will send a new code.',
        ],
        [
            'bn',
            'এই নতুন নম্বরে আগে থেকেই একটি অ্যাকাউন্ট আছে, তাই অন্য অ্যাকাউন্ট এই নম্বরে আনা যাবে না। অন্য একটি নতুন নম্বর দিন, অথবা সাপোর্টে যোগাযোগ করুন।',
            'আপনার অনুরোধ পাঠানো হয়নি। আবার শুরু করুন: আপনার নতুন নম্বরটি লিখুন, আমরা নতুন একটি কোড পাঠাব।',
        ],
    ] as const)(
        '%s: says why, that nothing was sent, and what to do',
        (locale, why, again) => {
            const words =
                messagesFor(locale)['accounts_errors.phone_move_unavailable'];

            expect(words).toBe(why);

            setPageProps({ errors: { form: words } });
            renderKit(<LostNumber {...props} />, { locale });

            expect(screen.getByText(why).closest('[role="alert"]')).not.toBe(
                null,
            );
            expect(screen.getByText(again)).toBeVisible();
        },
    );
});
