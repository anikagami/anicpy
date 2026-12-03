import { useCallback, useSyncExternalStore } from 'react';

export type Theme = 'light' | 'dark' | 'system';

const storageKey = 'theme';
const query = '(prefers-color-scheme: dark)';
const listeners = new Set<() => void>();

function stored(): Theme {
    const value = localStorage.getItem(storageKey);

    return value === 'light' || value === 'system' ? value : 'dark';
}

function apply(theme: Theme) {
    const dark = theme === 'dark' || (theme === 'system' && matchMedia(query).matches);
    const root = document.documentElement;

    // Every element changes colour at once; with a long list their transitions are what make the switch slow.
    root.classList.add('theme-switching');
    root.classList.toggle('dark', dark);
    void root.offsetHeight;
    requestAnimationFrame(() => root.classList.remove('theme-switching'));
}

function subscribe(listener: () => void) {
    listeners.add(listener);

    const media = matchMedia(query);
    const onSystemChange = () => {
        apply(stored());
        listener();
    };

    media.addEventListener('change', onSystemChange);

    return () => {
        listeners.delete(listener);
        media.removeEventListener('change', onSystemChange);
    };
}

export function useTheme() {
    const theme = useSyncExternalStore(subscribe, stored, (): Theme => 'dark');

    const setTheme = useCallback((next: Theme) => {
        localStorage.setItem(storageKey, next);
        apply(next);
        listeners.forEach((listener) => listener());
    }, []);

    return { theme, setTheme };
}
