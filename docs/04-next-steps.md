# Что дальше — план до первой строки кода

## ✅ Разведка завершена

| Задача | Статус | Артефакт |
|---|---|---|
| Cloudflare bypass | ✅ | FlareSolverr 21hsmw/flaresolverr:nodriver, контейнер `violity-fetcher` |
| Listing с целевым фильтром | ✅ | `sample-listing-today.html` (60 лотов на странице, 300 страниц всего) |
| Пагинация | ✅ | `/ua/auction/174-numizmatika/pageN?filter=2&sort=51` |
| Структура карточки в листинге | ✅ | селекторы в `02-violity-structure.md` |
| Страница отдельного лота (no bids) | ✅ | `sample-lot.html` |
| Страница активного лота (32 ставки) | ✅ | `sample-lot-hot.html` |
| Структурированные поля лота | ✅ | `.eMaterial`, `.eCondition`, `.eDescription`, `.eLocation`… (готовый парсинг) |
| Реальная current_bid | ✅ | `.price_block.green .ticket .current` (НЕ `.about_lot_title .max_bet`) |
| WebSocket URLs обнаружены | ✅ | `:8893/ws` (общий) и `:8892/ws` (лот) |

## ⏳ Что осталось (необязательно для MVP)

| Задача | Когда нужно |
|---|---|
| Тестовое подключение к WebSocket | Итерация 2 (real-time bid events) |
| Парсинг истории ставок (AJAX endpoint) | По необходимости |
| Парсинг страницы продавца (рейтинг + история) | Когда понадобится оценка надёжности продавца |

## Архитектурные решения, которые нужно зафиксировать до кода

| Вопрос | Варианты | Рекомендация |
|---|---|---|
| Где FlareSolverr | в проектном `docker-compose.yml` / системно | в проектном compose (но **уже** запущен системно — можно оставить как есть для MVP) |
| Один проект или общие сервисы с olx-parser | git submodule / composer / копирование | копирование (для дома) |
| WebSocket клиент | Workerman в Laravel supervisor / Node микросервис / **отложить в MVP** | **отложить** — MVP на HTTP-polling |
| AI-провайдер | Gemini Flash / Claude Sonnet / **выключить в MVP** | **выключить** — структурированные поля + Numista melt дают первую оценку без AI |
| Telegram бот | новый / тот же что у olx-parser | **новый** (раздельные потоки алертов) |

## MVP scope (первая итерация)

**Цель:** работающий end-to-end pipeline, **без WebSocket, без AI** — только эвристики + Numista melt.

### Pipeline MVP

```
каждые 30 мин:
  violity:parse-listing
    GET через FlareSolverr: /ua/auction/174-numizmatika?filter=2&sort=51
    парсит 60 карточек → upsert violity_auctions
    для лотов с ends_at < 4h и не проанализированных:
      → диспатч AnalyzeAuctionJob

каждые 5 мин:
  violity:refresh-hot
    SELECT WHERE ends_at < 1h (не алерчено)
    GET страницу лота → обновить current_bid + bids_count
    (это ловит резкий рост ставок в финале)

каждые 2 мин:
  violity:alert-window
    SELECT GOLD/GOOD WHERE ends_at < 1h AND NOT alert_sent
    Telegram → mark alert_sent = 1

AnalyzeAuctionJob (queue):
  - GET страницу лота через FlareSolverr (если ещё нет)
  - Парсинг .eMaterial + .eCondition + .eDescription → структура
  - CoinBaseScorer (адаптированный)
  - PriceComparisonEngine + Numista melt value
  - verdict (без AI)
  - сохранить CoinAnalysis
```

### Шаги реализации

1. Скопировать `~/web_projects/vibe-coding/coin-grading/olx-coin-parser` → новая папка (например `~/web_projects/vibe-coding/violity/violity-parser`).
2. Переименовать namespace, очистить от OLX-специфики (удалить `Olx*` сервисы кроме AI/Numista/Telegram/Exchange).
3. Создать `ViolityFetcher` — Guzzle к `http://localhost:8191/v1` (FlareSolverr REST).
4. Создать `ViolityListingParser` — DomCrawler по селекторам из `02-violity-structure.md`.
5. Создать `ViolityLotParser` — парсинг страницы лота (`.e*` поля + `.about_lot_title`).
6. Создать `ViolityAuctionSaver` — `updateOrCreate` по `lot_id`.
7. Адаптировать `CoinBaseScorer` (убрать repost/relist, добавить bids_count/watchers/seller_rating логику).
8. Schema БД — раз. SQL из `03-architecture.md`, в `database/schema.sql`.
9. Scheduler: 3 команды (`parse-listing`, `refresh-hot`, `alert-window`).
10. `AnalyzeAuctionJob` — без AI, только Numista + base score.
11. `TelegramNotifier` (порт из olx-parser, чуть изменить формат под аукцион).
12. Запустить, посмотреть 2-3 дня — насколько реально, насколько шумно.

## Что НЕ делать в MVP (отложить)

- WebSocket — отложить до итерации 2 после доказательства что MVP работает
- AI-анализ всех лотов — слишком дорого по токенам для начала, добавить по итогам наблюдения за false positives/negatives
- Парсинг архива (для baseline истории цен) — отдельная задача
- Авторизованный режим — гостевого хватает
- Парсинг всех 300 страниц filter=2 — на старте достаточно первых 5-10 (то что заканчивается в ближайшие 1-2 часа). Сортировка `sort=51` гарантирует, что первая страница — самые горячие.

## Артефакты разведки

| Файл | Назначение | Статус |
|---|---|---|
| `cookies.txt` | Авторизованные cookies Chrome (Netscape format) | gitignored, **не используется в production** |
| `sample-listing.html` | Listing 174 numismatika (filter=1, sort=12) | gitignored, для разбора селекторов |
| `sample-listing-today.html` | Listing с целевым фильтром (filter=2, sort=51) | gitignored |
| `sample-lot.html` | Страница лота без ставок | gitignored |
| `sample-lot-hot.html` | Страница активного лота (32 ставки) | gitignored |
| `.venv/` | Python venv с lxml/bs4 для разведки | gitignored |
| `.gitignore` | Исключения | committed |
| `docs/` | Документация | committed |

## Контрольные вопросы перед стартом кодинга

- [x] Скачан и разобран `sample-listing-today.html` (filter=2&sort=51)
- [x] Скачан и разобран `sample-lot.html` + `sample-lot-hot.html`
- [x] Найдены структурированные поля (`.e*`) — упрощает парсинг
- [x] Подтверждено: достаточно гостевого режима (без auth cookies)
- [ ] Решено: AI на старте выкл — только Numista + heuristics
- [ ] Решено: WebSocket отложен на итерацию 2
- [ ] Создан Telegram-бот, получен токен и chat_id
- [ ] Получен API-ключ Numista (бесплатный)
- [ ] Решено: новый проект-копия `olx-coin-parser` или общий код
