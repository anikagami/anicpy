<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create the installation's administrator, which is the only account there ever is.
     *
     * Whether an account may still be created is decided again here, inside the transaction that creates it, because
     * the route and the command only look beforehand. SQLite takes the write lock when the transaction begins, so of
     * two registrations made at the same moment one waits for the other and then finds the administrator.
     *
     * @param  array<string, string>  $input
     *
     * @throws AdministratorAlreadyExistsException When the installation already has its administrator.
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input): User {
            if (! User::registrationIsOpen()) {
                throw new AdministratorAlreadyExistsException;
            }

            return User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);
        });
    }
}
