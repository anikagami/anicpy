import { CheckIcon, CopyIcon } from 'lucide-react';
import { useRef, useState } from 'react';

import { Field, FieldDescription, FieldLabel } from '@/components/ui/field';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';

/** A value to copy into the provider's own form. Falls back to selecting the text where the clipboard is blocked. */
export function CopyField({ label, value, hint }: { label: string; value: string; hint?: string }) {
    const input = useRef<HTMLInputElement>(null);
    const [copied, setCopied] = useState(false);
    const id = `copy-${label.toLowerCase().replace(/\W+/g, '-')}`;

    async function copy() {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            input.current?.select();
        }
    }

    return (
        <Field>
            <FieldLabel htmlFor={id}>{label}</FieldLabel>
            <InputGroup>
                <InputGroupInput
                    ref={input}
                    id={id}
                    value={value}
                    readOnly
                    onFocus={(event) => event.target.select()}
                />
                <InputGroupAddon align="inline-end">
                    <InputGroupButton size="icon-xs" aria-label={`Copy ${label}`} onClick={copy}>
                        {copied ? <CheckIcon /> : <CopyIcon />}
                    </InputGroupButton>
                </InputGroupAddon>
            </InputGroup>
            {hint && <FieldDescription>{hint}</FieldDescription>}
        </Field>
    );
}
