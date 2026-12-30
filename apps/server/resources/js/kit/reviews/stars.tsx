// Stars as a picture beside a number that is always there in words: colour and shape alone say nothing (spec/06, plan-WP-15 15c).
import { Star } from 'lucide-react';
import { cn } from '@/lib/utils';

const ALL = [1, 2, 3, 4, 5];

export function Stars({ count }: { count: number }) {
    return (
        <span aria-hidden className="inline-flex shrink-0 gap-0.5">
            {ALL.map((place) => (
                <Star
                    key={place}
                    strokeWidth={1.75}
                    className={cn(
                        'size-5',
                        place <= count
                            ? 'fill-current text-icon-primary'
                            : 'text-icon-default',
                    )}
                />
            ))}
        </span>
    );
}
