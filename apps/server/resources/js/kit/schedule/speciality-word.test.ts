// One word for the speciality in Bangla (browser walk N6): "বিভাগ" is the department of AD-13.
import { expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';

const word = 'বিশেষত্ব';

it.each([
    'schedule.field.speciality',
    'schedule.problem.not_own_speciality',
    'schedule.block.primary',
    'schedule.block.switched_off',
    'roster.field.speciality',
    'roster.left_out.speciality_missing',
    'roster.problem.speciality_missing',
    'roster.problem.speciality_needed',
])('%s', (key) => {
    expect(w('bn', key)).toContain(word);
    expect(w('bn', key)).not.toContain('বিভাগ');
});
