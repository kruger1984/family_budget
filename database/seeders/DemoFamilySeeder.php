<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Enums\CategoryType;
use App\Enums\Currency;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

use function Laravel\Prompts\warning;

/**
 * Fills several families of one user with members, accounts and transactions.
 * Requires the default categories from CategorySeeder.
 */
class DemoFamilySeeder extends Seeder
{
    public const string DEFAULT_EMAIL = 'dev@example.com';

    /**
     * Used by the member button on the admin login page.
     */
    public const string MEMBER_EMAIL = 'member@example.com';

    private const int PERIODS = 6;

    private const int PERIOD_DAYS = 30;

    private const int UAH_PER_USD = 41;

    /**
     * The role is the one the user has in the family; null means the user has no access to it.
     *
     * @var list<array{name: string, role: Role|null, members: list<Role>, categories: list<string>}>
     */
    private const array FAMILIES = [
        ['name' => 'Моя сім\'я', 'role' => Role::Owner, 'members' => [Role::Admin, Role::Member, Role::Member], 'categories' => ['Домашні улюбленці', 'Дитячий садок']],
        ['name' => 'Дача з батьками', 'role' => Role::Owner, 'members' => [Role::Admin, Role::Member], 'categories' => ['Сад і город', 'Інструменти']],
        ['name' => 'Сім\'я брата', 'role' => Role::Member, 'members' => [Role::Owner, Role::Admin, Role::Member, Role::Member], 'categories' => ['Спільні подорожі', 'Настільні ігри']],
        ['name' => 'Чужа сім\'я 1', 'role' => null, 'members' => [Role::Owner, Role::Admin, Role::Member], 'categories' => ['Хобі']],
        ['name' => 'Чужа сім\'я 2', 'role' => null, 'members' => [Role::Owner, Role::Admin, Role::Member], 'categories' => ['Автомобіль']],
    ];

    public function run(string $email = self::DEFAULT_EMAIL): void
    {
        DB::transaction(function () use ($email): void {
            $user = User::query()->firstWhere('email', $email)
                ?? User::factory()->create(['name' => 'Developer', 'email' => $email]);

            if ($user->families()->exists()) {
                warning("{$email} already has families, demo data was not added.");

                return;
            }

            $userCard = $this->seedPersonalAccounts($user);
            $this->seedCurrencySavings($user, $userCard);

            foreach (self::FAMILIES as $definition) {
                $this->seedFamily($definition, $user, $userCard);
            }
        });
    }

    /**
     * @param  array{name: string, role: Role|null, members: list<Role>, categories: list<string>}  $definition
     */
    private function seedFamily(array $definition, User $user, Account $userCard): void
    {
        $members = [];

        if ($definition['role'] !== null) {
            $members[] = ['user' => $user, 'card' => $userCard, 'role' => $definition['role']];
        }

        foreach ($definition['members'] as $role) {
            $member = $this->createMember($role);
            $members[] = ['user' => $member, 'card' => $this->seedPersonalAccounts($member), 'role' => $role];
        }

        $owner = collect($members)->firstOrFail('role', Role::Owner)['user'];

        // The factory attaches the owner to the family.
        $family = Family::factory()->create(['name' => $definition['name'], 'owner_id' => $owner->id]);

        foreach ($members as $member) {
            if ($member['role'] !== Role::Owner) {
                $family->members()->attach($member['user']->id, ['role' => $member['role']->value]);
            }
        }

        foreach ($definition['categories'] as $name) {
            Category::factory()->create(['name' => $name, 'family_id' => $family->id]);
        }

        $this->seedSharedAccounts($family, $members);
    }

    private function createMember(Role $role): User
    {
        $attributes = ['name' => fake('uk_UA')->name()];

        if ($role === Role::Member && User::query()->where('email', self::MEMBER_EMAIL)->doesntExist()) {
            $attributes['email'] = self::MEMBER_EMAIL;
        }

        return User::factory()->create($attributes);
    }

    /**
     * Personal accounts are visible only to their owner, so they use only the default categories.
     *
     * @return Account the card that receives the salary
     */
    private function seedPersonalAccounts(User $user): Account
    {
        $card = $this->createAccount('Особиста картка', AccountType::Card, 20000, user: $user);
        $cash = $this->createAccount('Гаманець', AccountType::Cash, 2000, user: $user);
        $salary = Category::query()->whereNull('family_id')->where('name', 'Зарплата')->firstOrFail();
        $expenseCategories = $this->expenseCategories();

        foreach ($this->periods() as $period) {
            $this->record($user, $card, TransactionType::Income, fake()->numberBetween(45000, 70000), $period, $salary);
            $this->transfer($user, $card, $cash, 3000, $this->randomDate($period, 1, 3), 'Зняття готівки');

            $this->seedExpenses($user, $card, $expenseCategories, 5, 100, 2000, $period);
            $this->seedExpenses($user, $cash, $expenseCategories, 2, 50, 500, $period);
        }

        return $card;
    }

    private function seedCurrencySavings(User $user, Account $card): void
    {
        $savings = $this->createAccount('Валютний рахунок', AccountType::Bank, 500, Currency::USD, user: $user);

        foreach ($this->periods() as $period) {
            $this->transfer($user, $card, $savings, 100 * self::UAH_PER_USD, $this->randomDate($period, 4, 10), 'Купівля валюти');
        }
    }

    /**
     * @param  non-empty-list<array{user: User, card: Account, role: Role}>  $members
     */
    private function seedSharedAccounts(Family $family, array $members): void
    {
        $card = $this->createAccount('Спільна картка', AccountType::Card, 40000, family: $family);
        $cash = $this->createAccount('Спільна готівка', AccountType::Cash, 10000, family: $family);
        $savings = $this->createAccount('Спільні заощадження', AccountType::Bank, 1000, Currency::USD, family: $family);
        $expenseCategories = $this->expenseCategories($family);

        foreach ($this->periods() as $period) {
            foreach ($members as $member) {
                $this->transfer($member['user'], $member['card'], $card, 8000, $this->randomDate($period, 1, 3), 'Внесок у спільний бюджет');
                $this->seedExpenses($member['user'], $card, $expenseCategories, 5, 100, 1500, $period);
                $this->seedExpenses($member['user'], $cash, $expenseCategories, 1, 50, 300, $period);
            }

            $this->transfer($members[0]['user'], $card, $savings, 50 * self::UAH_PER_USD, $this->randomDate($period, 4, 10), 'Відкладаємо на відпустку');
        }
    }

    /**
     * @param  Collection<int, Category>  $categories
     */
    private function seedExpenses(User $user, Account $account, Collection $categories, int $count, int $min, int $max, CarbonImmutable $period): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->record(
                $user,
                $account,
                TransactionType::Expense,
                fake()->numberBetween($min, $max),
                $this->randomDate($period, 3, self::PERIOD_DAYS - 2),
                $categories->random(),
            );
        }
    }

    private function record(User $user, Account $account, TransactionType $type, int $amount, CarbonImmutable $date, Category $category): void
    {
        Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'category_id' => $category->id,
            'type' => $type,
            'amount' => $this->money($amount, $account->currency),
            'currency' => $account->currency,
            'description' => $category->name,
            'occurred_at' => $date,
        ]);
    }

    private function transfer(User $user, Account $from, Account $to, int $amount, CarbonImmutable $date, string $description): void
    {
        $targetAmount = $to->currency === Currency::USD ? intdiv($amount, self::UAH_PER_USD) : $amount;

        Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $from->id,
            'target_account_id' => $to->id,
            'category_id' => null,
            'type' => TransactionType::Transfer,
            'amount' => $this->money($amount, $from->currency),
            'currency' => $from->currency,
            'target_amount' => $this->money($targetAmount, $to->currency),
            'target_currency' => $to->currency,
            'description' => $description,
            'occurred_at' => $date,
        ]);
    }

    private function createAccount(
        string $name,
        AccountType $type,
        int $balance,
        Currency $currency = Currency::UAH,
        ?User $user = null,
        ?Family $family = null,
    ): Account {
        return Account::factory()->create([
            'name' => $name,
            'user_id' => $user?->id,
            'family_id' => $family?->id,
            'type' => $type,
            'currency' => $currency,
            'balance' => $this->money($balance, $currency),
        ]);
    }

    /**
     * A category with subcategories cannot have transactions.
     *
     * @return Collection<int, Category>
     */
    private function expenseCategories(?Family $family = null): Collection
    {
        return Category::query()
            ->where('type', CategoryType::Expense)
            ->whereDoesntHave('children')
            ->where(fn ($query) => $query->whereNull('family_id')->when($family, fn ($q) => $q->orWhere('family_id', $family->id)))
            ->get();
    }

    /**
     * Start dates of the periods, all of which end before the current moment.
     *
     * @return list<CarbonImmutable>
     */
    private function periods(): array
    {
        return array_map(
            fn (int $periodsAgo): CarbonImmutable => CarbonImmutable::now()->subDays($periodsAgo * self::PERIOD_DAYS),
            range(self::PERIODS, 1)
        );
    }

    private function randomDate(CarbonImmutable $period, int $fromDay, int $toDay): CarbonImmutable
    {
        return $period
            ->addDays(fake()->numberBetween($fromDay, $toDay))
            ->addMinutes(fake()->numberBetween(0, 1439));
    }

    private function money(int $amount, Currency $currency): Money
    {
        return new Money($amount * 100, $currency);
    }
}
