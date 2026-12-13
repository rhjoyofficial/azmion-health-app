import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { Button } from '@/kit/actions/button';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Skeleton } from './skeleton';
import { Progress, Spinner } from './spinner';
import { StateBlock } from './state-block';

describe('Spinner and Progress', () => {
    it('announces loading in the page language', () => {
        renderKit(<Spinner />, { locale: 'bn' });

        expect(screen.getByRole('status')).toHaveTextContent('লোড হচ্ছে');
    });

    it('a decorative spinner says nothing', () => {
        renderKit(<Spinner decorative />);

        expect(screen.queryByRole('status')).toBeNull();
    });

    it('a known progress bar carries its value, clamped to 0..100', () => {
        renderKit(<Progress value={140} />);

        expect(
            screen.getByRole('progressbar', { name: 'Progress' }),
        ).toHaveAttribute('aria-valuenow', '100');
    });

    it('an unknown progress bar has no value', () => {
        renderKit(<Progress label="Uploading" />);

        expect(
            screen.getByRole('progressbar', { name: 'Uploading' }),
        ).not.toHaveAttribute('aria-valuenow');
    });
});

describe('Skeleton', () => {
    it.each(['row', 'card', 'text'] as const)(
        'the %s skeleton is hidden from screen readers',
        (variant) => {
            const { container } = renderKit(<Skeleton variant={variant} />);

            expect(container.firstElementChild).toHaveAttribute(
                'aria-hidden',
                'true',
            );
        },
    );
});

describe('StateBlock', () => {
    it('empty: default words and an optional action', async () => {
        const { container } = renderKit(
            <StateBlock kind="empty" action={<Button>Add</Button>} />,
        );

        expect(screen.getByText('Nothing here yet')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Add' })).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('loading: a busy status with skeleton rows', () => {
        renderKit(<StateBlock kind="loading" rows={2} />);
        const status = screen.getByRole('status');

        expect(status).toHaveAttribute('aria-busy', 'true');
        expect(status).toHaveTextContent('Loading');
    });

    it('error: an alert with Try again that calls onRetry', async () => {
        const retry = vi.fn();
        renderKit(<StateBlock kind="error" onRetry={retry} />, {
            locale: 'bn',
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            'কিছু একটা সমস্যা হয়েছে',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'আবার চেষ্টা করুন' }),
        );
        expect(retry).toHaveBeenCalledOnce();
    });

    it.each([
        ['offline_cached', 'saved on this device'],
        ['ai_unavailable', 'AI helper is not available'],
        ['call_service_down', 'Calls are not available'],
        ['switched_off', 'switched off'],
    ] as const)('partial: names the reason %s', (reason, words) => {
        renderKit(<StateBlock kind="partial" reason={reason} />);

        expect(screen.getByRole('status')).toHaveTextContent(words);
    });

    it('offline: says so', async () => {
        const { container } = renderKit(<StateBlock kind="offline" />);

        expect(screen.getByRole('status')).toHaveTextContent('You are offline');
        await expectNoAxeViolations(container);
    });
});
