// TextInput 44:360 (text, search). 44 px high; use inside FormField for label, hint and error.
import { Search } from 'lucide-react';
import type { ComponentProps } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { fieldBox } from './field-styles';
import { useSwitchedOff } from './switched-off';

export type TextInputProps = Omit<ComponentProps<'input'>, 'type'> & {
    type?: 'text' | 'search' | 'email' | 'url' | 'password';
};

export function TextInput({
    type = 'text',
    className,
    ...props
}: TextInputProps) {
    const off = useSwitchedOff(props);

    if (type === 'search') {
        return (
            <span className="relative block">
                <Icon
                    icon={Search}
                    size="sm"
                    tone="default"
                    className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2"
                />
                <input
                    type="search"
                    className={cn(fieldBox, 'min-h-touch pl-9', className)}
                    {...props}
                    {...off}
                />
            </span>
        );
    }

    return (
        <input
            type={type}
            className={cn(fieldBox, 'min-h-touch', className)}
            {...props}
            {...off}
        />
    );
}
