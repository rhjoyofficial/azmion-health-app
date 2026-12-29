// One press is one answer: the question is opened with Enter, on a wide screen. The cases are in pay-one-press-cases.ts.
import { vi } from 'vite-plus/test';
import { casesOfTheKey } from '@/kit/test/pay-one-press-cases';

vi.unmock('@inertiajs/react');

casesOfTheKey(1280, 'Enter');
