<?php

use App\Backup\BackupLock;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\ListVersion;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

test('profile page is displayed', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('profile.edit'))->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'test@example.com')
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    $user->refresh();

    expect($user->name)->toEqual('Test User');
    expect($user->email)->toEqual('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email is stored in lowercase so the user can still log in', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'Test@Example.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    expect($user->refresh()->email)->toEqual('test@example.com');

    $this->post(route('logout'));

    $this->post(route('login.store'), [
        'email' => 'Test@Example.com',
        'password' => 'password',
    ]);

    $this->assertAuthenticatedAs($user);
});

test('email must be unique regardless of case', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'Taken@Example.com')
        ->call('updateProfileInformation')
        ->assertHasErrors(['email']);
});

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', $user->email)
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser');

    $response
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull();
    expect(auth()->check())->toBeFalse();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'wrong-password')
        ->call('deleteUser');

    $response->assertHasErrors(['password']);

    expect($user->fresh())->not->toBeNull();
});

test('deleting the account also deletes every connected account with its snapshots, files and credentials', function () {
    Storage::fake('backups');
    $user = User::factory()->create();
    $this->actingAs($user);
    $first = Connection::factory()->create();
    $second = Connection::factory()->disconnected()->create();
    Credential::factory()->for($first)->create();
    BackupRun::factory()->for($first)->completed()->create();
    $files = [
        Archives::store($first, CanonicalEntries::populatedList(), '2026-11-01 03:00:00')->path,
        Archives::store($second, CanonicalEntries::populatedList(), '2026-11-01 03:00:00')->path,
    ];
    DeviceAuthorization::factory()->create();

    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull()
        ->and(Connection::query()->count())->toBe(0)
        ->and(Credential::query()->count())->toBe(0)
        ->and(Snapshot::query()->count())->toBe(0)
        ->and(ListVersion::query()->count())->toBe(0)
        ->and(BackupRun::query()->count())->toBe(0)
        ->and(DeviceAuthorization::query()->count())->toBe(0)
        ->and(Storage::disk('backups')->exists($files[0]))->toBeFalse()
        ->and(Storage::disk('backups')->exists($files[1]))->toBeFalse();
});

test('a wrong password deletes neither the login nor any backup', function () {
    Storage::fake('backups');
    $user = User::factory()->create();
    $this->actingAs($user);
    $connection = Connection::factory()->create();
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');

    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'not-the-password')
        ->call('deleteUser')
        ->assertHasErrors('password');

    expect($user->fresh())->not->toBeNull()
        ->and(Connection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeTrue();
});

test('deleting the account stops and keeps the login while a backup of a connected account is running', function () {
    Storage::fake('backups');
    $user = User::factory()->create();
    $this->actingAs($user);
    $connection = Connection::factory()->create(['username' => 'akira']);
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors('deletion')
        ->assertSee('A backup of akira is running');

    expect($user->fresh())->not->toBeNull()
        ->and(Connection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeTrue();

    $lock->release();
});

test('the confirmation says that every connected account, snapshot and file will be deleted, and offers to download them first', function () {
    Storage::fake('backups');
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->create();
    Connection::factory()->disconnected()->create();
    Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');

    Livewire::test('pages::settings.delete-user-modal')
        ->assertSee('Delete your account and all of its data?')
        ->assertSee('This permanently deletes everything in anicpy.')
        ->assertSee('2 connected accounts, with their stored credentials.')
        ->assertSee('1 snapshot')
        ->assertSee('and all of its files.')
        ->assertSee('This cannot be undone.')
        ->assertSeeHtml('data-test="delete-user-copy-prompt"')
        ->assertSeeHtml('href="'.route('snapshots.index').'"');
});

test('the confirmation does not offer to download snapshots when there are none', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.delete-user-modal')
        ->assertSee('0 connected accounts')
        ->assertDontSeeHtml('data-test="delete-user-copy-prompt"');
});

test('the confirmation warns that registration opens again, which anyone who can reach anicpy could use', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.delete-user-modal')
        ->assertSeeHtml('data-test="delete-user-registration-warning"')
        ->assertSee('Registration will open again.')
        ->assertSee('anyone who can reach it can create the first account and become its administrator')
        ->assertSee('If anicpy is publicly available');
});

test('deleting the account opens registration again for whoever reaches anicpy next', function () {
    $this->actingAs(User::factory()->create(['password' => 'password']));

    $this->get(route('register'))->assertNotFound();

    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors();

    $this->assertGuest();
    $this->get(route('register'))->assertOk()->assertSee('Create the administrator account');
});
