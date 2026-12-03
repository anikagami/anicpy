import { MonitorIcon, MoonIcon, SunIcon } from 'lucide-react';

import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTheme, type Theme } from '@/hooks/use-theme';

const options = [
    { value: 'light', label: 'Light', icon: SunIcon },
    { value: 'dark', label: 'Dark', icon: MoonIcon },
    { value: 'system', label: 'System', icon: MonitorIcon },
] as const satisfies ReadonlyArray<{ value: Theme; label: string; icon: typeof SunIcon }>;

export function ThemeSwitch({ className }: { className?: string }) {
    const { theme, setTheme } = useTheme();

    return (
        <ToggleGroup
            aria-label="Theme"
            variant="outline"
            size="sm"
            spacing={0}
            value={[theme]}
            onValueChange={([next]) => next && setTheme(next as Theme)}
            className={className}
        >
            {options.map(({ value, label, icon: Icon }) => (
                <ToggleGroupItem
                    key={value}
                    value={value}
                    aria-label={label}
                    title={label}
                    className="hover:bg-primary/10 hover:text-primary aria-pressed:bg-primary aria-pressed:text-primary-foreground aria-pressed:hover:bg-primary"
                >
                    <Icon />
                </ToggleGroupItem>
            ))}
        </ToggleGroup>
    );
}
