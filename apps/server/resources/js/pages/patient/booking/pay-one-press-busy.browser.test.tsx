// One press is one answer: "Pay" is pressed again while it is busy, on a phone. The cases are in pay-one-press-cases.ts.
import { vi } from 'vite-plus/test';
import { casesOfTheBusyButton } from '@/kit/test/pay-one-press-cases';

vi.unmock('@inertiajs/react');

casesOfTheBusyButton(360);
