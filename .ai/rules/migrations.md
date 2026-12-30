---
paths:
  - 'database/migrations/**'
---

# Migrations

## Типи колонок і зовнішні ключі
Enum зберігай у `string()`, не в `enum()`. Гроші — `integer()` у мінорних одиницях і `string(3)` для валюти. Зовнішні ключі роби з `cascadeOnDelete()`, навіть nullable. Виняток — `transactions.category_id` і `transactions.user_id` з `nullOnDelete()`: транзакція має пережити свою категорію та автора.
