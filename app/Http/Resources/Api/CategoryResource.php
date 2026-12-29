<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Category
 */
class CategoryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Category|null $parent */
        $parent = $this->parent;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type->value,
            'icon' => $this->icon,
            'color' => $this->color ?? $parent?->color,
            'own_color' => $this->color,
            'parent_id' => $this->parent_id,
            'family_id' => $this->family_id,
            'children' => self::collection($this->whenLoaded('children')),
        ];
    }
}
