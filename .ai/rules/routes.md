---
paths:
  - routes/api.php
---

# Routes

## Версія в URL API
Маршрути ресурсів додавай у групу `v1`: URL мають вигляд `/api/v1/...`, контролери лежать у `Api\V1`. Префікс `/api` Laravel додає сам. Авторизація спільна для всіх версій: `/api/auth/...`, контролери в `Api\Auth`. Виняток — `/api/auth/me`, його обслуговує `V1\ProfileController`.
