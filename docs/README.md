# Violity Auction Monitor — документация

## Что это

Документация для самостоятельного PHP/Laravel-проекта по мониторингу нумизматического аукциона на violity.com.

## Состояние

- ✅ Cloudflare пробит (FlareSolverr `21hsmw/flaresolverr:nodriver` запущен в Docker, порт 8191)
- ✅ Структура listing разобрана (селекторы готовы)
- ✅ Структура страницы лота разобрана (`.e*` поля — структурированные)
- ✅ Найден WebSocket для real-time ставок (отложен на итерацию 2)
- ✅ Архитектурный план составлен (на основе olx-coin-parser)
- ✅ MVP-план составлен (гибрид: копировать инфраструктуру + 3 сервиса, остальное с нуля)
- ⏳ Не написана ни одна строка production-кода — следующий шаг: Шаг 1 из `05-mvp-implementation-plan.md`

## Файлы

| Файл | О чём |
|---|---|
| [00-overview.md](00-overview.md) | Цель, отличия от olx-coin-parser, стек |
| [01-cloudflare-bypass.md](01-cloudflare-bypass.md) | Как победили CF, FlareSolverr-runbook, команды |
| [02-violity-structure.md](02-violity-structure.md) | URL patterns, фильтры, селекторы, `.e*` поля, WebSocket |
| [03-architecture.md](03-architecture.md) | Архитектура, поток данных, scheduler, схема БД, verdict-формула |
| [04-next-steps.md](04-next-steps.md) | Что было разведано, контрольные вопросы (закрыты) |
| [05-mvp-implementation-plan.md](05-mvp-implementation-plan.md) | Пошаговый план реализации MVP (закрыт) |
| [06-system-walkthrough.md](06-system-walkthrough.md) | **Подробное описание собранной системы со ссылками на код** ← читать для понимания |

## Связанный проект (референс)

`~/web_projects/vibe-coding/coin-grading/olx-coin-parser` — готовый Laravel-парсер OLX. ~30-40% кода (инфраструктура + Numista + Telegram + Exchange) копируется как есть. Остальное пишется с нуля под аукцион. Документация по olx-parser — в `coin-grading/olx-coin-parser/tmp/`.

## Запуск FlareSolverr (если упадёт)

```bash
docker run -d \
  --name violity-fetcher \
  --restart unless-stopped \
  -p 8191:8191 \
  -e LOG_LEVEL=info \
  -e TZ=Europe/Kyiv \
  21hsmw/flaresolverr:nodriver

curl -s http://localhost:8191/   # healthcheck
```

## Артефакты разведки (gitignored)

- `sample-listing.html` — listing filter=1&sort=12 (60 лотов)
- `sample-listing-today.html` — listing filter=2&sort=51 (60 лотов, страница 1 из 300)
- `sample-lot.html` — лот без ставок (no_counters)
- `sample-lot-hot.html` — лот с 32 ставками (для unit-тестов парсера)
- `cookies.txt` — авторизованные cookies Chrome (для production не нужны)
- `.venv/` — Python venv с lxml/bs4 для разведочных скриптов
