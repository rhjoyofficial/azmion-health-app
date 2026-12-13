// The R15 error page renders each status in both languages with no axe violation.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import ErrorScreen from './error';

describe.each(['en', 'bn'] as const)('error page, %s', (locale) => {
    it.each([403, 404, 422, 500, 503] as const)('status %s', async (status) => {
        const { container } = renderKit(<ErrorScreen status={status} />, {
            locale,
        });

        expect(screen.getByRole('main')).toHaveAttribute('id', 'main');
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? String(status) : /./,
        );
        await expectNoAxeViolations(container);
    });
});
