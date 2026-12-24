// Verifier round 4, LOW 1: the server reads the theme from the `appearance` cookie. On a browser
// whose localStorage is empty (cleared, or a new tab profile) the cookie already holds the choice;
// starting up must keep it and copy it into storage, never write Light over a Night cookie.
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';

function cookieValue(name: string): string | undefined {
    return document.cookie
        .split('; ')
        .find((part) => part.startsWith(`${name}=`))
        ?.split('=')[1];
}

function clearCookie(name: string) {
    document.cookie = `${name}=;path=/;max-age=0`;
}

async function freshInitializeTheme() {
    vi.resetModules();

    return (await import('./use-appearance')).initializeTheme;
}

describe('initializeTheme', () => {
    beforeEach(() => {
        localStorage.clear();
        clearCookie('appearance');
        document.documentElement.className = '';
    });

    afterEach(() => {
        localStorage.clear();
        clearCookie('appearance');
        document.documentElement.className = '';
    });

    it.each(['dark', 'system'] as const)(
        'keeps a %s cookie when storage is empty, and copies it into storage',
        async (mode) => {
            document.cookie = `appearance=${mode};path=/`;
            const initializeTheme = await freshInitializeTheme();

            initializeTheme();

            expect(cookieValue('appearance')).toBe(mode);
            expect(localStorage.getItem('appearance')).toBe(mode);
        },
    );

    it('paints Night at once for a dark cookie', async () => {
        document.cookie = 'appearance=dark;path=/';
        const initializeTheme = await freshInitializeTheme();

        initializeTheme();

        expect(document.documentElement).toHaveClass('dark');
    });

    it('takes a cookie outside the allow-list as no choice: Light, and nothing written', async () => {
        document.cookie = 'appearance=purple;path=/';
        const initializeTheme = await freshInitializeTheme();

        initializeTheme();

        expect(document.documentElement).not.toHaveClass('dark');
        expect(document.documentElement.style.colorScheme).toBe('light');
        expect(localStorage.getItem('appearance')).toBeNull();
        expect(cookieValue('appearance')).toBe('purple');
    });

    it('starts Light without a choice, and writes neither cookie nor storage', async () => {
        const initializeTheme = await freshInitializeTheme();

        initializeTheme();

        expect(document.documentElement).not.toHaveClass('dark');
        expect(document.documentElement.style.colorScheme).toBe('light');
        expect(localStorage.getItem('appearance')).toBeNull();
        expect(cookieValue('appearance')).toBeUndefined();
    });

    it('keeps a stored choice as it is', async () => {
        localStorage.setItem('appearance', 'dark');
        document.cookie = 'appearance=dark;path=/';
        const initializeTheme = await freshInitializeTheme();

        initializeTheme();

        expect(localStorage.getItem('appearance')).toBe('dark');
        expect(cookieValue('appearance')).toBe('dark');
    });
});
