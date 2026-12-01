<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

#[Signature('password:reset {--email= : The email address of the account, when there is more than one}')]
#[Description('Set a new password for the administrator who forgot theirs, since the browser has no way to reset it')]
class ResetAdministratorPassword extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ResetsUserPasswords $resetter): int
    {
        $administrator = $this->account();

        if ($administrator === null) {
            return self::FAILURE;
        }

        $this->components->info("Setting a new password for {$administrator->name} <{$administrator->email}>.");

        $password = (string) $this->secret('New password');
        $passwordConfirmation = (string) $this->secret('Confirm new password');

        try {
            $resetter->reset($administrator, [
                'password' => $password,
                'password_confirmation' => $passwordConfirmation,
            ]);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->components->error($message);
                }
            }

            return self::FAILURE;
        }

        $this->components->info('The password was changed. You can now log in with it.');

        return self::SUCCESS;
    }

    /**
     * Get the account whose password is reset, or report why there is none.
     *
     * The installation has a single administrator, so the account needs no naming. The email address is only needed,
     * and asked for, should there be more than one account.
     */
    private function account(): ?User
    {
        $count = User::query()->count();

        if ($count === 0) {
            $this->components->error('There is no account yet. Create the administrator in the browser, or with php artisan admin:provision.');

            return null;
        }

        $email = (string) $this->option('email');

        if ($email === '' && $count > 1) {
            $email = (string) $this->ask('Email address');
        }

        if ($email === '') {
            return User::query()->sole();
        }

        $account = User::query()
            ->where('email', config('fortify.lowercase_usernames') ? Str::lower(trim($email)) : trim($email))
            ->first();

        if ($account === null) {
            $this->components->error("No account has the email address [{$email}].");
        }

        return $account;
    }
}
