<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="current-password"
                :placeholder="__('Password')"
                viewable
            />

            <!-- Remember Me -->
            <flux:checkbox name="remember" :label="__('Remember me')" :checked="old('remember')" />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    {{ __('Log in') }}
                </flux:button>
            </div>
        </form>

        @if ($registrationIsOpen)
            <div class="space-x-1 text-center text-sm text-zinc-600 dark:text-zinc-400" data-test="register-link">
                <span>{{ __('No account exists yet.') }}</span>
                <flux:link :href="route('register')" wire:navigate>{{ __('Create the administrator account') }}</flux:link>
            </div>
        @endif
    </div>
</x-layouts::auth>
