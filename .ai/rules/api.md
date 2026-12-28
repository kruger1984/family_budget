---
paths:
  - 'app/Http/Controllers/Api/**'
---

# Api

## Відповіді API через ApiResponse
Повертай відповіді через `ApiResponse::success()`, `paginate()` або `error()`. Для видалення і logout повертай `response()->noContent()`.

## Авторизація через Policy у контролері
Права описуй у Policy, а перевіряй через `$this->authorize()` у методі контролера (трейт `AuthorizesRequests`).

## Eloquent прямо в контролері
Запити Eloquent пиши прямо в контролері. Не додавай репозиторіїв і сервісного шару.

## Баланс змінює лише TransactionObserver
Вплив транзакцій на баланс рахунку рахує лише `TransactionObserver`. Не змінюй баланс у контролері, коли працюєш із транзакціями.
