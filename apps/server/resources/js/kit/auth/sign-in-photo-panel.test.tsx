// The sign-in photo panel (owner decision 14 Dec 2026, Figma WB-14, DC-01, AD-01): the panel words
// and the photo credit in both languages, the photo decorative (alt="", lazy, async, explicit size,
// AVIF then WebP), shown only from 1024 px (Tailwind `lg`), the admin panel dark over a scrim token.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { AuthSurface } from '@/types/auth-pages';
import { SignInPhotoPanel } from './sign-in-photo-panel';

beforeEach(() => {
    setPageProps({});
});

const words = {
    en: {
        patient_web: [
            'Registered doctors, from home',
            'No password. Only your mobile number.',
        ],
        console: [
            'See patients from Barguna to Dhaka, from your laptop or phone.',
            'Video, audio or chat. AI drafts your notes; you decide and sign.',
        ],
        admin: [
            'Staff sign in',
            'For operations, finance, content, medical lead, partners and health workers. Every action is logged.',
        ],
        credit: 'Photo: Unsplash / Pexels. People shown are models, not users.',
    },
    bn: {
        patient_web: [
            'ঘরে বসেই রেজিস্টার্ড ডাক্তার',
            'পাসওয়ার্ড লাগবে না। শুধু আপনার মোবাইল নম্বর।',
        ],
        console: [
            'বরগুনা থেকে ঢাকা, ল্যাপটপ বা ফোন থেকেই রোগী দেখুন।',
            'ভিডিও, অডিও বা চ্যাট। AI আপনার নোটের খসড়া লেখে; সিদ্ধান্ত ও সই আপনার।',
        ],
        admin: [
            'স্টাফ সাইন ইন',
            'অপারেশনস, ফাইন্যান্স, কনটেন্ট, মেডিকেল লিড, পার্টনার ও স্বাস্থ্যকর্মীদের জন্য। প্রতিটি কাজ লিখে রাখা হয়।',
        ],
        credit: 'ছবি: Unsplash / Pexels। ছবির মানুষেরা মডেল, ব্যবহারকারী নন।',
    },
} as const;

const surfaces: AuthSurface[] = ['patient_web', 'console', 'admin'];

const runs = (['en', 'bn'] as const).flatMap((locale) =>
    surfaces.map((surface) => ({ locale, surface })),
);

describe.each(runs)(
    'SignInPhotoPanel $surface, $locale',
    ({ locale, surface }) => {
        it('shows the panel words and the photo credit as readable text', () => {
            renderKit(<SignInPhotoPanel surface={surface} />, { locale });

            for (const line of words[locale][surface]) {
                expect(screen.getByText(line)).toBeInTheDocument();
            }

            expect(screen.getByText(words[locale].credit)).toBeInTheDocument();
        });

        it('has no axe violation', async () => {
            const { container } = renderKit(
                <main>
                    <SignInPhotoPanel surface={surface} />
                </main>,
                { locale },
            );

            await expectNoAxeViolations(container);
        });
    },
);

describe('SignInPhotoPanel', () => {
    it('the console panel names who it is for (DC-01 overline)', () => {
        renderKit(<SignInPhotoPanel surface="console" />);

        expect(screen.getByText('For BMDC registered doctors')).toHaveClass(
            'text-overline',
        );
    });

    it('is hidden below 1024 px and shown from it (display none, then lg:flex)', () => {
        const { container } = renderKit(
            <SignInPhotoPanel surface="patient_web" />,
        );
        const panel = container.firstElementChild as HTMLElement;

        expect(panel).toHaveAttribute('data-photo-panel', 'light');
        expect(panel).toHaveClass('hidden', 'lg:flex');
    });

    it('the photo is decorative: alt="", explicit size, lazy and async, AVIF first then WebP', () => {
        const { container } = renderKit(<SignInPhotoPanel surface="console" />);
        const image = container.querySelector('picture > img');

        expect(image).not.toBeNull();
        expect(image).toHaveAttribute('alt', '');
        expect(image).toHaveAttribute('width', '720');
        expect(image).toHaveAttribute('height', '900');
        expect(image).toHaveAttribute('loading', 'lazy');
        expect(image).toHaveAttribute('decoding', 'async');
        expect(image).toHaveAttribute(
            'src',
            '/images/sign-in/console-720.webp',
        );
        // The photo is not announced: no img role with a name.
        expect(screen.queryByRole('img')).toBeNull();

        const sources = [...container.querySelectorAll('picture > source')];
        expect(sources.map((source) => source.getAttribute('type'))).toEqual([
            'image/avif',
            'image/webp',
        ]);
        expect(sources[0]).toHaveAttribute(
            'srcset',
            '/images/sign-in/console-720.avif 720w, /images/sign-in/console-1064.avif 1064w',
        );
        expect(sources[0]).toHaveAttribute('sizes', '50vw');
    });

    it('each surface has its own photo', () => {
        const srcOf = (surface: AuthSurface) => {
            const { container, unmount } = renderKit(
                <SignInPhotoPanel surface={surface} />,
            );
            const src = container
                .querySelector('picture > img')
                ?.getAttribute('src');
            unmount();

            return src;
        };

        expect(srcOf('patient_web')).toBe('/images/sign-in/patient-720.webp');
        expect(srcOf('admin')).toBe('/images/sign-in/admin-720.webp');
    });

    it('the patient and console words sit on a card; the admin words sit on the dark scrim token', () => {
        const light = renderKit(<SignInPhotoPanel surface="console" />);
        expect(
            light.container.querySelector(
                '[data-photo-panel="light"] .bg-surface-card',
            ),
        ).not.toBeNull();
        light.unmount();

        const { container } = renderKit(<SignInPhotoPanel surface="admin" />);
        const panel = container.firstElementChild as HTMLElement;

        expect(panel).toHaveAttribute('data-photo-panel', 'dark');
        expect(panel.querySelector('.bg-surface-scrim-photo')).not.toBeNull();
        expect(screen.getByText('Staff sign in')).toHaveClass(
            'text-text-on-inverse',
        );
        expect(screen.getByText(words.en.credit)).toHaveClass(
            'text-text-on-inverse',
        );
    });
});
