---
paths:
  - 'app/Observers/**'
---

# Observers

## Баланс змінює лише TransactionObserver
Вплив транзакцій на баланс рахунку рахує лише `TransactionObserver`. Не дублюй цю логіку в інших місцях.
