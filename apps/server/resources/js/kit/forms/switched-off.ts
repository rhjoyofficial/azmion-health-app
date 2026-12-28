// A text field that is switched off while somebody stands in it, by their own Enter most of the time, keeps the focus: a browser
// takes the focus away from what is `disabled`, and the next Tab would begin at the top of the page. Until the focus goes on it is
// only to read, and says that it is off. Whoever is not in it finds it `disabled`, as always. Every text field of the kit takes this.
import { useState } from 'react';
import type { FocusEvent, KeyboardEvent } from 'react';

type Field = HTMLInputElement | HTMLTextAreaElement;

type Handed<E extends Field> = {
    disabled?: boolean;
    readOnly?: boolean;
    onFocus?: (event: FocusEvent<E>) => void;
    onBlur?: (event: FocusEvent<E>) => void;
    onKeyDown?: (event: KeyboardEvent<E>) => void;
};

/** What the field gets, after its other props. */
export function useSwitchedOff<E extends Field>({
    disabled = false,
    readOnly,
    onFocus,
    onBlur,
    onKeyDown,
}: Handed<E>) {
    const [isIn, setIn] = useState(false);
    const isHeld = disabled && isIn;

    return {
        disabled: disabled && !isIn,
        readOnly: isHeld || readOnly,
        ...(isHeld ? { 'aria-disabled': true } : {}),
        onFocus: (event: FocusEvent<E>) => {
            setIn(true);
            onFocus?.(event);
        },
        onBlur: (event: FocusEvent<E>) => {
            // Another window came to the front: the focus is still here when this one is back.
            if (document.activeElement !== event.currentTarget) {
                setIn(false);
            }
            onBlur?.(event);
        },
        onKeyDown: (event: KeyboardEvent<E>) => {
            if (!isHeld) {
                onKeyDown?.(event);
            } else if (event.key === 'Enter') {
                // It would send the form once more.
                event.preventDefault();
            }
        },
    };
}
