# MVP — план реализации

## Принятые решения

| Решение | Значение |
|---|---|
| AI в MVP | **выключен** (только Numista melt + heuristics) |
| WebSocket в MVP | **отложен** до итерации 2 (используем HTTP-polling) |
| Парсим страниц | **первые 5-10** filter=2&sort=51 (самые горячие, sort ASC по ends_at) |
| Подход к коду | **гибрид**: копировать инфраструктуру + 3 stateless-сервиса, остальное с нуля |
| Целевая папка | `~/web_projects/vibe-coding/violity/violity-parser/` |
| Источник копирования | `~/web_projects/vibe-coding/coin-grading/olx-coin-parser/` |

## Что копируем как есть (без правок)

### Инфраструктурный скелет
```
composer.json, composer.lock           # зависимости (Laravel 13, DomCrawler, Guzzle)
docker/                                # Dockerfile + супервизор-конфиги
docker-compose.yml                     # с правкой имён контейнеров
Dockerfile                             # без изменений
bootstrap/                             # Laravel skeleton
config/                                # все конфиги (потом отредактируем под нас)
public/                                # Laravel skeleton
artisan                                # entry point
phpunit.xml                            # тестовый конфиг
.env.example                           # шаблон env
.gitignore                             # шаблон
```

### Stateless-сервисы (обкатаны, не хочется переписывать)

```
app/Services/PriceComparison/NumistaFetcher.php
app/Services/Exchange/FixedExchangeRate.php
app/Services/Notifications/TelegramNotifier.php

app/Contracts/AlertNotifierInterface.php
app/Contracts/ExchangeRateInterface.php
app/Contracts/PriceFetcherInterface.php
```

После копирования — зарегистрировать в `app/Providers/AppServiceProvider.php`.

## Что пишем с нуля (подсматривая в olx-parser)

### Models
```
app/Models/Auction.php           # вместо OlxAd.php (новые поля: current_bid, ends_at, bids_count, …)
app/Models/Seller.php            # вместо SellerProfile.php (rating + история)
app/Models/AuctionAnalysis.php   # вместо CoinAnalysis.php (доп. поле analyzed_at_bid)
```

### Services
```
app/Services/Parsers/ViolityFetcher.php          # Guzzle → http://host.docker.internal:8191/v1
app/Services/Parsers/ViolityListingParser.php    # DomCrawler по селекторам из 02-violity-structure.md
app/Services/Parsers/ViolityLotParser.php        # парсинг страницы лота (.e* классы)
app/Services/Parsers/ViolityAuctionSaver.php     # updateOrCreate по lot_id + статус
app/Services/Analyzers/AuctionScorer.php         # heuristic scoring (адаптация CoinBaseScorer)
app/Services/PriceComparison/AuctionVerdictEngine.php  # новая verdict-логика (margin от current_bid)
```

### Console Commands
```
app/Console/Commands/ParseViolityListingCommand.php    # каждые 30 мин
app/Console/Commands/RefreshHotLotsCommand.php         # каждые 5 мин
app/Console/Commands/AlertWindowCommand.php            # каждые 2 мин
```

### Jobs
```
app/Jobs/AnalyzeAuctionJob.php   # heuristics + Numista, без AI
```

### Schema
```
database/schema.sql              # новая, под аукцион (см. 03-architecture.md)
```

### Routes
```
routes/console.php               # 3 scheduled команды + cleanup
```

## Что НЕ копируем (явный blacklist)

```
app/Services/Parsers/Olx*                    # вся OLX-специфика
app/Services/Parsers/NumismaticFilter.php    # не нужен (категория уже фильтрует)
app/Services/Analyzers/ClaudeAiAnalyzer.php  # AI выкл в MVP
app/Services/Analyzers/GeminiAiAnalyzer.php  # AI выкл в MVP
app/Services/Analyzers/NullCoinAnalyzer.php  # AI выкл в MVP
app/Services/Analyzers/CoinBaseScorer.php    # сильно адаптируем — пишем как AuctionScorer
app/Services/PriceComparison/PriceComparisonEngine.php  # новая verdict-логика
app/Models/OlxAd.php                         # новая модель Auction
app/Models/SellerProfile.php                 # новая модель Seller
app/Models/CoinAnalysis.php                  # новая модель AuctionAnalysis
app/Models/PriceSource.php                   # пока не нужно (1 источник — Numista)
app/Console/Commands/Olx*                    # новые команды Violity*
app/Console/Commands/SetupTelegramCommand.php  # скопировать как ViolitySetupTelegram
app/Jobs/AnalyzeCoinAdJob.php                # новый AnalyzeAuctionJob
database/schema.sql                          # новая схема
```

## Пошаговый план

### Шаг 1: Скелет проекта (~ 30 мин)
- [ ] Создать папку `~/web_projects/vibe-coding/violity/violity-parser/`
- [ ] Скопировать инфраструктурные файлы (см. список выше)
- [ ] Скопировать 3 stateless-сервиса + 3 контракта
- [ ] Удалить из `app/` всё OLX-специфичное (см. blacklist)
- [ ] Поправить `composer.json` → `name`, `description`
- [ ] Поправить `docker-compose.yml` → имена контейнеров (`violity-app`, `violity-queue`, `violity-scheduler`, `violity-mysql`, `violity-redis`, `violity-pma`), порты (другие, чтобы не конфликтовать с olx-parser: 38001, 33062, 63792, 38522)
- [ ] `composer install` в контейнере, `docker compose up -d`
- [ ] Прогнать `php artisan` — убедиться что Laravel жив

### Шаг 2: БД и модели (~ 1 час)
- [ ] Написать `database/schema.sql` (по `03-architecture.md`)
- [ ] Перезапустить `violity-mysql` контейнер с volume init
- [ ] `app/Models/Auction.php` (Eloquent, `$table = 'violity_auctions'`)
- [ ] `app/Models/Seller.php`
- [ ] `app/Models/AuctionAnalysis.php`

### Шаг 3: Fetcher + парсер listing (~ 1.5 часа)
- [ ] `ViolityFetcher` — Guzzle к `http://host.docker.internal:8191/v1`, методы `getListing(url)`, `getLot(url)`. Обработка `solution.status`, retry на CF challenge.
- [ ] `ViolityListingParser::parse(html): LotPreview[]` — селекторы из `02-violity-structure.md`. Парсинг даты `сьогодні/завтра/DD.MM.YYYY`.
- [ ] `ViolityAuctionSaver::saveListing(LotPreview[]): SaveResult` — updateOrCreate по `lot_id`. Поднимаем `last_seen_at`.

### Шаг 4: Парсер страницы лота (~ 1.5 часа)
- [ ] `ViolityLotParser::parse(html): LotDetails` — все `.e*` поля + `.about_lot_title` + `.price_block.green .ticket .current` + рейтинг продавца.
- [ ] Тест на сохранённых `sample-lot.html` и `sample-lot-hot.html`.
- [ ] `ViolityAuctionSaver::saveDetails(lotId, LotDetails)` — обновить колонки, обновить `Seller`.

### Шаг 5: Scoring и verdict (~ 1 час)
- [ ] `AuctionScorer::score(Auction): ScoreBreakdown` — адаптация CoinBaseScorer (без repost/relist; с bids_count/watchers/seller_rating логикой).
- [ ] `AuctionVerdictEngine::evaluate(Auction): Verdict` — Numista melt → конвертация → margin → risk → verdict (формула из `03-architecture.md`).

### Шаг 6: Job + команды (~ 1 час)
- [ ] `AnalyzeAuctionJob::handle()` — fetch lot page → save details → score → verdict → save analysis → если GOLD/GOOD не алертим тут (это делает `AlertWindowCommand` по расписанию).
- [ ] `ParseViolityListingCommand` — fetch первых 5 страниц → save listing → диспатч AnalyzeAuctionJob для лотов с `ends_at < 4h AND status=active AND not analyzed`.
- [ ] `RefreshHotLotsCommand` — `WHERE ends_at < 1h AND status=active AND alert_sent=0` → fetch lot page → update current_bid + bids_count → если bid вырос >10% от `analyzed_at_bid` → re-dispatch AnalyzeAuctionJob.
- [ ] `AlertWindowCommand` — `SELECT WHERE verdict IN (GOLD,GOOD) AND ends_at BETWEEN NOW() AND NOW()+1h AND alert_sent=0` → Telegram → `UPDATE alert_sent=1`.

### Шаг 7: Scheduler + Telegram setup (~ 30 мин)
- [ ] `routes/console.php` — расписание (см. `03-architecture.md`).
- [ ] `ViolitySetupTelegramCommand` (порт из olx-parser) — интерактивный wizard для bot token + chat_id, тест-сообщение.
- [ ] Перезапустить `violity-scheduler` контейнер.

### Шаг 8: Тестовый прогон (~ 30 мин)
- [ ] Вручную: `docker exec violity-app php artisan violity:parse-listing --pages=2`
- [ ] Проверить БД: `SELECT * FROM violity_auctions ORDER BY ends_at LIMIT 10`
- [ ] Проверить queue: `docker logs violity-queue`
- [ ] Подождать 5-10 мин, проверить analyses: `SELECT verdict, COUNT(*) FROM coin_analyses GROUP BY verdict`
- [ ] Если есть GOLD/GOOD с `ends_at < 1h` — должен прилететь Telegram

## Что нужно от пользователя ДО старта Шага 1

- [ ] Telegram bot token (получить от @BotFather, или сделаем через `ViolitySetupTelegramCommand`)
- [ ] Numista API key (бесплатный, https://api.numista.com)

Без них код напишется, но в Шаге 8 не будет финального теста.

## Состояние FlareSolverr

Контейнер `violity-fetcher` уже запущен (порт 8191, образ `21hsmw/flaresolverr:nodriver`). Не трогать. Из контейнеров проекта дёргаем через `http://host.docker.internal:8191/v1`. На Linux добавить в docker-compose.yml:
```yaml
extra_hosts:
  - "host.docker.internal:host-gateway"
```

## Артефакты разведки (использовать при тестах)

| Файл | Использовать в |
|---|---|
| `sample-listing-today.html` | unit-test для `ViolityListingParser` |
| `sample-lot.html` | unit-test для `ViolityLotParser` (no_counters case) |
| `sample-lot-hot.html` | unit-test для `ViolityLotParser` (active case с 32 ставками) |

## Если что-то сломается

| Симптом | Что проверить |
|---|---|
| FlareSolverr 403 / Just a moment | `docker logs violity-fetcher`, обновить образ `21hsmw/flaresolverr:nodriver` |
| Парсер не видит карточек | проверить body class — если не `guest`, значит другая верстка для logged-in (этого не должно быть, но проверить) |
| Цена 0 в БД | проверить селектор `.price_block.green .ticket .current` (не `.about_lot_title .max_bet`) |
| Dates not parsing | формат `DD.MM.YYYY, HH:MM:SS` или просто `сьогодні` + `HH:MM:SS` или `завтра` + `HH:MM:SS` |
| Telegram не шлёт | проверить `TELEGRAM_BOT_TOKEN` и `TELEGRAM_CHAT_ID` в `.env`, тест через `php artisan violity:setup-telegram` |

## После MVP — что добавить

1. **WebSocket клиент** (Workerman) — подписка на bid-события, eliminate polling.
2. **AI-аналайзер** — для лотов где Numista melt = 0 (не золото/серебро) или для проверки authenticity.
3. **История цен по seller** — отдельная таблица, для оценки seller reputation.
4. **Парсинг проданных лотов (архив)** — baseline для сравнения "цена выше/ниже исторического медианы по типу монеты".
5. **Multi-section** — расширить за пределы 174 (нумізматика → ще боністика, медалі).
