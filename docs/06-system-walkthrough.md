# Подробное описание системы violity-parser

Этот документ — постмортем-описание архитектуры собранного MVP. Все ссылки на код указывают путь относительно `violity-parser/` (т.е. `~/web_projects/vibe-coding/violity/violity-parser/`).

## 0. Высокоуровневая схема

```
                       ┌──────────────────────────────────┐
                       │  Cloudflare-защищённый violity.com │
                       └──────────────┬───────────────────┘
                                      │ HTTP
                                      ▼
                       ┌──────────────────────────────────┐
                       │ violity-fetcher (контейнер)       │
                       │ FlareSolverr nodriver на :8191    │ ← обходит CF challenge
                       └──────────────┬───────────────────┘
                                      │ JSON REST {cmd:"request.get"}
                                      ▼
   ┌──────────────────────────────────────────────────────────────────┐
   │ violity-app (Laravel) — оркестрация бизнес-логики                │
   │                                                                   │
   │  ┌──────────────────┐    ┌──────────────────┐                    │
   │  │ ParseListing     │───▶│ AnalyzeAuctionJob│───┐                │
   │  │ Command          │    │ (queue)          │   │                │
   │  └──────────────────┘    └──────────────────┘   │                │
   │                                                  │ верифицирован │
   │  ┌──────────────────┐                            ▼ verdict       │
   │  │ AlertWindow      │ ◀──────── violity_auctions + analyses ──── │
   │  │ Command          │                                            │
   │  └─────────┬────────┘                                            │
   └────────────┼──────────────────────────────────────────────────────┘
                │
                ▼
        ┌───────────────┐
        │ Telegram Bot  │ ← пользователь
        └───────────────┘

   Параллельно:
   ┌──────────────────┐  каждые 5 мин → освежает current_bid у горячих лотов;
   │ RefreshHot Cmd   │  при росте ставки > 10% переанализирует
   └──────────────────┘

   Каждые N минут:
     scheduler-контейнер триггерит команды по cron-расписанию
     queue-контейнер выполняет AnalyzeAuctionJob по одному
```

Всё это поднято через [`docker-compose.yml`](../violity-parser/docker-compose.yml). 7 контейнеров: `violity-fetcher` (FlareSolverr), `violity-app`, `violity-queue`, `violity-scheduler`, `violity-mysql`, `violity-redis`, `violity-pma`.

---

## 1. Инфраструктура

### 1.1 Docker Compose — `docker-compose.yml`

| Контейнер | Образ | Команда | Назначение |
|---|---|---|---|
| `violity-app` | собственный (PHP 8.3 + ext) | `php artisan serve` | основной Laravel-процесс, через него выполняются ad-hoc команды |
| `violity-queue` | тот же | `php artisan queue:work database --tries=2 --backoff=60,300` | воркер, обрабатывает `AnalyzeAuctionJob` |
| `violity-scheduler` | тот же | `php artisan schedule:work` | каждую минуту проверяет cron-расписание |
| `violity-mysql` | mysql:8.0 | — | `:33062` на хосте, БД `violity_parser` |
| `violity-redis` | redis:7-alpine | — | `:63792`, кеш для Numista API |
| `violity-pma` | phpmyadmin | — | `http://localhost:38522`, веб-интерфейс |
| `violity-fetcher` | `21hsmw/flaresolverr:nodriver` | — | `:8191`, обход Cloudflare |

Ключевая строка: `extra_hosts: ["host.docker.internal:host-gateway"]` — позволяет контейнерам Laravel обращаться к `violity-fetcher` (он не в одной сети, а на хосте), см. [`docker-compose.yml:15`](../violity-parser/docker-compose.yml).

### 1.2 Cloudflare bypass — почему так

Обычный `curl`/`Guzzle` получает HTTP 403 даже при наличии валидных cookies. Причина — **TLS fingerprint** (JA3/JA4): Cloudflare видит, что это не настоящий Chrome (порядок cipher suites, расширения, ALPN отличаются). FlareSolverr nodriver запускает реальный Chromium на стороне сервера, проходит challenge, отдаёт нам готовый HTML через REST API.

Использование из Laravel — см. [`app/Services/Parsers/ViolityFetcher.php`](../violity-parser/app/Services/Parsers/ViolityFetcher.php).

### 1.3 Конфигурация — `.env`

| Переменная | Назначение |
|---|---|
| `APP_TIMEZONE=Europe/Kyiv` | важно: иначе `isPast()` считает в UTC и все лоты помечаются как ended |
| `DB_HOST=mysql, DB_DATABASE=violity_parser` | подключение к MySQL контейнера |
| `QUEUE_CONNECTION=database` | очередь в MySQL (не Redis) |
| `FLARESOLVERR_URL=http://host.docker.internal:8191/v1` | URL FlareSolverr с хоста |
| `VIOLITY_LISTING_URL`, `VIOLITY_FILTER=2`, `VIOLITY_SORT=51` | целевая категория аукциона |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | для отправки алертов |
| `NUMISTA_API_KEY` | для запросов на api.numista.com |
| `AI_PROVIDER=claude/gemini/null` | AI-аналайзер (в MVP не используется в Job) |

**Подводный камень**: в `config/app.php` строка `'timezone' => env('APP_TIMEZONE', 'UTC')` — пришлось поправить вручную, потому что в Laravel 13 по умолчанию hardcoded `'UTC'`. См. [`config/app.php:68`](../violity-parser/config/app.php).

### 1.4 Dependency Injection — `app/Providers/AppServiceProvider.php`

Все singletons и bindings регистрируются здесь:

```php
ExchangeRateInterface → FixedExchangeRate          // statless
AlertNotifierInterface → TelegramNotifier          // конфигурируется из .env
NumistaFetcher (singleton с API key)
ViolityFetcher (singleton с URL FlareSolverr)
AuctionScorer (singleton)
AuctionVerdictEngine (factory: собирает scorer + numista + exchange)
```

Файл: [`app/Providers/AppServiceProvider.php`](../violity-parser/app/Providers/AppServiceProvider.php).

---

## 2. БД и модели

Схема — в [`database/schema.sql`](../violity-parser/database/schema.sql). Применяется автоматически при первом старте MySQL контейнера через volume mount. Миграции Laravel **не используются**.

### 2.1 Таблицы (бизнес)

#### `violity_auctions`
Главная таблица — один лот. Уникальный business key — `lot_id` (из URL `/ua/{lot_id}-{slug}`). Колонки делятся на:

- **идентификация**: `lot_id`, `title`, `url`, `slug`
- **цена и ставки**: `current_bid`, `start_price`, `buy_now_price`, `bid_step`, `currency`, `bids_count`, `watchers_count`
- **флаги типа**: `is_buy_now`, `is_marketplace`, `has_video`, `is_new`
- **продавец**: `seller_id` (denormalized FK без constraint), `seller_nick`
- **структурированные `.e*` поля** со страницы лота: `e_material`, `e_condition`, `e_restoration`, `e_defects`, `e_location`, `e_payment`, `e_delivery`, `e_description`, `metal_caption`
- **фото**: `image_url`, `photo_count`, `raw_data` (JSON — все фото-URL, max_autobid и пр.)
- **время**: `created_at_violity` ("Додано" с сайта), `ends_at`, `last_bid_at`, `last_seen_at`, `last_lot_fetch_at`
- **статус**: `status` ENUM(active/ended/cancelled), `alert_sent` BOOL

#### `violity_sellers`
Агрегированная статистика продавцов. Уникальный — `seller_id`. Счётчики verdicts (`skip_count`, `pass_count`, `ok_count`, `good_count`, `platinum_count`), `avg_base_score` для running average.

#### `auction_analyses`
Результат анализа лота. FK `auction_id` с `ON DELETE CASCADE`. Поля: `base_score`, `score_breakdown` (JSON), `market_price_uah`, `margin_percent`, `profit_uah`, `risk_score`, `verdict` ENUM, `status` ENUM. Ключевые поля для **переанализа**: `analyzed_at_bid` (на какой ставке анализировали) и `re_analyzed_count`.

#### `telegram_alerts`
Лог отправленных алертов. FK на auction и analysis, поля: `verdict`, `message`, `sent_at`. CASCADE на auction, SET NULL на analysis.

### 2.2 Eloquent модели

| Класс | Файл | Особенности |
|---|---|---|
| `Auction` | [`app/Models/Auction.php`](../violity-parser/app/Models/Auction.php) | scopes: `active()`, `endingWithin($min)`, `notAlerted()`. Relations: `seller()`, `analyses()`, `latestAnalysis()` (`latestOfMany`), `alerts()` |
| `Seller` | [`app/Models/Seller.php`](../violity-parser/app/Models/Seller.php) | метод `incrementVerdict(Verdict $v)` — увеличивает соответствующий счётчик |
| `AuctionAnalysis` | [`app/Models/AuctionAnalysis.php`](../violity-parser/app/Models/AuctionAnalysis.php) | scopes: `ofVerdict()`, `alertable()`. Cast `verdict` → `App\Enums\Verdict` |
| `TelegramAlert` | [`app/Models/TelegramAlert.php`](../violity-parser/app/Models/TelegramAlert.php) | `$timestamps = false` — пишем только `sent_at`, `created_at` |

### 2.3 Enum

`App\Enums\Verdict` — значения `SKIP, PASS, OK, GOOD, PLATINUM, UNKNOWN, ERROR`. Один источник правды. См. [`app/Enums/Verdict.php`](../violity-parser/app/Enums/Verdict.php).

---

## 3. Модули в порядке потока данных

### 3.1 `ViolityFetcher` — HTTP-обёртка над FlareSolverr

**Файл**: [`app/Services/Parsers/ViolityFetcher.php`](../violity-parser/app/Services/Parsers/ViolityFetcher.php)

Принимает URL и возвращает HTML страницы. Внутри:

1. POST на `http://host.docker.internal:8191/v1` с body `{cmd:"request.get", url, maxTimeout:60000}`
2. Проверяет `response.status === 'ok'` (FlareSolverr-уровень)
3. Проверяет `response.solution.status === 200` (HTTP-уровень)
4. Проверяет что в HTML нет `"Just a moment"` (CF challenge не пройден — fallback страховка)
5. Возвращает чистый HTML

Если любая проверка падает — `RuntimeException`. Это позволяет вышестоящему коду (Job) делать retry или маркировать failed.

Используется в:
- `ParseViolityListingCommand` — `getListing(URL)` для каждой страницы
- `AnalyzeAuctionJob` — `get(auction.url)` для страницы лота
- `RefreshHotLotsCommand` — `get(auction.url)` для обновления

### 3.2 `ViolityListingParser` — HTML страницы листинга → массив `LotPreview`

**Файл**: [`app/Services/Parsers/ViolityListingParser.php`](../violity-parser/app/Services/Parsers/ViolityListingParser.php)

Берёт HTML листинга и парсит через Symfony DomCrawler. На странице `60` карточек `<article class="lot">` (или `lot no_counters`, `lot buy_now` и т.п.). Для каждой:

| Селектор | Поле |
|---|---|
| `article[id]` → `item123456` | `lotId` |
| `class` атрибут | флаги `isBuyNow`, `isMarketplace`, `hasVideo`, `isNoCounters` |
| `.title a` | `title`, `url`, через regex → `slug` |
| `.price .current p` | `currentBid` (UAH, пробел-разделитель) |
| `.h .counters .bids`, `.h .counters .watchers` | `bidsCount`, `watchersCount` |
| `.seller a[href]`, `.seller a u` | `sellerId` (из `/vi{N}`), `sellerNick` |
| `.preview .img img[data-src]` | `imageUrl` |
| `.time .ending b`, `.time .ending span` | `endsAt` (нетривиальный парсинг — см. ниже) |
| `.time .created span` | `createdAtViolity` (формат `DD.MM.YYYY, HH:MM:SS`) |

**Хитрый момент — парсинг `endsAt`**, метод `parseEnding`:
- если в `<b>` стоит "сьогодні"/"сегодня" — берём today в TZ Europe/Kyiv + время из `<span>`
- если "завтра" — tomorrow + время
- если `<b>` пуст и в `<span>` полная дата вида `10.05.2026, 21:29:16` — парсим её
- если ничего не подходит — лот пропускается (`return null`)

Результат — массив **`LotPreview`** DTO (readonly), см. [`app/Services/Parsers/LotPreview.php`](../violity-parser/app/Services/Parsers/LotPreview.php).

### 3.3 `ViolityLotParser` — HTML страницы лота → `LotDetails`

**Файл**: [`app/Services/Parsers/ViolityLotParser.php`](../violity-parser/app/Services/Parsers/ViolityLotParser.php)

Принимает HTML отдельного лота, извлекает 22 поля. **Ключевые тонкости:**

#### Реальная `current_bid`

На странице **четыре** блока `.price_block`:
- 2 серых (`.price_block.grey`) с **max-bid от автобида** — это не реальная ставка
- 2 зелёных (`.price_block.green`) — один заглушка `0 грн`, второй настоящий

Селектор `.price_block.green .ticket .current` возвращает оба зелёных. Берётся **максимум** среди не-нулевых — это и есть реальная `currentBid`. См. метод `parseCurrentBid`.

#### Структурированные поля `.e*`

Сайт удобно сам разметил поля CSS-классами в `section.about_lot_txt`:

```css
.eMaterial      .eCondition    .eRestoration   .eDefects
.eLocation      .ePayment      .eDelivery      .eDescription
```

Парсинг тривиальный — `$crawler->filter('.eMaterial')->text()` и т.д. Это значит **AI для оценки материала/состояния/описания не нужен** — данные уже структурированы.

#### `metalCaption`

Метод `parseMetalCaption` ищет `<div class="caption">Метал:</div>` и берёт следующий sibling — там лежит реальный металл ("Срібло", "Золото", "Мідь" и т.д.). Это надёжнее чем `.eMaterial` (который у пользователя часто пуст или содержит "як на фото").

#### Sellers info

В `.about_lot_title` структурно лежат:
- `.user_seller span` → nick (`Yuriy99`)
- `.sup_rating .link.green` → rating (`25.76`)

Извлекается через метод `parseSellerFromAboutTitle($crawler)`. `sellerId` — отдельно через `parseSellerId`, regex `/vi(\d+)` в `href` ссылки.

#### `lotId` — fallback цепочка

Метод `extractLotId` пытается три источника подряд:
1. `<meta property="og:url">` → regex `/(\d{6,})-/`
2. inline `window.appData.token` → base64 JSON содержит `"lotId":"N"`
3. fallback `$expectedLotId` параметр

Это страхует от изменений в разметке.

#### Фото

Метод `parsePhotos` ищет regex `https://st.violity.com/auction/big/auctions/[\d/]+/(\d+).jpg`. Возвращает уникальные URL'ы. Главное фото берётся отдельно из `<meta property="og:image">`.

#### `bidStep`

regex по тексту `"Крок ціни від N грн"`.

Результат — `LotDetails` DTO, см. [`app/Services/Parsers/LotDetails.php`](../violity-parser/app/Services/Parsers/LotDetails.php).

### 3.4 `ViolityAuctionSaver` — DTO → БД

**Файл**: [`app/Services/Parsers/ViolityAuctionSaver.php`](../violity-parser/app/Services/Parsers/ViolityAuctionSaver.php)

Два публичных метода:

#### `saveListing(array $previews, ?int $limit = null): array`

Принимает массив `LotPreview` (с листинга), для каждого:
1. Определяет статус: если `endsAt->isPast()` → `STATUS_ENDED`, иначе `STATUS_ACTIVE`
2. Создаёт/обновляет продавца через `touchSeller()` (incrementing `lots_seen_count`)
3. `Auction::updateOrCreate(['lot_id' => ...], [...])` — это критичная идемпотентность: повторный парсинг **не дублирует**, а обновляет

Возвращает stats: `seen, created, updated, active, ended`. Параметр `$limit` — для тестов (обрезает массив `array_slice`).

#### `saveDetails(LotDetails $details): ?Auction`

Принимает уже распарсенную страницу лота, обновляет существующий Auction:
- цена, ставки, watchers, bid_step
- все `e_*` поля и `metal_caption`
- `image_url`, `photo_count`
- `raw_data` → JSON с `photos[], max_autobid, title_from_lot`
- `last_lot_fetch_at` = now()
- если есть `sellerId + rating` — обновляет `Seller.rating`

Возвращает обновлённый Auction или `null` если не нашёл.

### 3.5 `AuctionScorer` — эвристический скоринг 0-100

**Файл**: [`app/Services/Analyzers/AuctionScorer.php`](../violity-parser/app/Services/Analyzers/AuctionScorer.php)

Константа `MIN_SCORE = 40` — порог под которым лот сразу SKIP без дальнейшего анализа.

**Early exits** (возвращают `score=0` мгновенно):
- `fake_word` — в тексте упоминание копія/сувенір/підробка/іграшка
- `expert_word` — продавец сам говорит UNC/Proof/PCGS/нумізмат — он знает цену, не лопухнётся
- `catalog_word` — "по каталогу"/"каталожна ціна"
- `no_photos` — нет фото вообще

**Компоненты скоринга** (суммируются, клампятся в 0-100):

| Компонент | Логика | Диапазон |
|---|---|---|
| `keywords` | вхождение VALUE_WORDS, RARE_ERA_WORDS, QUANTITY_WORDS, UNSURE_WORDS | 0..+85 |
| `metal_caption` | золото=+25, серебро=+15, платина=+25 | 0..+25 |
| `bids` | >20 ставок=-25 (рынок горячий, margin маленький); 0 ставок + close to end=+15 (тихий лот) | -25..+15 |
| `watchers` | много смотрят но не ставят=-15 (что-то не так с лотом) | -15..+5 |
| `seller` | rating ≥200 опытный=+10; rating=0=-10; низкий avg_score продавца=-10 | -25..+10 |

Возвращает массив `{total, early_exit, components, matched_keywords}`. Это используется и для решения "skip vs analyze", и для аудита почему лот получил такую оценку.

### 3.6 `NumistaFetcher` — внешний API для рыночной цены

**Файл**: [`app/Services/PriceComparison/NumistaFetcher.php`](../violity-parser/app/Services/PriceComparison/NumistaFetcher.php)

Стратегия: search → fetch type details → estimate price по составу металла.

```
search(query) → [{title, price_usd, currency, url}, ...]
```

Под капотом:
1. `GET /v3/types?q={query}&category=coin&lang=en&count=3` → список найденных types
2. Для каждого (макс 3): `GET /v3/types/{id}` → details с weight + composition
3. `estimatePrice(details)` парсит композицию:
   - Silver: `weight × fineness × $1.00/гр × 2.5` (multiplier — коллекционная надбавка)
   - Gold: `weight × fineness × $97.00/гр × 1.5`
   - Platinum: `weight × fineness × $31.00/гр × 1.5`
   - Базовые металлы (бронза, медь и т.д.) → `null` (не оцениваем)

Всё кешируется в Redis на 24 часа. Если API возвращает ошибку или ничего не найдено — возвращается пустой массив.

**Известное ограничение**: Numista плохо работает с украинскими/советскими/царскими лотами — записи в БД на английском под их собственным именованием, наш `translator` (см. ниже) даёт примерное совпадение, но матчей часто нет.

### 3.7 `AuctionVerdictEngine` — оркестрация: scorer + Numista + verdict

**Файл**: [`app/Services/PriceComparison/AuctionVerdictEngine.php`](../violity-parser/app/Services/PriceComparison/AuctionVerdictEngine.php)

Главный метод — `evaluate(Auction $auction): array`. Последовательность:

1. **Скоринг**: `scorer->scoreDetailed()` → `breakdown`
2. **Early exit**: если `early_exit !== null` или `total < MIN_SCORE` → возвращает SKIP с risk=100/80
3. **Numista query**: `buildNumistaQuery($auction)` — берёт title + metal_caption, прогоняет через `QUERY_TRANSLATIONS` (regex замены украинских терминов на английские: рубль→ruble, копійка→kopek, СРСР→USSR, золото→gold...). Это **простая, но не идеальная** транслитерация — не покрывает все случаи
4. **Numista call**: `numista->search($query)` → массив цен
5. **Если 0 матчей** → SKIP/UNKNOWN (`verdict=UNKNOWN, risk=50`)
6. **Считаем market price**: берёт **медиану** USD цен, конвертирует в UAH через `ExchangeRateInterface`
7. **Margin**: `($market - $currentBid) / $market * 100`
8. **Risk score** через `calcRiskScore`:
   - `margin > 500%` → +25 (подозрительно хорошо)
   - `margin > 300%` → +15
   - `description_len < 30` → +20
   - `photo_count < 3` → +15
   - `seller.rating < 5` → +20
   - `seller.rating === 0` (нет истории) → +25
   - тихо: 0 ставок + watchers>20 + час до конца → +25
9. **Verdict thresholds** через `determineVerdict`:
   ```
   margin ≥ 400% AND risk ≤ 40   → PLATINUM
   margin ≥ 200% AND risk ≤ 60   → GOOD
   margin ≥ 100% AND risk ≤ 80   → OK
   margin ≥ 50%                  → PASS
   иначе                         → SKIP
   ```

Возвращает огромный массив со всеми промежуточными данными для последующего сохранения в `AuctionAnalysis`.

### 3.8 `TelegramNotifier` — отправка алертов

**Файл**: [`app/Services/Notifications/TelegramNotifier.php`](../violity-parser/app/Services/Notifications/TelegramNotifier.php)

Реализует `AlertNotifierInterface`. Метод `notify(Auction, AuctionAnalysis): bool`:

1. Если token/chatId пусты — лог warning, return false
2. `formatMessage($auction, $analysis)` — формирует HTML-сообщение с эмодзи по verdict, всеми полями
3. POST в Telegram Bot API `/sendMessage` с `parse_mode=HTML`
4. Если успешно — пишет запись в `telegram_alerts` через Eloquent

Метод `sendTestMessage()` — для верификации `violity:setup-telegram`.

Защита `sanitizeUrl` обрезает любые ссылки на не-violity домены — анти-XSS на случай если в title попадёт что-то странное.

---

## 4. Очередь и оркестрация

### 4.1 `AnalyzeAuctionJob` — главный job

**Файл**: [`app/Jobs/AnalyzeAuctionJob.php`](../violity-parser/app/Jobs/AnalyzeAuctionJob.php)

Принимает `int $auctionId` (не Eloquent-модель — Job сериализуется в БД, лучше держать минимум).

Конфиг: `$tries=2, $backoff=[60, 300], $timeout=120`.

Последовательность `handle()`:

1. **Lookup Auction** — если не найден или `ended` → выход
2. **Решение о fetch'е страницы лота**:
   - если `last_lot_fetch_at` null/старше 30 минут — fetch
   - либо если `e_description` пуст
   - иначе пропускаем fetch (экономим запросы к FlareSolverr)
3. **Fetch + parse + saveDetails** — заполняет все `.e*` поля, обновляет `seller.rating`
4. **Создаёт/находит `AuctionAnalysis`** в статусе `analyzing`, фиксирует `analyzed_at_bid = current_bid`
5. **Вызов `AuctionVerdictEngine->evaluate()`** — возвращает финальный result
6. **Сохраняет** все поля analysis (verdict, margin, risk, etc.) + `status=completed`
7. **Обновляет статистику продавца**: `analyzed_count++`, `incrementVerdict()`, running average `avg_base_score`

**Что НЕ делает Job**:
- Не шлёт алерты в Telegram. Это отдельная команда `AlertWindowCommand`, чтобы избежать "выстрелов в воздух" — алертим только когда лот в окне 60 минут до конца.

### 4.2 Команды

#### `violity:parse-listing` — точка входа для парсинга

**Файл**: [`app/Console/Commands/ParseViolityListingCommand.php`](../violity-parser/app/Console/Commands/ParseViolityListingCommand.php)

```bash
php artisan violity:parse-listing [--pages=10] [--limit=N] [--analyze] [--analyze-window=240]
```

- `--pages` — сколько страниц листинга парсить (60 лотов на страницу)
- `--limit` — для тестов: отрезает массив до N карточек
- `--analyze` — после парсинга диспатчит `AnalyzeAuctionJob` для всех `active` лотов с `ends_at` в окне
- `--analyze-window=240` — окно в минутах (по умолчанию 4 часа)

Запускает цикл `for $page = 1 .. $pages`, для каждой страницы fetch + parse + save. URL pattern:
- page 1: `{base}?filter=2&sort=51`
- page N>1: `{base}/pageN?filter=2&sort=51`

`dispatchAnalysis()` — выбирает лоты scope'ами `active()->endingWithin($mins)` + отсутствие completed-анализа, и для каждого делает `AnalyzeAuctionJob::dispatch($id)`.

#### `violity:refresh-hot` — обновление "горячего окна"

**Файл**: [`app/Console/Commands/RefreshHotLotsCommand.php`](../violity-parser/app/Console/Commands/RefreshHotLotsCommand.php)

```bash
php artisan violity:refresh-hot [--window=60] [--bid-jump-percent=10] [--limit=20]
```

Для каждого лота в окне (`active + endingWithin($window)`):
1. fetch lot page → saveDetails (обновит current_bid, bids_count)
2. сравнивает новый bid с `analyzedAtBid` из последнего analysis
3. если рост ≥ `bid-jump-percent` (default 10%) → re-dispatch `AnalyzeAuctionJob`

Это ключевая защита от устаревания анализа. Лот мог получить GOOD при bid=1000, потом за час ставка прыгнула до 5000 — margin уже не GOOD. Без refresh-hot мы бы алертили старый verdict.

#### `violity:alert-window` — отправка алертов

**Файл**: [`app/Console/Commands/AlertWindowCommand.php`](../violity-parser/app/Console/Commands/AlertWindowCommand.php)

```bash
php artisan violity:alert-window [--window=60]
```

Запрос:
```php
Auction::active()
    ->endingWithin($window)
    ->notAlerted()
    ->whereHas('latestAnalysis', verdict IN [PLATINUM, GOOD] AND status=completed)
```

Для каждого:
1. `$notifier->notify($auction, $analysis)` — пытается отправить
2. Если успешно — `auction.alert_sent = true` (защита от повтора)
3. Лог в `telegram_alerts` (записывается изнутри TelegramNotifier)

#### `violity:setup-telegram` — интерактивный wizard

**Файл**: [`app/Console/Commands/SetupTelegramCommand.php`](../violity-parser/app/Console/Commands/SetupTelegramCommand.php)

Интерактивная команда (`$this->ask(...)`):
1. спрашивает bot token
2. предлагает написать боту любое сообщение
3. дёргает `/getUpdates` чтобы автоматически узнать chat_id
4. шлёт тестовое сообщение
5. записывает в `.env`

### 4.3 Scheduler — `routes/console.php`

**Файл**: [`routes/console.php`](../violity-parser/routes/console.php)

```php
Schedule::command('violity:parse-listing --pages=10 --analyze')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('violity:refresh-hot --window=60')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('violity:alert-window --window=60')->everyTwoMinutes()->withoutOverlapping();
Schedule::call(fn() => Auction::where('ends_at', '<', now()->subDays(14))->delete())->daily();
Schedule::call(fn() => DB::table('failed_jobs')->where('failed_at', '<', now()->subDays(7))->delete())->daily();
```

`withoutOverlapping()` гарантирует что предыдущий запуск той же команды должен завершиться. Контейнер `violity-scheduler` каждую минуту проверяет, что пора запускать.

---

## 5. Жизненный цикл одного лота — от появления до алерта

Допустим, на violity.com появился лот **lot_id=999, "Старая монета 1850"**, заканчивается через 3 часа.

```
T+0    scheduler-контейнер тикает каждую минуту
       обнаруживает что */30 cron сработал → запускает:
       artisan violity:parse-listing --pages=10 --analyze

T+0    ParseViolityListingCommand:
       page 1: ViolityFetcher.get(...) → FlareSolverr → 4 сек → HTML
       ViolityListingParser.parse() → 60 LotPreview, среди них наш лот
       ViolityAuctionSaver.saveListing() → INSERT в violity_auctions
         status=active, ends_at=T+3h, current_bid=начальная
       seller_id=N → touchSeller() → INSERT в violity_sellers
       ... повторить для page 2..10 ...

T+0.5  dispatchAnalysis() выбирает лоты с ends_at < T+4h
       лот в окне (3h < 4h) → AnalyzeAuctionJob::dispatch(auction_id=X)
       → INSERT в jobs (database queue)

T+0.5  violity-queue контейнер забирает job из БД
       AnalyzeAuctionJob.handle():
         1. Auction::find(X) → жив, active
         2. last_lot_fetch_at == null → нужен fetch
         3. ViolityFetcher.get(auction.url) → FlareSolverr → 4 сек → HTML лота
         4. ViolityLotParser.parse() → LotDetails (.eMaterial, .eDescription, photos, ...)
         5. ViolityAuctionSaver.saveDetails() → UPDATE violity_auctions
         6. INSERT в auction_analyses (status=analyzing, analyzed_at_bid=current_bid)
         7. AuctionVerdictEngine.evaluate():
            a. AuctionScorer.scoreDetailed() → total=65 (выше MIN_SCORE)
            b. buildNumistaQuery() → "old coin 1850 silver"
            c. NumistaFetcher.search() → 2 матча, median=$30 → 1245 UAH
            d. margin = (1245 - 500) / 1245 × 100 = 59.8%
            e. calcRiskScore() → 15
            f. determineVerdict(59.8, 15) → PASS (50% ≤ 59.8% < 100%)
         8. UPDATE auction_analyses: verdict=PASS, margin=59.8, status=completed
         9. UPDATE violity_sellers: analyzed_count++, pass_count++

T+1h   scheduler тикает → violity:refresh-hot --window=60
       (но наш лот ends_at = T+3h, не попадает в окно 60м)
       skip

T+2h   scheduler тикает → violity:refresh-hot --window=60
       лот ends_at = T+1h, попадает в окно
       Для лота:
         1. ViolityFetcher.get(url) → новый HTML
         2. saveDetails() → новый current_bid (упал ниже из-за активных торгов)
         3. сравнивает old=500 с current=750 → рост 50% (> 10%) → re-dispatch
       → новый AnalyzeAuctionJob
       заново AuctionVerdictEngine.evaluate() →
         margin = (1245 - 750) / 1245 = 39.7% → SKIP
         re_analyzed_count++

T+2h2m violity:alert-window
       WHERE active AND endingWithin(60) AND not alert_sent AND verdict IN (PLATINUM,GOOD)
       наш лот: verdict=SKIP — не попадает

       (Если бы verdict стал GOOD — TelegramNotifier.notify() → POST /sendMessage)

T+3h   лот заканчивается на violity. Через 30 минут scheduler снова дёрнет parse-listing,
       и в листинге его уже не будет. Запись в БД останется со status=active до тех пор,
       пока её не обновит refresh-hot или специальный механизм (его пока нет — TODO).

T+14d  ежедневный cleanup удаляет старые записи.
```

---

## 6. Точки расширения

### 6.1 Включить AI-анализатор (Claude / Gemini)

Все компоненты для этого уже скопированы из olx-coin-parser, но не задействованы:

| Что нужно | Где |
|---|---|
| Сами analyzers | НЕ скопированы (мы их удалили на старте) — нужно вернуть `ClaudeAiAnalyzer`, `GeminiAiAnalyzer` из `coin-grading/olx-coin-parser/app/Services/Analyzers/` |
| Контракт | вернуть `app/Contracts/CoinAnalyzerInterface.php` |
| Binding | добавить в `AppServiceProvider::register()` strategy switch по `AI_PROVIDER` env |
| Использование | в `AuctionVerdictEngine::evaluate()` или прямо в `AnalyzeAuctionJob` — для лотов с `verdict=UNKNOWN` после Numista сделать AI-запрос |

Запросы стоят денег (Claude ~$0.003 за лот по haiku) — поэтому лучше **только для UNKNOWN-лотов**, а не для всех.

### 6.2 WebSocket для real-time bid events

Из разведки известно: violity использует `wss://ws.violity.com:8893/ws` (общий) и `:8892/ws` (страница лота). На странице лота `window.appData.token` — base64 JSON с подписью `{lotId, timestamp, signature}` для подписки.

**Что нужно**:
1. Node.js или PHP Workerman микросервис, подключающийся к WS с JWT
2. Подписка на лоты из БД, у которых `ends_at < 2h`
3. На событие `bid_placed` — `UPDATE current_bid, bids_count, last_bid_at` + re-dispatch анализа

Это устранит `refresh-hot` polling. Точный протокол сообщений не разобран — нужно сначала послушать через `wscat`.

### 6.3 Парсинг проданных лотов (архив)

Цель — собрать baseline исторических цен по категориям ("копейка 1924 СССР"). Текущее ограничение Numista — она даёт melt value × коллекторский множитель, но **реальные коллекционные цены на украинском рынке выше**. Архив проданных дал бы более точную оценку для verdict-формулы.

Где это войдёт — отдельная таблица `auction_archive` + новый `PriceFetcherInterface` (рядом с Numista), который ищет похожие проданные лоты.

### 6.4 Другие категории кроме нумизматики

URL pattern `/ua/auction/{section_id}-{slug}` — `174-numizmatika`. Можно расширить на `175-bonistika`, `176-medali` и т.п. Изменения минимальные — переменная окружения + scheduler-команды на каждую секцию (или multi-section в одной команде).

---

## 7. Эксплуатация

### 7.1 Где смотреть что происходит

| Что | Команда |
|---|---|
| Статус всех контейнеров | `docker ps --filter name=violity-` |
| Логи Laravel | `docker exec violity-app tail -f storage/logs/laravel.log` |
| Логи queue worker | `docker logs violity-queue --tail 50 -f` |
| Логи scheduler | `docker logs violity-scheduler --tail 20 -f` |
| Логи FlareSolverr | `docker logs violity-fetcher --tail 30 -f` |
| Расписание задач | `docker exec violity-app php artisan schedule:list` |
| phpMyAdmin | `http://localhost:38522` (user: violity, pass: secret) |

### 7.2 Ручной запуск

```bash
# распарсить 2 страницы без анализа (только листинг в БД)
docker exec violity-app php artisan violity:parse-listing --pages=2

# с диспатчем анализа для лотов в окне 4ч
docker exec violity-app php artisan violity:parse-listing --pages=10 --analyze

# освежить ставки горячих лотов в окне 1ч
docker exec violity-app php artisan violity:refresh-hot --window=60

# проверить и отправить алерты
docker exec violity-app php artisan violity:alert-window

# очистка всех таблиц для теста (DESTRUCTIVE)
docker exec violity-mysql mysql -uviolity -psecret -e \
  "USE violity_parser; SET FOREIGN_KEY_CHECKS=0;
   TRUNCATE telegram_alerts; TRUNCATE auction_analyses;
   TRUNCATE violity_auctions; TRUNCATE violity_sellers;
   TRUNCATE jobs; SET FOREIGN_KEY_CHECKS=1;"
```

### 7.3 Что делать когда сломается CF bypass

Если все запросы начнут возвращать "Just a moment":

```bash
# обновить образ FlareSolverr
docker pull 21hsmw/flaresolverr:nodriver
docker compose up -d --force-recreate violity-fetcher

# смотреть логи
docker logs violity-fetcher --tail 50 -f
```

Если совсем не помогает — переключиться на ванильный `flaresolverr/flaresolverr` или поднять Playwright-микросервис.

### 7.4 Что делать когда нужно изменить схему БД

Миграций нет. Варианты:
- **Малое изменение**: `docker exec violity-mysql mysql -uviolity -psecret -e "USE violity_parser; ALTER TABLE ..."`
- **Большое**: отредактировать `database/schema.sql`, потом
  ```bash
  docker compose down -v mysql      # удалит volume
  docker compose up -d mysql        # пересоздаст с новой схемой
  ```
  ⚠️ Volume rm удаляет все данные.

### 7.5 Очередь зависла

Если в `jobs` накопились задачи но `failed_jobs` пустая, и они не двигаются:

```bash
# рестарт воркера
docker compose restart violity-queue

# посмотреть что в очереди
docker exec violity-mysql mysql -uviolity -psecret -e \
  "USE violity_parser; SELECT id, queue, attempts, available_at FROM jobs LIMIT 10;"

# принудительно сбросить (DESTRUCTIVE)
docker exec violity-mysql mysql -uviolity -psecret -e "USE violity_parser; TRUNCATE jobs;"
```

---

## 8. Список всех тест-скриптов

В `tests/scratch/` лежат ручные test-сценарии (НЕ phpunit). Полезны для отладки изолированных кусков:

| Файл | Что проверяет |
|---|---|
| `test-listing-parse.php` | unit-парсинг сохранённой фикстуры `tests/fixtures/listing-today.html`, проверка всех селекторов карточки |
| `test-listing-e2e.php` | end-to-end: реальный fetch через FlareSolverr → parse → save 3 лота |
| `test-lot-parse.php` | unit-парсинг страницы лота на фикстуре `lot-hot.html` |
| `test-lot-e2e.php` | end-to-end: взять лот из БД, fetch+parse+saveDetails |
| `test-verdict.php` | scorer + verdict engine на реальном лоте из БД (Numista реальный) |
| `test-verdict-mock.php` | verdict engine с подмененным Numista, 4 сценария margin |
| `test-analyze-3.php` | ручной прогон 3 AnalyzeAuctionJob (без queue) |
| `test-telegram-alert.php` | синтетический PLATINUM analysis + Telegram alert |
| `diag-lot.php` | диагностика: разные `.price_block` и `.about_lot_title` элементы |

Запуск любого: `docker exec violity-app php /var/www/html/tests/scratch/{name}.php`.

---

## 9. Известные ограничения и подводные камни

| Проблема | Где |
|---|---|
| `config('app.timezone')` ≠ `env('APP_TIMEZONE')` если строка hardcoded | `config/app.php:68` — пофиксили на `env('APP_TIMEZONE', 'UTC')` |
| `docker compose restart` НЕ перечитывает env_file — нужен `--force-recreate` | при изменении `.env` |
| `Carbon::isPast()` сравнивает в `APP_TIMEZONE`, а MySQL `NOW()` — в TZ контейнера (UTC) | две согласованные половины: и `now()` Laravel, и raw MySQL должны быть в одной TZ |
| Numista плохо матчит украинские/советские лоты | архитектурное — нужен AI или архив |
| `Crawler::each()` возвращает array, не Crawler — нельзя цепочкой `->each()->filter()` | `ViolityListingParser` использует `array_filter` |
| Vendor пишется как `root:root` при `docker run --rm composer install` через volume mount | косметика, через хост IDE править файлы можно, vendor IDE индексирует но не редактирует |
| FlareSolverr ожидает `POST /v1` без trailing slash; Guzzle с `base_uri` добавлял `/v1/` → 404 | в `ViolityFetcher` использован полный URL вместо base_uri |
