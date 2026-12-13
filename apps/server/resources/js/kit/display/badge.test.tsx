import { screen } from '@testing-library/react';
import { Sparkles } from 'lucide-react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Badge } from './badge';
import type { BadgeTone } from './badge';

const tones: BadgeTone[] = [
    'neutral',
    'primary',
    'success',
    'warning',
    'danger',
    'info',
    'ai',
    'perk',
    'sample',
    'assisted',
    'follow-up',
];

describe('Badge', () => {
    it('has the 11 tones of 6:90, each with words', async () => {
        const { container } = renderKit(
            <div>
                {tones.map((tone) => (
                    <Badge
                        key={tone}
                        tone={tone}
                        icon={tone === 'ai' ? Sparkles : undefined}
                    >
                        {tone}
                    </Badge>
                ))}
            </div>,
        );

        for (const tone of tones) {
            expect(screen.getByText(tone)).toHaveAttribute('data-tone', tone);
        }
        await expectNoAxeViolations(container);
    });
});
