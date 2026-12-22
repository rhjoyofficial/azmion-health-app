// The doctor card on a small phone in the real browser (`pnpm test:browser`): jsdom has no layout, so
// only this file sees a card that grows wider than its place.
import { describe, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { DoctorCard } from './doctor-card';
import type { DoctorCardData } from './doctor-card';

const doctor: DoctorCardData = {
    id: '0193c1a0-0000-7000-8000-000000000001',
    name: 'Averyveryveryveryveryverylongnamewithoutanyspaceatall Chowdhury',
    title: 'Dr.',
    photoUrl: null,
    photoSmallUrl: null,
    specialities: ['Medicine', 'Cardiology'],
    qualificationLine: 'MBBS, FCPS (Medicine)',
    bmdcNumber: `SAMPLE-${'A'.repeat(50)}`,
    languages: ['bn', 'en'],
    sex: 'female',
    feeFromTaka: 1200,
    nextFreeAt: '2027-01-15T09:30:00Z',
    isSample: true,
};

describe('doctor card at 360 px with large text', () => {
    it.each(['bn', 'en'] as const)(
        'keeps a name and a number without spaces inside a plain grid (%s)',
        async (locale) => {
            await page.viewport(360, 900);
            await renderKitPage(
                <main className="grid gap-3 bg-surface-page p-4">
                    <h1 className="text-h1 text-text-primary">Doctors</h1>
                    <DoctorCard doctor={doctor} headingLevel={2} />
                    <DoctorCard doctor={doctor} headingLevel={2} href="/x" />
                </main>,
                { locale, largeText: true },
            );

            expectFits(360);
            await expectNoAxeViolationsAll();
        },
    );
});
