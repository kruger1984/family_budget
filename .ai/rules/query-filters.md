---
paths:
  - 'app/QueryFilters/**'
---

# Query Filters

## Фільтри списків через Pipeline
Кожен фільтр — окремий клас, що наслідує `App\QueryFilters\Filter` і реалізує `applyFilter()`. Підключай його в контролері через `Pipeline`.
