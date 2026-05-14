# Violity Auction Monitor — обзор

## Цель проекта

Автоматизированный мониторинг аукциона нумизматики на **violity.com** (категория 174). Система парсит лоты, заканчивающиеся в течение дня, оценивает их через эвристики + AI + сравнение с международными ценами (Numista), и **за ~1 час до окончания торгов** шлёт Telegram-алерт о выгодных лотах.

Целевой URL для парсинга:
```
https://violity.com/ua/auction/174-numizmatika?filter=2&sort=51
```
- `filter=2` — Закінчення сьогодні
- `sort=51` — За часом (по времени окончания, ascending)

## Базируется на olx-coin-parser

Проект `~/web_projects/vibe-coding/coin-grading/olx-coin-parser` — готовая архитектура для аналогичной задачи (мониторинг OLX), Laravel 13 + Docker + Gemini/Claude + Numista + Telegram. **~60-70% кода переиспользуется** один в один:

- AI-аналайзеры (`ClaudeAiAnalyzer`, `GeminiAiAnalyzer`)
- `NumistaFetcher` (melt value)
- `FixedExchangeRate`, `TelegramNotifier`
- `CoinBaseScorer` (с минимальной адаптацией)
- DI-структура, контракты, SOLID, Docker-стек

## Ключевые отличия от OLX (что меняется в архитектуре)

| Аспект | OLX | Violity |
|---|---|---|
| Цена лота | фиксированная | растёт со временем |
| Дедлайн | нет | критичен (за час алертить) |
| Сигнал устаревает | редко | каждые 5 мин (новая ставка → margin падает) |
| Cloudflare защита | нет | **Managed Challenge + Bot Management** (требует обхода) |
| Real-time данные | нет | **WebSocket** для bid-событий |
| Один лот | 1 анализ | N анализов (по мере роста ставок) |
| Дилеры/спам | много | мало (специализированная аудитория) |

## Хостинг

Парсер крутится **на домашней машине** (та же, где открыт Chrome пользователя). Это критично — Cloudflare cookies (`cf_clearance`) привязаны к IP, и запуск на VPS потребует туннеля либо постоянного обновления cookies.

Ресурсы машины: 16 GB RAM, ~8 GB available — достаточно для FlareSolverr (~700 MB) + Laravel-стека из olx-parser (~1.5 GB) + БД.

## Стек (предварительно)

- **Backend:** PHP 8.3 + Laravel 13 (как в olx-parser)
- **БД:** MySQL 8.0
- **Кеш + очередь:** Redis 7 + Laravel Queue (database driver)
- **AI:** Gemini Flash (бесплатный tier)
- **Цены:** Numista API
- **Алерты:** Telegram Bot API
- **Парсинг HTML:** Symfony DomCrawler
- **Cloudflare bypass:** FlareSolverr (Docker, fork `21hsmw/flaresolverr:nodriver`)
- **Real-time:** WebSocket-клиент к `wss://ws.violity.com:8893/ws` (Ratchet или Workerman)
