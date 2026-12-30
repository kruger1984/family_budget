<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CategoryType;
use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * Default categories available to every family.
     */
    public function run(): void
    {
        foreach ($this->categories() as $attributes) {
            $children = $attributes['children'] ?? [];
            unset($attributes['children']);

            $category = $this->createCategory($attributes);

            foreach ($children as $name) {
                $this->createCategory(['name' => $name, 'type' => $attributes['type'], 'icon' => $attributes['icon']], $category->id);
            }
        }
    }

    /**
     * @param  array{name: string, type: CategoryType, icon: string, color?: string}  $attributes
     */
    private function createCategory(array $attributes, ?int $parentId = null): Category
    {
        return Category::query()->firstOrCreate(
            ['name' => $attributes['name'], 'family_id' => null, 'parent_id' => $parentId],
            $attributes
        );
    }

    /**
     * Subcategories get the icon of their parent and inherit its color when displayed.
     *
     * @return list<array{name: string, type: CategoryType, icon: string, color: string, children?: list<string>}>
     */
    private function categories(): array
    {
        return [
            ['name' => 'Зарплата', 'type' => CategoryType::Income, 'icon' => 'heroicon-o-briefcase', 'color' => '#10B981'],
            ['name' => 'Підробіток', 'type' => CategoryType::Income, 'icon' => 'heroicon-o-banknotes', 'color' => '#22C55E'],
            ['name' => 'Інвестиції', 'type' => CategoryType::Income, 'icon' => 'heroicon-o-chart-bar', 'color' => '#14B8A6', 'children' => ['Відсотки за депозитом', 'Дивіденди']],
            ['name' => 'Продукти', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-shopping-cart', 'color' => '#EF4444', 'children' => ['Супермаркет', 'Ринок', 'Доставка продуктів']],
            ['name' => 'Транспорт', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-truck', 'color' => '#3B82F6', 'children' => ['Пальне', 'Громадський транспорт', 'Таксі']],
            ['name' => 'Житло', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-home', 'color' => '#F59E0B', 'children' => ['Оренда', 'Комунальні послуги', 'Ремонт']],
            ['name' => 'Здоров\'я', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-heart', 'color' => '#EC4899', 'children' => ['Аптека', 'Лікарі', 'Спорт']],
            ['name' => 'Кафе та ресторани', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-building-storefront', 'color' => '#F97316'],
            ['name' => 'Одяг та взуття', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-shopping-bag', 'color' => '#8B5CF6'],
            ['name' => 'Розваги', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-film', 'color' => '#6366F1', 'children' => ['Кіно', 'Підписки', 'Ігри']],
            ['name' => 'Освіта', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-academic-cap', 'color' => '#0EA5E9'],
            ['name' => 'Зв\'язок', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-device-phone-mobile', 'color' => '#06B6D4', 'children' => ['Мобільний зв\'язок', 'Інтернет']],
            ['name' => 'Подарунки', 'type' => CategoryType::Expense, 'icon' => 'heroicon-o-gift', 'color' => '#D946EF'],
        ];
    }
}
