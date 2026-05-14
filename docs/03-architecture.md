# Архитектура парсера

## Принцип: дельта от olx-coin-parser

Брать `~/web_projects/vibe-coding/coin-grading/olx-coin-parser` как фундамент. Точечно адаптировать под аукцион. **Не переписывать с нуля.**

## Reuse-матрица

### Переиспользуем 1:1

- **AI-аналайзеры** (`ClaudeAiAnalyzer`, `GeminiAiAnalyzer`, `NullCoinAnalyzer`) — промпт и формат вывода (`coin_type`, `material`, `rarity`, `authenticity_risk`, `estimated_western_price_usd`) подходят полностью.
- **`NumistaFetcher`** — расчёт melt value по серебру/золоту/платине.
- **`FixedExchangeRate`** — USD/EUR → UAH.
- **`TelegramNotifier`** — формат алертов.
- **Docker-стек, scheduler, queue, schema.sql-подход (без миграций)**.
- **DI-подход, контракты, SOLID-структура** из `app/Services/` + `app/Contracts/`.
- **`CoinBaseScorer`** — почти весь, кроме фильтров `repost_word` / `relist_word` (на аукционе нерелевантно).

### Адаптируем

- **Парсер HTML** — `OlxHtmlParser` → `ViolityHtmlParser` (другие селекторы, структура `.lot` карточки).
- **Saver** — `OlxAdSaver` → `ViolityAuctionSaver` (поля: `current_bid`, `bids_count`, `ends_at`, `seller_rating`).
- **Fetcher** — `OlxSearchFetcher` (Guzzle напрямую) → `ViolityFetcher` (Guzzle → FlareSolverr → violity.com).
- **`NumismaticFilter`** — не нужен (категория 174 уже отфильтровывает).
- **Verdict-формула** — `current_bid` вместо `price`, плюс новые риск-факторы (см. ниже).

### Новые компоненты

- **`ViolityWebSocketClient`** — подключение к `wss://ws.violity.com:8893/ws`, подписка на bid-события активных лотов.
- **`AuctionRefresher`** — для лотов в "горячем окне" (ends_at < 2h) перепарсить страницу лота, обновить current_bid, bids_count.
- **`AlertWindowDispatcher`** — раз в 2 мин выбирать GOLD/GOOD-вердикты с `ends_at BETWEEN NOW() AND NOW()+1h AND NOT alert_sent`, слать в Telegram, помечать.
- **`SessionMonitor`** — детект "Just a moment" в FlareSolverr-ответах, алерт если CF-bypass сломался.

## Поток данных

```
                     FlareSolverr
                   (localhost:8191)
                         ▲
                         │ POST /v1
                         │
┌──────────────────────┐ │
│  ViolityFetcher      │─┘
│  (Guzzle → FS REST)  │
└──────────┬───────────┘
           │ HTML
           ▼
┌──────────────────────┐
│  ViolityHtmlParser   │  ── Symfony DomCrawler
│  parseListing()      │  ── 60 карточек на странице
│  parseLotDetails()   │
└──────────┬───────────┘
           │ DTO[Listing], DTO[LotDetails]
           ▼
┌──────────────────────┐
│  ViolityAuctionSaver │  ── upsert violity_auctions
│  (updateOrCreate)    │  ── flag: ends_at < 2h → диспатч AnalyzeJob
└──────────┬───────────┘
           │ dispatch
           ▼
┌──────────────────────┐                  ┌────────────────────────┐
│  AnalyzeAuctionJob   │ ───────────────► │  ViolityWebSocketClient│
│  (queue)             │   subscribe      │  (постоянный коннект)  │
└──────┬───────────────┘                  └──────────┬─────────────┘
       │                                              │ bid_placed
       ├─► CoinBaseScorer (адаптированный)            │
       ├─► AI Analyzer (Claude/Gemini)                │
       ├─► PriceComparisonEngine + Numista            │
       │                                              │
       ▼                                              ▼
┌─────────────────────────┐               ┌────────────────────────┐
│  CoinAnalysis (verdict) │               │  ViolityAuctionSaver   │
│  + margin, risk_score   │               │  updateBid(id, bid)    │
└──────────┬──────────────┘               └──────────┬─────────────┘
           │                                          │ если bid вырос >X%
           │                                          │ → re-analyze
           ▼                                          ▼
┌──────────────────────────────────────────────────────────────────┐
│            AlertWindowDispatcher (cron каждые 2 мин)              │
│  SELECT GOLD/GOOD WHERE ends_at BETWEEN NOW() AND NOW()+1h        │
│         AND NOT alert_sent                                        │
└──────────────────────────┬───────────────────────────────────────┘
                            │
                            ▼
                    ┌──────────────────┐
                    │ TelegramNotifier │ ──► 📱
                    └──────────────────┘
```

## Scheduler timing

```
┌─────────────────────────────────────────────────────────────┐
│                     scheduler                               │
│                                                              │
│  каждые 30 мин   → violity:parse-listing                    │
│                    URL: ?filter=2&sort=51                    │
│                    парсит, upsert, диспатч AnalyzeJob        │
│                    для лотов с ends_at < 4h                  │
│                                                              │
│  каждые 5 мин    → violity:refresh-hot                      │
│                    рефрешит current_bid у лотов с            │
│                    ends_at < 2h. При росте >10% — re-analyze│
│                                                              │
│  каждые 2 мин    → violity:alert-window                     │
│                    GOLD/GOOD + ends_at < 1h + not alerted    │
│                    → Telegram → mark alerted                 │
│                                                              │
│  щодня 00:00     → cleanup                                  │
│                    DELETE violity_auctions > 14d             │
│                    DELETE SKIP/PASS analyses > 7d            │
└─────────────────────────────────────────────────────────────┘
```

## Verdict-формула (адаптация)

```
margin = (market_price_uah - current_bid_uah) / market_price_uah × 100

risk_score (0-100):
  base — как в olx-parser (margin > 300% +25, > 500% +25, LOW desc +20, ...)

  + специфика аукциона:
  bids_count = 0 AND ends_at < 1h:    +20  (подозрительно тихо)
  bids_count > 15:                     -10  (рынок уже сформировал цену)
  watchers > 30 AND bids = 0:          +15  (наблюдают, но не ставят — что-то не так)
  seller_rating < 50 OR no rating:     +20

verdict:
  margin >= 400% AND risk < 40%   → GOLD
  margin >= 200% AND risk < 60%   → GOOD
  margin >= 100%                  → OK
  margin < 100%                   → PASS
  margin < 50% OR risk > 70%      → SKIP
  no price data                   → UNKNOWN
```

## Схема БД (delta от olx-parser)

### `violity_auctions` (вместо `olx_ads`)

```sql
CREATE TABLE violity_auctions (
  id              BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  lot_id          BIGINT UNSIGNED NOT NULL UNIQUE,    -- /ua/{lot_id}-...
  title           VARCHAR(255) NOT NULL,
  url             VARCHAR(500) NOT NULL,
  image_url       VARCHAR(500),
  description     LONGTEXT,
  raw_data        JSON,

  -- цены
  start_price     INT,                    -- стартовая (если получится)
  current_bid     INT NOT NULL,           -- текущая ставка (UAH)
  buy_now_price   INT NULL,               -- если buy_now тип
  currency        CHAR(3) DEFAULT 'UAH',

  -- ставки и активность
  bids_count      INT DEFAULT 0,
  watchers_count  INT DEFAULT 0,
  has_video       BOOL DEFAULT 0,
  is_marketplace  BOOL DEFAULT 0,
  is_buy_now      BOOL DEFAULT 0,

  -- продавец (FK → violity_sellers)
  seller_id       INT,
  seller_nick     VARCHAR(100),

  -- временные метки
  created_at_violity  DATETIME,           -- "Створено" с сайта
  ends_at             DATETIME NOT NULL,  -- "Закінчення"
  last_bid_at         DATETIME,           -- update от WebSocket / refresh
  last_seen_at        DATETIME,           -- последний успешный fetch

  -- статус
  status          ENUM('active','ended','cancelled') DEFAULT 'active',
  alert_sent      BOOL DEFAULT 0,         -- защита от повторных алертов

  created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  INDEX idx_ends_at (ends_at),
  INDEX idx_status (status),
  INDEX idx_alert_sent (alert_sent),
  INDEX idx_current_bid (current_bid)
);
```

### `coin_analyses` (как в olx-parser, но `olx_ad_id` → `auction_id`)

Дополнительно:
- `analyzed_at_bid INT` — на какой ставке анализировали (для решения "пора re-analyze")
- `re_analyzed_count INT DEFAULT 0` — счётчик переанализов

### `violity_sellers` (вместо `seller_profiles`)

Аналогично, плюс:
- `rating DECIMAL(3,2)` — рейтинг продавца на violity (если парсится)
- `positive_count INT`, `negative_count INT` — отзывы

## Открытые архитектурные вопросы

1. **Где разместить FlareSolverr** — в общем `docker-compose.yml` рядом с Laravel-стеком, или отдельно как системный сервис? Рекомендую **в общем compose** для воспроизводимости.
2. **WebSocket-клиент в Laravel** — отдельный процесс через Workerman/Ratchet, или Node.js-микросервис с RabbitMQ-bridge в Laravel? Зависит от того, насколько разобран WS-протокол. Если простой — Workerman в отдельном supervisor-процессе. Если сложный — Node-микросервис.
3. **Один проект или общие сервисы с olx-parser** — копируем код или выносим shared services (Numista, AI, Telegram, Exchange) в git submodule / composer package? Для домашнего проекта проще копировать, но дрейф появится. Рекомендую **копировать**, рефакторить если станет больно.
4. **Полнота фильтра `filter=2`** — нужно эмпирически проверить, что он действительно даёт все лоты, заканчивающиеся в течение текущего дня (а не только следующие 12 часов или что-то подобное). См. `04-next-steps.md`.
