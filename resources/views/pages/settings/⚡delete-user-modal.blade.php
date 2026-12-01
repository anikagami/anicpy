<?php

use App\Backup\BackupInProgressException;
use App\Backup\ConnectionRemover;
use App\Concerns\PasswordValidationRules;
use App\Livewire\Actions\Logout;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    use PasswordValidationRules;

    public string $password = '';

    /**
     * Get what deleting the account takes with it besides the login.
     *
     * @return array{accounts: int, snapshots: int, storage: string}
     */
    #[Computed]
    public function summary(): array
    {
        return [
            'accounts' => Connection::query()->count(),
            'snapshots' => Snapshot::query()->count(),
            'storage' => Number::fileSize((int) Snapshot::query()->sum('size_bytes'), precision: 1),
        ];
    }

    /**
     * Delete everything: every connected account with its credentials, snapshots and files, and then the login.
     *
     * An account whose backup is running stops the deletion, and the login is kept. What was removed before that
     * stays removed, and deleting again finishes the job.
     */
    public function deleteUser(Logout $logout, ConnectionRemover $remover): void
    {
        $this->validate([
            'password' => $this->currentPasswordRules(),
        ]);

        foreach (Connection::query()->orderBy('id')->get() as $connection) {
            try {
                $remover->remove($connection);
            } catch (BackupInProgressException) {
                $this->addError('deletion', __('A backup of :account is running, so nothing more was deleted and your login is kept. Try again when it has finished.', ['account' => $connection->display_name ?? $connection->username]));

                return;
            }
        }

        DeviceAuthorization::query()->delete();

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }
}; ?>

<flux:modal name="confirm-user-deletion" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
    @php
        $summary = $this->summary;
    @endphp

    <form method="POST" wire:submit="deleteUser" class="space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Delete your account and all of its data?') }}</flux:heading>
        </div>

        <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('This permanently deletes everything in anicpy.')" data-test="delete-user-warning">
            <flux:callout.text>
                <ul class="list-disc space-y-1 ps-5">
                    <li>{{ __('Your login.') }}</li>
                    <li>{{ trans_choice(':count connected account, with its stored credentials.|:count connected accounts, with their stored credentials.', $summary['accounts']) }}</li>
                    <li>{{ trans_choice(':count snapshot (:size) and all of its files.|:count snapshots (:size) and all of their files.', $summary['snapshots'], ['size' => $summary['storage']]) }}</li>
                </ul>
                <span class="mt-2 block">{{ __('This cannot be undone.') }}</span>
            </flux:callout.text>
        </flux:callout>

        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Registration will open again.')" data-test="delete-user-registration-warning">
            <flux:callout.text>
                {{ __('Once your login is deleted, anicpy has no account, so anyone who can reach it can create the first account and become its administrator. If anicpy is publicly available, make sure no one else can reach it until you have created your new account.') }}
            </flux:callout.text>
        </flux:callout>

        @if ($summary['snapshots'] > 0)
            <flux:text data-test="delete-user-copy-prompt">
                {{ __('If you plan to keep these backups, copy the snapshot files first.') }}
                <flux:link :href="route('snapshots.index')" wire:navigate data-test="delete-user-snapshots-link">{{ __('Open your snapshots to download them') }}</flux:link>
            </flux:text>
        @endif

        @error('deletion')
            <flux:callout variant="danger" icon="x-circle" :heading="$message" data-test="delete-user-error" />
        @enderror

        <flux:input wire:model="password" :label="__('Enter your password to confirm')" type="password" viewable />

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>

            <flux:button variant="danger" type="submit" data-test="confirm-delete-user-button">
                {{ __('Delete everything') }}
            </flux:button>
        </div>
    </form>
</flux:modal>
