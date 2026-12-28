// One press is one answer: two presses in the window that asks, on a phone. The cases are in pay-one-press-cases.ts.
import { vi } from 'vite-plus/test';
import { casesOfTheWindow } from '@/kit/test/pay-one-press-cases';

vi.unmock('@inertiajs/react');

casesOfTheWindow(360);
