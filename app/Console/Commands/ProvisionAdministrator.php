<?php

namespace App\Console\Commands;

use App\Actions\Fortify\AdministratorAlreadyExistsException;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

#[Signature('admin:provision {--name= : The administrator\'s name} {--email= : The administrator\'s email address}')]
#[Description('Create the single administrator account for this installation, as an alternative to registering in the browser')]
class ProvisionAdministrator extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CreatesNewUsers $creator): int
    {
        if (! User::registrationIsOpen()) {
            $this->components->error(AdministratorAlreadyExistsException::MESSAGE);

            return self::FAILURE;
        }

        $name = (string) ($this->option('name') ?: $this->ask('Name'));
        $email = (string) ($this->option('email') ?: $this->ask('Email address'));
        $password = (string) $this->secret('Password');
        $passwordConfirmation = (string) $this->secret('Confirm password');

        try {
            $administrator = $creator->create([
                'name' => $name,
                'email' => config('fortify.lowercase_usernames') ? Str::lower(trim($email)) : trim($email),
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
        } catch (AdministratorAlreadyExistsException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Administrator [{$administrator->email}] created. You can now log in.");

        return self::SUCCESS;
    }
}
