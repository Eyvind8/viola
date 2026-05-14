# violity — мониторинг аукциона нумизматики

Автоматическая система мониторинга аукциона на [violity.com](https://violity.com/ua/auction/174-numizmatika) (категория «Нумізматика»). Парсит лоты, оценивает их через heuristic-scoring + Numista (melt value серебра/золота/платины), и отправляет Telegram-алерты о выгодных лотах за час до окончания торгов.

## Стек

- **Backend**: PHP 8.3 + Laravel 13
- **БД**: MySQL 8.0 (Docker)
- **Кеш / очередь**: Redis 7 / Laravel Queue (database driver)
- **Cloudflare bypass**: [FlareSolverr nodriver](https://github.com/21hsmw/FlareSolverr) в Docker
- **Парсинг HTML**: Symfony DomCrawler
- **Цены**: [Numista API](https://api.numista.com)
- **Алерты**: Telegram Bot API
- **AI** (опционально, в MVP выключено): Anthropic Claude / Google Gemini

## Структура

```
violity/
├── violity-parser/         # Laravel-приложение
│   ├── app/
│   │   ├── Services/
│   │   │   ├── Parsers/    # ViolityFetcher, ListingParser, LotParser, AuctionSaver, DTOs
│   │   │   ├── Analyzers/  # AuctionScorer (heuristic 0-100)
│   │   │   ├── PriceComparison/  # NumistaFetcher, AuctionVerdictEngine
│   │   │   ├── Exchange/   # FixedExchangeRate
│   │   │   └── Notifications/    # TelegramNotifier
│   │   ├── Jobs/AnalyzeAuctionJob.php
│   │   ├── Console/Commands/     # 4 artisan-команды
│   │   ├── Models/         # Auction, Seller, AuctionAnalysis, TelegramAlert
│   │   ├── Enums/Verdict.php
│   │   └── Contracts/      # 3 интерфейса
│   ├── database/schema.sql # схема MySQL (без миграций)
│   ├── routes/console.php  # scheduler
│   ├── tests/fixtures/     # HTML-фикстуры для unit-тестов парсеров
│   ├── tests/scratch/      # ad-hoc test-скрипты (запускать `docker exec`)
│   ├── docker-compose.yml
│   ├── docker/Dockerfile
│   └── env-template.txt    # шаблон .env
└── docs/                   # архитектурная документация
    ├── 00-overview.md
    ├── 01-cloudflare-bypass.md
    ├── 02-violity-structure.md
    ├── 03-architecture.md
    ├── 04-next-steps.md
    ├── 05-mvp-implementation-plan.md
    └── 06-system-walkthrough.md  # ⭐ начинать чтение отсюда
```

## Быстрый старт

```bash
# 1. Поднять FlareSolverr (отдельным контейнером)
docker run -d --name violity-fetcher --restart unless-stopped \
  -p 8191:8191 -e LOG_LEVEL=info -e TZ=Europe/Kyiv \
  21hsmw/flaresolverr:nodriver

# 2. Зайти в проект Laravel
cd violity-parser/

# 3. Создать .env из шаблона и заполнить секреты
cp env-template.txt .env
# отредактировать .env:
#   TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID
#   NUMISTA_API_KEY
#   (опционально) ANTHROPIC_API_KEY, GEMINI_API_KEY

# 4. Поднять стек Laravel
docker compose up -d --build

# 5. composer install (volume mount затирает vendor из образа)
docker run --rm -v "$(pwd):/var/www/html" -w /var/www/html \
  violity-parser-app composer install --no-interaction

# 6. APP_KEY
docker exec violity-app php artisan key:generate

# 7. Перезапустить чтобы подхватить env
docker compose up -d --force-recreate app queue scheduler

# 8. Проверка
docker exec violity-app php artisan list violity
docker exec violity-app php artisan violity:setup-telegram   # тест Telegram
docker exec violity-app php artisan violity:parse-listing --pages=2 --analyze
```

Scheduler автоматически запускает циклы:
- `violity:parse-listing --pages=10 --analyze` каждые 30 мин
- `violity:refresh-hot --window=60` каждые 5 мин
- `violity:alert-window --window=60` каждые 2 мин

## Документация

Подробное описание архитектуры — в [`docs/06-system-walkthrough.md`](docs/06-system-walkthrough.md). Там расписан каждый модуль со ссылками на код, поток данных, жизненный цикл лота, эксплуатация и подводные камни.

## Принцип работы (одно предложение)

Парсер скрейпит первые 10 страниц "заканчивается сегодня" каждые 30 минут, на каждый лот в окне 4 часов до конца запускает анализ через эвристический scorer + Numista melt value → формула margin/risk → verdict (`SKIP`/`PASS`/`OK`/`GOOD`/`PLATINUM`); для лотов в окне 1 часа до конца со статусом `GOOD`/`PLATINUM` отправляется Telegram-алерт.

## Текущие ограничения

- Numista плохо матчит украинские/советские лоты — большинство получают `verdict=UNKNOWN`. Решение — включить AI-аналайзер (ключи Claude/Gemini в `.env` есть, но не задействованы в `AnalyzeAuctionJob`).
- WebSocket для real-time bid events не реализован — используется HTTP-polling каждые 5 минут.
- Парсинг архива проданных лотов (для baseline исторических цен) не реализован.
