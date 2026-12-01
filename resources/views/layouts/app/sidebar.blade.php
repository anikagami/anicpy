<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white lg:grid-cols-[minmax(16rem,1fr)_minmax(0,var(--container-6xl))_1fr]! dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 overscroll-auto! lg:w-full dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex w-full flex-1 flex-col gap-4 lg:ms-auto lg:max-w-56">
                <div class="flex justify-end">
                    <flux:radio.group x-data variant="segmented" size="sm" x-model="$flux.appearance" :aria-label="__('Theme')" data-test="theme-switcher">
                        <flux:radio value="light" icon="sun" :aria-label="__('Light')" :title="__('Light')" />
                        <flux:radio value="dark" icon="moon" :aria-label="__('Dark')" :title="__('Dark')" />
                        <flux:radio value="system" icon="computer-desktop" :aria-label="__('System')" :title="__('System')" />
                    </flux:radio.group>
                </div>

                <flux:sidebar.header class="relative justify-center!">
                    <a href="{{ route('dashboard') }}" wire:navigate class="flex flex-col items-center gap-2 rounded-xl p-2" data-test="sidebar-logo">
                        <img src="{{ asset('logo.png') }}" alt="{{ config('app.name') }}" class="size-32 -mb-3" />
                        <span class="text-5xl font-extrabold tracking-tight text-zinc-900 dark:text-white" data-test="sidebar-logo-text">ani<span class="text-accent-content">cpy</span></span>
                    </a>
                    <flux:sidebar.collapse class="absolute end-0 top-0 lg:hidden" />
                </flux:sidebar.header>

                <flux:sidebar.nav>
                    <flux:sidebar.group :heading="__('Backup')" class="grid">
                        <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                            {{ __('Dashboard') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="link" :href="route('connections.index')" :current="request()->routeIs('connections.index')" wire:navigate>
                            {{ __('Connections') }}
                        </flux:sidebar.item>
                        {{-- Shown under Connections once the MyAnimeList app is saved, and the moment the setup page saves it. --}}
                        <div
                            x-data="{ saved: @js(\App\Models\ProviderConfiguration::query()->where('provider', \App\Integrations\MyAnimeList\MyAnimeListAuthentication::PROVIDER)->whereNotNull('client_id')->exists()) }"
                            x-show="saved"
                            x-cloak
                            x-on:mal-app-saved.window="saved = true"
                            x-on:mal-app-reset.window="saved = false"
                            class="relative ps-9"
                        >
                            <span aria-hidden="true" class="pointer-events-none absolute start-5 -top-1 h-[calc(50%+0.25rem)] w-3 rounded-es-lg border-s border-b border-zinc-300 dark:border-zinc-600"></span>
                            <flux:sidebar.item :href="route('connections.myanimelist')" :current="request()->routeIs('connections.myanimelist')" wire:navigate data-test="sidebar-myanimelist">
                                {{ __('MyAnimeList') }}
                            </flux:sidebar.item>
                        </div>
                        {{-- The same for AniList. Its connector reaches up past MyAnimeList's entry while that one is shown. --}}
                        <div
                            x-data="{ saved: @js(\App\Models\ProviderConfiguration::query()->where('provider', \App\Integrations\AniList\AniListAuthentication::PROVIDER)->whereNotNull('client_id')->exists()), afterMal: @js(\App\Models\ProviderConfiguration::query()->where('provider', \App\Integrations\MyAnimeList\MyAnimeListAuthentication::PROVIDER)->whereNotNull('client_id')->exists()) }"
                            x-show="saved"
                            x-cloak
                            x-on:anilist-app-saved.window="saved = true"
                            x-on:anilist-app-reset.window="saved = false"
                            x-on:mal-app-saved.window="afterMal = true"
                            x-on:mal-app-reset.window="afterMal = false"
                            class="relative ps-9"
                        >
                            <span aria-hidden="true" x-bind:class="afterMal ? '-top-[calc(100%+0.25rem)] h-[calc(150%+0.25rem)]' : '-top-1 h-[calc(50%+0.25rem)]'" class="pointer-events-none absolute start-5 w-3 rounded-es-lg border-s border-b border-zinc-300 dark:border-zinc-600"></span>
                            <flux:sidebar.item :href="route('connections.anilist')" :current="request()->routeIs('connections.anilist')" wire:navigate data-test="sidebar-anilist">
                                {{ __('AniList') }}
                            </flux:sidebar.item>
                        </div>
                        <flux:sidebar.item icon="list-bullet" :href="route('anime-list.index')" :current="request()->routeIs('anime-list.*')" wire:navigate>
                            {{ __('Anime list') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="book-open" :href="route('manga-list.index')" :current="request()->routeIs('manga-list.*')" wire:navigate>
                            {{ __('Manga list') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="archive-box" :href="route('snapshots.index')" :current="request()->routeIs('snapshots.*')" wire:navigate>
                            {{ __('Snapshots') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="clock" :href="route('sync-history.index')" :current="request()->routeIs('sync-history.*')" wire:navigate>
                            {{ __('Synchronization history') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                    <flux:sidebar.group :heading="\App\Models\User::accountsAreEnabled() ? __('Account') : null" class="mt-2 grid">
                        <flux:sidebar.item icon="cog-6-tooth" :href="route(\App\Models\User::accountsAreEnabled() ? 'profile.edit' : 'backup-settings.edit')" :current="request()->is('settings', 'settings/*')" wire:navigate>
                            {{ __('Settings') }}
                        </flux:sidebar.item>

                        @accountsEnabled
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <flux:sidebar.item as="button" type="submit" icon="arrow-right-start-on-rectangle" data-test="logout-button">
                                    {{ __('Log out') }}
                                </flux:sidebar.item>
                            </form>
                        @endaccountsEnabled
                    </flux:sidebar.group>
                </flux:sidebar.nav>
            </div>
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            @accountsEnabled
                <flux:dropdown position="top" align="end">
                    <flux:profile
                        :initials="auth()->user()->initials()"
                        icon-trailing="chevron-down"
                    />

                    <flux:menu>
                        <flux:menu.radio.group>
                            <div class="p-0 text-sm font-normal">
                                <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                    <flux:avatar
                                        :name="auth()->user()->name"
                                        :initials="auth()->user()->initials()"
                                    />

                                    <div class="grid flex-1 text-start text-sm leading-tight">
                                        <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                        <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                    </div>
                                </div>
                            </div>
                        </flux:menu.radio.group>

                        <flux:menu.separator />

                        <flux:menu.radio.group>
                            <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                                {{ __('Settings') }}
                            </flux:menu.item>
                        </flux:menu.radio.group>

                        <flux:menu.separator />

                        <form method="POST" action="{{ route('logout') }}" class="w-full">
                            @csrf
                            <flux:menu.item
                                as="button"
                                type="submit"
                                icon="arrow-right-start-on-rectangle"
                                class="w-full cursor-pointer"
                                data-test="logout-button"
                            >
                                {{ __('Log out') }}
                            </flux:menu.item>
                        </form>
                    </flux:menu>
                </flux:dropdown>
            @endaccountsEnabled
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
