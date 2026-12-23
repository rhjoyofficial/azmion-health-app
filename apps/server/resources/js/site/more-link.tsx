// The button under a list that opens the whole of it (Figma WB-01, "all doctors").
import { Link } from '@inertiajs/react';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { buttonVariants } from '@/kit/actions/button';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export function MoreLink({
    href,
    back = false,
    className,
    children,
}: {
    href: string;
    /** The arrow points back, before the words. */
    back?: boolean;
    className?: string;
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            className={cn(
                buttonVariants({ variant: 'secondary' }),
                'group max-w-full self-start text-text-link max-md:self-stretch',
                className,
            )}
        >
            {back ? (
                <Icon
                    icon={ArrowLeft}
                    size="sm"
                    className="transition-transform group-hover:-translate-x-1 motion-reduce:transition-none"
                />
            ) : null}
            {children}
            {back ? null : (
                <Icon
                    icon={ArrowRight}
                    size="sm"
                    className="transition-transform group-hover:translate-x-1 motion-reduce:transition-none"
                />
            )}
        </Link>
    );
}
