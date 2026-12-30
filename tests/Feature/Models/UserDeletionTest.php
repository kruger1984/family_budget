<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;

beforeEach(function (): void {
    $this->user = User::factory()->create(['name' => 'Olena', 'email' => 'olena@example.com']);
    $this->family = Family::factory()->create(['owner_id' => $this->user->id]);
    $this->personal = Account::factory()->create(['user_id' => $this->user->id, 'currency' => Currency::USD]);
    $this->shared = Account::factory()->create(['user_id' => null, 'family_id' => $this->family->id, 'currency' => Currency::UAH]);
});

function addMember(Family $family, Role $role = Role::Member): User
{
    $member = User::factory()->create();
    $family->members()->attach($member->id, ['role' => $role]);

    return $member;
}

function roleIn(Family $family, User $user): string
{
    return DB::table('family_user')->where('family_id', $family->id)->where('user_id', $user->id)->value('role');
}

function socialLogin(string $email, ?string $name = 'Olena', string $provider = 'google'): TestResponse
{
    $socialUser = Mockery::mock(SocialiteUser::class);
    $socialUser->shouldReceive('getId')->andReturn('social-id');
    $socialUser->shouldReceive('getEmail')->andReturn($email);
    $socialUser->shouldReceive('getName')->andReturn($name);
    $socialUser->shouldReceive('getAvatar')->andReturn(null);
    Socialite::shouldReceive('driver->userFromToken')->andReturn($socialUser);

    return test()->postJson('/api/auth/social', ['provider' => $provider, 'token' => 'token']);
}

it('keeps the transactions of a deleted user and shows their name to the family', function (): void {
    $member = addMember($this->family);
    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->shared->id,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $this->user->delete();

    $request = fn () => $this->actingAs($member, 'sanctum')
        ->withHeader('X-Family-Id', (string) $this->family->id)
        ->getJson('/api/v1/transactions')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $request()->assertJsonPath('data.0.user', ['id' => $this->user->id, 'name' => 'Olena', 'is_deleted' => true]);

    $this->user->forceDelete();

    $request()->assertJsonPath('data.0.user_id', null)->assertJsonPath('data.0.user', null);
    expect($this->shared->fresh()->balance->raw())->toBe(-1000);
});

it('returns the author when a transaction is created, shown and updated', function (): void {
    $this->actingAs($this->user, 'sanctum');
    $author = ['id' => $this->user->id, 'name' => 'Olena', 'is_deleted' => false];
    $data = ['account_id' => $this->personal->id, 'type' => 'expense', 'amount' => 100, 'currency' => 'USD'];

    $id = $this->postJson('/api/v1/transactions', $data)->assertCreated()->assertJsonPath('data.user', $author)->json('data.id');
    $this->getJson("/api/v1/transactions/{$id}")->assertOk()->assertJsonPath('data.user', $author);
    $this->putJson("/api/v1/transactions/{$id}", $data)->assertOk()->assertJsonPath('data.user', $author);
});

it('signs a deleted user out of every device', function (): void {
    $token = $this->user->createToken('phone')->plainTextToken;
    $this->user->createToken('tablet');
    DB::table('sessions')->insert(['id' => 'admin', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => 1]);

    $this->withToken($token)->deleteJson('/api/v1/profile')->assertNoContent();

    $this->assertSoftDeleted($this->user);
    $this->assertDatabaseEmpty('personal_access_tokens');
    $this->assertDatabaseEmpty('sessions');
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
});

it('hands the family over to an admin first and then to the earliest member', function (): void {
    $member = addMember($this->family);
    $admin = addMember($this->family, Role::Admin);
    addMember($this->family);

    $this->user->delete();

    expect($this->family->fresh())->owner_id->toBe($admin->id)->trashed()->toBeFalse()
        ->and(roleIn($this->family, $admin))->toBe('owner')
        ->and(roleIn($this->family, $this->user))->toBe('member');

    $admin->delete();

    expect($this->family->fresh()->owner_id)->toBe($member->id);
});

it('gives everything back when a deleted user signs in again', function (): void {
    $this->user->delete();
    $this->assertSoftDeleted($this->family);

    $token = socialLogin('olena@example.com')->assertOk()
        ->assertJsonPath('data.user.id', $this->user->id)
        ->json('data.token');

    $this->assertNotSoftDeleted($this->user);
    $this->assertNotSoftDeleted($this->family);
    expect(roleIn($this->family, $this->user))->toBe('owner');

    $this->withToken($token)->withHeader('X-Family-Id', (string) $this->family->id)
        ->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(2, 'data');
});

it('restores a user when Apple does not send the name', function (): void {
    $this->user->delete();

    socialLogin('olena@example.com', name: null, provider: 'apple')->assertOk()->assertJsonPath('data.user.name', 'Olena');
});

it('returns to a transferred family as an ordinary member', function (): void {
    $member = addMember($this->family);
    $this->user->delete();
    $this->user->restore();

    expect($this->family->fresh()->owner_id)->toBe($member->id)
        ->and(roleIn($this->family, $this->user))->toBe('member')
        ->and($this->user->families()->count())->toBe(1);
});

it('restores a family for whichever member comes back first', function (): void {
    $member = addMember($this->family);
    $member->delete();
    $this->travel(1)->days();
    $this->user->delete();
    $this->assertSoftDeleted($this->family);

    $member->restore();

    expect($this->family->fresh())->trashed()->toBeFalse()->owner_id->toBe($member->id);

    $this->user->forceDelete();
    $this->assertModelExists($this->family);
});

it('does not restore a family that was deleted on its own', function (): void {
    $this->family->delete();
    $this->travel(1)->minutes();
    $this->user->delete();
    $this->travel(1)->minutes();
    $this->user->delete();
    $this->user->restore();

    $this->assertNotSoftDeleted($this->user);
    $this->assertSoftDeleted($this->family);
});

it('gives a restored family an active owner', function (): void {
    $member = addMember($this->family);
    $this->family->delete();
    $this->user->delete();

    Family::withTrashed()->find($this->family->id)->restore();

    expect($this->family->fresh()->owner_id)->toBe($member->id);
});

it('erases only users deleted at least 30 days ago', function (): void {
    $recent = User::factory()->create();
    $active = User::factory()->create();
    $this->user->delete();
    $this->travel(29)->days();
    $recent->delete();

    $this->artisan('model:prune', ['--model' => [User::class]]);
    $this->assertModelExists($this->user);

    $this->travel(1)->days();
    $this->artisan('model:prune', ['--model' => [User::class]]);

    $this->assertModelMissing($this->user);
    $this->assertModelMissing($this->personal);
    $this->assertModelMissing($this->family);
    $this->assertModelExists($recent);
    $this->assertModelExists($active);
});

it('does not erase a user who came back while pruning', function (): void {
    $this->user->delete();
    $this->travel(31)->days();
    $stale = User::withTrashed()->find($this->user->id);
    $this->user->restore();

    $stale->prune();

    $this->assertModelExists($this->user);
});

it('schedules the erasing', function (): void {
    $commands = collect(resolve(Schedule::class)->events())->pluck('command')->implode(' ');

    expect($commands)->toContain('model:prune')->toContain('User');
});

it('turns transfers with erased accounts into an income or an expense without changing balances', function (): void {
    $member = addMember($this->family);
    $memberAccount = Account::factory()->create(['user_id' => $member->id, 'currency' => Currency::UAH]);
    $incoming = Transaction::factory()->create([
        'type' => TransactionType::Transfer, 'category_id' => null, 'user_id' => $this->user->id,
        'account_id' => $this->personal->id, 'amount' => new Money(100, Currency::USD),
        'target_account_id' => $this->shared->id, 'target_amount' => new Money(4000, Currency::UAH),
    ]);
    $outgoing = Transaction::factory()->create([
        'type' => TransactionType::Transfer, 'category_id' => null, 'user_id' => $this->user->id,
        'account_id' => $this->shared->id, 'amount' => new Money(1000, Currency::UAH),
        'target_account_id' => $this->personal->id, 'target_amount' => new Money(25, Currency::USD),
    ]);
    $untouched = Transaction::factory()->create([
        'type' => TransactionType::Transfer, 'category_id' => null, 'user_id' => $member->id,
        'account_id' => $this->shared->id, 'amount' => new Money(500, Currency::UAH),
        'target_account_id' => $memberAccount->id, 'target_amount' => new Money(500, Currency::UAH),
    ]);

    $this->user->delete();
    $this->user->forceDelete();

    expect($incoming->fresh())->type->toBe(TransactionType::Income)
        ->account_id->toBe($this->shared->id)
        ->amount->raw()->toBe(4000)
        ->currency->toBe(Currency::UAH)
        ->target_account_id->toBeNull()
        ->target_amount->toBeNull()
        ->user_id->toBeNull()
        ->and($outgoing->fresh())->type->toBe(TransactionType::Expense)
        ->account_id->toBe($this->shared->id)
        ->amount->raw()->toBe(1000)
        ->target_account_id->toBeNull()
        ->target_currency->toBeNull()
        ->and($untouched->fresh()->type)->toBe(TransactionType::Transfer)
        ->and($this->shared->fresh()->balance->raw())->toBe(2500)
        ->and($memberAccount->fresh()->balance->raw())->toBe(500);
});

it('restores a user who belongs to several families', function (): void {
    $member = addMember($this->family);
    $ownFamily = Family::factory()->create(['owner_id' => $this->user->id]);
    $otherFamily = Family::factory()->create();
    $otherFamily->members()->attach($this->user->id, ['role' => Role::Member]);
    $this->user->delete();

    socialLogin('olena@example.com')->assertOk();

    expect($this->user->families()->count())->toBe(3)
        ->and($this->family->fresh()->owner_id)->toBe($member->id)
        ->and($ownFamily->fresh()->owner_id)->toBe($this->user->id)
        ->and($otherFamily->fresh()->owner_id)->toBe($otherFamily->owner_id);
});

it('gives the family back to the first owner when the next one is deleted too', function (): void {
    $member = addMember($this->family);
    $this->user->delete();
    $this->travel(1)->days();
    $member->delete();
    $this->assertSoftDeleted($this->family);

    $this->user->restore();

    expect($this->family->fresh())->trashed()->toBeFalse()->owner_id->toBe($this->user->id)
        ->and(roleIn($this->family, $member))->toBe('member');
});

it('does not return admin rights on a social login but keeps them when an admin restores the user', function (): void {
    $this->user->update(['is_admin' => true]);
    $this->user->delete();
    $this->user->restore();
    expect((bool) $this->user->fresh()->is_admin)->toBeTrue();

    $this->user->delete();
    socialLogin('olena@example.com')->assertOk();
    expect((bool) $this->user->fresh()->is_admin)->toBeFalse();
});

it('keeps a deleted family and its transactions for other members when the owner is erased', function (): void {
    $member = addMember($this->family);
    $transaction = Transaction::factory()->create(['user_id' => $member->id, 'account_id' => $this->shared->id]);
    $this->family->delete();
    $this->user->delete();

    $this->user->forceDelete();

    $this->assertModelExists($transaction);
    expect(Family::withTrashed()->find($this->family->id))->trashed()->toBeTrue()->owner_id->toBe($member->id);
});
