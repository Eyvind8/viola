# Схема БД violity_parser

Все таблицы лежат в БД `violity_parser`, контейнер `violity-mysql:33062` (логин `violity`/`secret`, через phpMyAdmin: `http://localhost:38522`).

Source of truth — [`violity-parser/database/schema.sql`](../violity-parser/database/schema.sql). Миграции Laravel не используются — все DDL в одном файле. Применяется автоматически при первом запуске MySQL-контейнера.

---

## Бизнес-таблицы

### 1. `violity_auctions` — главная таблица лотов

Один лот = одна запись. Уникальный business key — `lot_id` (из URL `/ua/{lot_id}-{slug}`). Запись создаётся/обновляется через `Auction::updateOrCreate(['lot_id' => …])` в [`ViolityAuctionSaver.php`](../violity-parser/app/Services/Parsers/ViolityAuctionSaver.php).

#### Идентификация

| Поле | Тип | Описание |
|---|---|---|
| `id` | BIGINT PK AUTO_INCREMENT | внутренний ID для FK |
| `lot_id` | BIGINT UNIQUE | ID лота из URL violity (`/ua/123228099-...`) и из `<article id="item123228099">` |
| `title` | VARCHAR(500) | название лота со страницы |
| `url` | VARCHAR(500) | полный URL лота |
| `slug` | VARCHAR(255) NULL | часть URL после `lot_id-` (например `monety-2-sht-2-13`) |

#### Цена и ставки

| Поле | Тип | Описание |
|---|---|---|
| `current_bid` | INT UNSIGNED | текущая ставка в UAH; **главное число для расчёта margin**. Из листинга `.price .current p`, со страницы лота из `.price_block.green .ticket .current` (берём максимум среди не-нулевых) |
| `start_price` | INT NULL | стартовая цена (не парсится пока — TODO) |
| `buy_now_price` | INT NULL | "Купити зараз" — фиксированная цена выкупа (только для buy_now-лотов) |
| `bid_step` | INT NULL | минимальный шаг ставки в UAH (из текста "Крок ціни від N грн" на странице лота) |
| `currency` | CHAR(3) DEFAULT 'UAH' | валюта; на violity всегда UAH |
| `bids_count` | INT UNSIGNED | количество ставок; листинг `.h .counters .bids`, лот — `.about_lot_title` regex "Ставок: N" |
| `watchers_count` | INT UNSIGNED | число наблюдателей |

#### Флаги типа лота

| Поле | Тип | Описание |
|---|---|---|
| `is_buy_now` | BOOL | лот с режимом "купити зараз" (есть фиксированная цена) |
| `is_marketplace` | BOOL | marketplace-режим (продавец = магазин) |
| `has_video` | BOOL | в карточке есть видео |
| `is_new` | BOOL | есть бейдж `.mark_new` ("Новий") |

Эти флаги вычисляются из CSS-классов карточки `<article class="lot buy_now no_counters">` — см. [`ViolityListingParser.php`](../violity-parser/app/Services/Parsers/ViolityListingParser.php).

#### Продавец (denormalized)

| Поле | Тип | Описание |
|---|---|---|
| `seller_id` | INT NULL | внутренний ID продавца (из URL `/ua/vi{seller_id}`). **Не FK constraint** — просто число, для связи с `violity_sellers` |
| `seller_nick` | VARCHAR(100) NULL | ник продавца (для отображения в Telegram-алерте без JOIN) |

#### Структурированные поля со страницы лота

Заполняются методом `ViolityAuctionSaver::saveDetails()` после парсинга страницы лота — там сайт сам разметил поля CSS-классами `.e*` в `<section class="about_lot_txt">`. Это **ключевое преимущество** violity — не нужно AI/regex для парсинга характеристик.

| Поле | Тип | Источник на странице | Пример |
|---|---|---|---|
| `e_material` | VARCHAR(255) NULL | `.eMaterial` | "як на фото" |
| `e_condition` | TEXT NULL | `.eCondition` | "Срібло 925 проба. В хорошому стані." |
| `e_restoration` | VARCHAR(255) NULL | `.eRestoration` | "не було." |
| `e_defects` | TEXT NULL | `.eDefects` | "в хорошому стані." |
| `e_location` | VARCHAR(255) NULL | `.eLocation` | "Україна, Волинська область, Луцьк" |
| `e_payment` | VARCHAR(500) NULL | `.ePayment` | "Накладений платіж, Приватбанк, ФОП" |
| `e_delivery` | VARCHAR(500) NULL | `.eDelivery` | "Нова пошта, Укрпошта" |
| `e_description` | LONGTEXT NULL | `.eDescription` | "1 Крона королеви Вікторії 1888 року. 925 проба." |
| `metal_caption` | VARCHAR(100) NULL | `.caption "Метал: X"` → следующий sibling | "Срібло"/"Золото"/"Мідь" — **надёжнее чем .eMaterial** |

#### Фото

| Поле | Тип | Описание |
|---|---|---|
| `image_url` | VARCHAR(500) NULL | главное фото (HD), берётся из `<meta property="og:image">` страницы лота |
| `photo_count` | INT UNSIGNED | количество HD-фото лота. Считается через regex по URL pattern `https://st.violity.com/auction/big/auctions/.../{photo_id}.jpg` |
| `raw_data` | JSON NULL | всё остальное в одном JSON: список URL всех фото (`photos[]`), `max_autobid` (макс. ставка автобида одного юзера), `title_from_lot` (для аудита), на будущее — token из `window.appData` и т.п. |

#### Время

| Поле | Тип | Описание |
|---|---|---|
| `created_at_violity` | DATETIME NULL | "Додано" с сайта (когда лот выставили). Формат `DD.MM.YYYY, HH:MM:SS` парсится в Europe/Kyiv |
| `ends_at` | DATETIME | "Закінчення" — критичное поле. На листинге часто отображается как "сьогодні 21:34:15" или "завтра 08:15:00" — парсится с учётом текущего дня/завтра в Kyiv TZ. Это поле — основа всех scope-фильтров (`endingWithin($minutes)`) |
| `last_bid_at` | DATETIME NULL | время последней ставки (пока не заполняется — будет когда добавим WebSocket) |
| `last_seen_at` | DATETIME NULL | последний раз когда лот появился в листинге (для определения "пропавших" лотов) |
| `last_lot_fetch_at` | DATETIME NULL | последний fetch страницы лота через FlareSolverr. Используется в `AnalyzeAuctionJob` чтобы не делать лишний fetch чаще раза в 30 минут |

#### Статус и алерт

| Поле | Тип | Описание |
|---|---|---|
| `status` | ENUM('active','ended','cancelled') | определяется в saver: `ends_at->isPast()` → `ended`, иначе `active`. `cancelled` — пока не используется |
| `alert_sent` | BOOL DEFAULT 0 | защита от повторной отправки в Telegram. Ставится в 1 в `AlertWindowCommand` после успешного `TelegramNotifier::notify()` |
| `created_at`, `updated_at` | DATETIME | стандартные Laravel-метки |

#### Индексы

```sql
UNIQUE (lot_id)                          -- business key
INDEX (ends_at)                          -- scope endingWithin()
INDEX (status)                           -- фильтр active
INDEX (alert_sent)                       -- scope notAlerted()
INDEX (seller_id)                        -- relations
INDEX (current_bid)                      -- сортировка по цене
COMPOSITE (status, ends_at, alert_sent)  -- основной composite для alert-window запроса
```

---

### 2. `violity_sellers` — продавцы и их статистика

Создаётся/обновляется в `ViolityAuctionSaver::touchSeller()` при парсинге листинга и в `saveDetails()` при парсинге страницы лота (там обновляется `rating`).

#### Идентификация

| Поле | Тип | Описание |
|---|---|---|
| `id` | BIGINT PK | внутренний |
| `seller_id` | INT UNIQUE | из URL `/ua/vi{seller_id}` |
| `nick` | VARCHAR(100) | публичный ник продавца |
| `url` | VARCHAR(255) NULL | ссылка на профиль |
| `rating` | DECIMAL(8,2) NULL | число из скобок на странице лота `Yuriy99(25.76)` → 25.76. **Только на странице лота**, в листинге его нет |

#### Активность

| Поле | Тип | Описание |
|---|---|---|
| `lots_seen_count` | INT | сколько раз встречали лот этого продавца (incrementer при каждом updateOrCreate auction) |
| `analyzed_count` | INT | сколько лотов проанализировано |
| `skip_count`, `pass_count`, `ok_count`, `good_count`, `platinum_count` | INT | счётчики по каждому verdict (incrementer в `AnalyzeAuctionJob` через `Seller::incrementVerdict()`) |
| `avg_base_score` | FLOAT NULL | running average базового score этого продавца. Используется в `AuctionScorer` — если у продавца historically низкий avg → -10 к скору (плохой знак) |
| `first_seen_at`, `last_seen_at` | DATETIME | временные метки наблюдения |
| `created_at`, `updated_at` | DATETIME | Laravel |

---

### 3. `auction_analyses` — результаты анализа

Один analysis на один аукцион (на самом деле может быть N — re-analyze переписывает существующий через `firstOrCreate` + `re_analyzed_count++`). FK на `violity_auctions.id` с `ON DELETE CASCADE`.

Заполняется полностью в [`AnalyzeAuctionJob::handle()`](../violity-parser/app/Jobs/AnalyzeAuctionJob.php).

#### Идентификация

| Поле | Тип | Описание |
|---|---|---|
| `id` | BIGINT PK | |
| `auction_id` | BIGINT FK CASCADE | ссылка на `violity_auctions.id` |

#### Heuristic scoring

| Поле | Тип | Описание |
|---|---|---|
| `base_score` | INT 0-100 | результат `AuctionScorer::score()` — эвристика по тексту/металлу/ставкам/продавцу |
| `score_breakdown` | JSON NULL | детальная разбивка: `{components: {keywords, metal_caption, bids, watchers, seller}, matched_keywords: {fake, expert, value, rare_era, …}, early_exit: null|'fake_word'|'expert_word'|...}` |

#### AI и сравнение цен

| Поле | Тип | Описание |
|---|---|---|
| `ai_analysis` | JSON NULL | полный ответ Claude/Gemini: `{coin_type, year, country, rarity, authenticity_risk, estimated_market_price_uah, estimated_western_price_usd, warnings, recommendations, provider}`. **NULL** если AI вернул ошибку или score был ниже MIN_SCORE |
| `price_comparison` | JSON NULL | мета-данные для аудита: `{source: 'ai', provider, ai_market_uah, ai_western_usd, sanity: {melt_uah, note, risk_boost}}` — sanity-check от Numista melt-value для драгметаллов |
| `market_price_uah` | DECIMAL(12,2) NULL | рыночная цена из `ai_analysis.estimated_market_price_uah` (denormalized для удобства запросов) |
| `margin_percent` | DECIMAL(8,2) NULL | `(market - current_bid) / market × 100`. Может быть отрицательный (переплата) |
| `profit_uah` | DECIMAL(12,2) NULL | `market - current_bid` (в гривнах) |
| `risk_score` | INT 0-100 NULL | риск: складывается из `margin > 500%` (+25), AI `authenticity_risk=HIGH` (+35), низкое качество описания, мало фото, низкий рейтинг продавца, "подозрительно тихо" в финальном часе |

#### Verdict и статус

| Поле | Тип | Описание |
|---|---|---|
| `verdict` | ENUM | `SKIP, PASS, OK, GOOD, PLATINUM, UNKNOWN, ERROR`. Cast'ится в Eloquent в `App\Enums\Verdict`. Только `GOOD` и `PLATINUM` попадают в `AlertWindowCommand` для отправки в Telegram |
| `status` | ENUM | `pending, analyzing, completed, failed, skipped` — life-cycle самого job'а. Запросы для алертов фильтруют только `completed` |

#### Re-analyze tracking

| Поле | Тип | Описание |
|---|---|---|
| `analyzed_at_bid` | INT NULL | какая была `current_bid` в момент анализа. Используется в [`RefreshHotLotsCommand`](../violity-parser/app/Console/Commands/RefreshHotLotsCommand.php) — если новый bid > analyzed_at_bid на ≥10% → re-dispatch job |
| `re_analyzed_count` | INT DEFAULT 0 | счётчик переанализов (для аудита, чтобы не зациклиться) |
| `analyzed_at` | DATETIME NULL | время финиша анализа |
| `created_at`, `updated_at` | DATETIME | Laravel |

#### Индексы

```sql
INDEX (auction_id)        -- основная связь
INDEX (verdict)           -- фильтр для alert-window
INDEX (status)            -- фильтр completed
INDEX (margin_percent)    -- сортировка для отчётов
```

---

### 4. `telegram_alerts` — лог отправленных алертов

Записывается изнутри `TelegramNotifier::notify()` через `TelegramAlert::create()`. CASCADE на auction, SET NULL на analysis.

| Поле | Тип | Описание |
|---|---|---|
| `id` | BIGINT PK | |
| `auction_id` | BIGINT FK CASCADE | ссылка на лот |
| `analysis_id` | BIGINT FK SET NULL | ссылка на конкретный analysis (может быть NULL если analysis удалится) |
| `verdict` | VARCHAR(20) NULL | строковое значение verdict на момент отправки (для истории — даже если analysis перепишется, увидим что было) |
| `message` | TEXT | полный HTML-текст отправленного сообщения (для аудита и debugging) |
| `sent_at` | DATETIME DEFAULT NOW | время отправки в Telegram |
| `created_at` | DATETIME | дублирует `sent_at` для совместимости (модель имеет `$timestamps = false`) |

#### Индексы

```sql
INDEX (auction_id)
INDEX (sent_at)
```

#### Защита от дубликатов

Не на уровне БД (нет UNIQUE), а на уровне логики: `Auction.alert_sent` ставится в 1 после успешной отправки, и `AlertWindowCommand` фильтрует `notAlerted()`. Это позволяет иметь несколько `telegram_alerts` записей на один auction если когда-нибудь захочется специально слать обновления (но сейчас этого нет).

---

## Системные таблицы Laravel

Все определены в начале `schema.sql`, используются фреймворком. Описаны коротко.

| Таблица | Назначение |
|---|---|
| `migrations` | трекер миграций — у нас не используется, но Laravel требует чтобы таблица была |
| `cache` | Laravel Cache facade. Сюда пишет `NumistaFetcher` — кэширует результаты на 24 часа. Ключи вида `numista_search_*`, `numista_type_*` |
| `cache_locks` | для `Cache::lock()` — атомарные блокировки |
| `jobs` | **главная таблица очереди** Laravel queue. Каждый `AnalyzeAuctionJob::dispatch()` добавляет сюда сериализованную запись. Контейнер `violity-queue` читает её через `php artisan queue:work database`, выполняет, удаляет |
| `failed_jobs` | задачи которые упали 2+ раз (наш `$tries = 2`). Содержит exception, payload, время падения. Если что-то поломалось — смотреть сюда первым делом |
| `job_batches` | для batch-jobs Laravel — у нас не используется |

---

## Eloquent-маппинг

Каждая бизнес-таблица имеет модель в `violity-parser/app/Models/`:

| Таблица | Модель | Файл |
|---|---|---|
| `violity_auctions` | `Auction` | [`app/Models/Auction.php`](../violity-parser/app/Models/Auction.php) |
| `violity_sellers` | `Seller` | [`app/Models/Seller.php`](../violity-parser/app/Models/Seller.php) |
| `auction_analyses` | `AuctionAnalysis` | [`app/Models/AuctionAnalysis.php`](../violity-parser/app/Models/AuctionAnalysis.php) |
| `telegram_alerts` | `TelegramAlert` | [`app/Models/TelegramAlert.php`](../violity-parser/app/Models/TelegramAlert.php) |

Relations:
- `Auction belongsTo Seller` (через denormalized `seller_id`)
- `Auction hasMany AuctionAnalysis`
- `Auction hasOne latestAnalysis` (через `latestOfMany`)
- `Auction hasMany TelegramAlert`
- `AuctionAnalysis belongsTo Auction`
- `TelegramAlert belongsTo Auction, AuctionAnalysis`

Scopes на `Auction`:
- `active()` — `WHERE status = 'active'`
- `endingWithin($minutes)` — `WHERE ends_at BETWEEN NOW() AND NOW()+$minutes AND ends_at > NOW()`
- `notAlerted()` — `WHERE alert_sent = 0`

Scopes на `AuctionAnalysis`:
- `ofVerdict([Verdict])` — `WHERE verdict IN (...)`
- `alertable()` — `ofVerdict([Platinum, Good]) WHERE status='completed'`

---

## Полезные SQL-запросы для phpMyAdmin

```sql
-- Сколько лотов активны / завершены
SELECT status, COUNT(*) FROM violity_auctions GROUP BY status;

-- Топ лотов по margin (только завершённый анализ)
SELECT a.lot_id, LEFT(a.title, 50) title, a.current_bid bid,
       an.verdict, an.margin_percent, an.market_price_uah, an.risk_score
FROM violity_auctions a JOIN auction_analyses an ON an.auction_id = a.id
WHERE an.status = 'completed' AND an.margin_percent IS NOT NULL
ORDER BY an.margin_percent DESC LIMIT 20;

-- Что AI сказал про конкретный лот
SELECT JSON_PRETTY(ai_analysis) FROM auction_analyses WHERE auction_id = 4;

-- Очередь — что ждёт обработки
SELECT id, queue, attempts, FROM_UNIXTIME(available_at) avail
FROM jobs ORDER BY id LIMIT 20;

-- Что упало (если есть)
SELECT id, FROM_UNIXTIME(failed_at) failed_at, SUBSTRING(exception, 1, 200)
FROM failed_jobs ORDER BY id DESC LIMIT 10;

-- Топ продавцов по количеству лотов
SELECT seller_id, nick, rating, lots_seen_count, analyzed_count,
       platinum_count, good_count, ok_count, pass_count, skip_count
FROM violity_sellers
ORDER BY lots_seen_count DESC LIMIT 20;

-- История отправленных Telegram-алертов
SELECT t.id, t.sent_at, t.verdict, a.lot_id, LEFT(a.title, 50) title
FROM telegram_alerts t JOIN violity_auctions a ON a.id = t.auction_id
ORDER BY t.sent_at DESC LIMIT 20;
```
