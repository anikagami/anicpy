@props([
    'label',
    'hint' => null,
    'copyable' => true,
])

{{--
    A labelled value with a button that copies it. The value is the slot, so it can be text or something Alpine fills in,
    and what is copied is what is shown.

    The clipboard API only exists on HTTPS and localhost, and a self hosted installation is often reached over plain HTTP,
    so the copy falls back to selecting the text and copying it with the browser's own command.
--}}
<div
    x-data="{
        copied: false,
        copy() {
            const text = this.$refs.value.innerText.trim()
            const done = () => {
                this.copied = true
                setTimeout(() => (this.copied = false), 1500)
            }

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done)

                return
            }

            const area = document.createElement('textarea')
            area.value = text
            area.style.position = 'fixed'
            area.style.opacity = '0'
            document.body.appendChild(area)
            area.select()

            try {
                if (document.execCommand('copy')) {
                    done()
                }
            } finally {
                area.remove()
            }
        },
    }"
    {{ $attributes->class('flex items-start justify-between gap-4 px-4 py-3') }}
>
    <div class="min-w-0 space-y-1">
        <flux:text size="sm" class="font-medium">{{ $label }}</flux:text>

        <div x-ref="value" class="break-words text-sm text-zinc-900 dark:text-white" data-test="copy-value">{{ $slot }}</div>

        @if ($hint)
            <flux:text size="sm">{{ $hint }}</flux:text>
        @endif
    </div>

    @if ($copyable)
        <flux:button type="button" size="sm" variant="ghost" x-on:click="copy()" :aria-label="__('Copy :label', ['label' => $label])" class="shrink-0" data-test="copy-button">
            <flux:icon.clipboard-document x-show="! copied" variant="micro" />
            <flux:icon.check x-show="copied" x-cloak variant="micro" class="text-green-600 dark:text-green-400" />
        </flux:button>
    @endif
</div>
