<?php

use App\Accounts\GoogleSignIn;
use App\Enums\IdentityProvider;
use App\Models\User;
use App\Models\UserIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('lets users.password be null for Google-only accounts', function () {
    $password = collect(Schema::getColumns('users'))->firstWhere('name', 'password');

    expect($password['nullable'])->toBeTrue();

    $user = User::factory()->withoutPassword()->create();
    expect(DB::table('users')->where('id', $user->id)->value('password'))->toBeNull();
});

it('has user_identities with a user foreign key, one row per provider user id and one identity per provider per user', function () {
    expect(collect(Schema::getColumns('user_identities'))->pluck('name')->all())
        ->toBe(['id', 'user_id', 'provider', 'provider_user_id', 'created_at', 'updated_at']);

    $unique = collect(Schema::getIndexes('user_identities'))
        ->filter(fn (array $index) => $index['unique'] && ! $index['primary'])
        ->mapWithKeys(fn (array $index) => [$index['name'] => $index['columns']])
        ->sortKeys()
        ->all();
    expect($unique)->toBe([
        'user_identities_provider_provider_user_id_unique' => ['provider', 'provider_user_id'],
        // GoogleSignIn::link() tells the two violations apart by this name.
        GoogleSignIn::ONE_PER_PROVIDER_INDEX => ['user_id', 'provider'],
    ]);

    $foreign = collect(Schema::getForeignKeys('user_identities'))
        ->map(fn (array $fk) => [$fk['columns'], $fk['foreign_table'], $fk['foreign_columns']])
        ->all();
    expect($foreign)->toBe([[['user_id'], 'users', ['id']]]);
});

it('refuses a second identity with the same provider and provider user id', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    UserIdentity::query()->create(['user_id' => $first->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-1']);

    expect(fn () => UserIdentity::query()->create(['user_id' => $second->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-1']))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('refuses a second identity of the same provider for one user', function () {
    $user = User::factory()->create();
    UserIdentity::query()->create(['user_id' => $user->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-1']);

    expect(fn () => UserIdentity::query()->create(['user_id' => $user->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-2']))
        ->toThrow(QueryException::class, 'Duplicate entry');
    expect($user->identities()->pluck('provider_user_id')->all())->toBe(['sub-1']);
});

it('casts the provider to the IdentityProvider enum', function () {
    $user = User::factory()->create();
    $identity = UserIdentity::query()->create(['user_id' => $user->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-1']);

    $identity = UserIdentity::query()->findOrFail($identity->id);
    expect($identity->provider)->toBe(IdentityProvider::Google)
        ->and(DB::table('user_identities')->where('id', $identity->id)->value('provider'))->toBe('google')
        ->and($identity->user->is($user))->toBeTrue()
        ->and($user->identities()->pluck('provider_user_id')->all())->toBe(['sub-1']);
});

it('has google as the only identity provider', function () {
    expect(array_map(fn (IdentityProvider $p) => $p->value, IdentityProvider::cases()))->toBe(['google']);
});
