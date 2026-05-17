# Диаграмма pipeline: от парсера до Telegram

Все диаграммы — Mermaid. GitHub рендерит их автоматически. Локально — открыть в IDE с Mermaid-плагином (PhpStorm/VSCode) или на https://mermaid.live.

---

## 1. Архитектура — поток данных

Компоненты и связи на уровне сервисов и контейнеров.

```mermaid
flowchart TB
    subgraph external[ВНЕШНИЕ СЕРВИСЫ]
        VIOL[violity.com<br/>Cloudflare]
        ANTHRO[Anthropic API<br/>Claude Haiku 4.5]
        GEM[Google Gemini API<br/>flash-latest]
        NUM[Numista API]
        TG[Telegram Bot API]
    end

    subgraph docker[DOCKER STACK]
        FETCH[violity-fetcher<br/>FlareSolverr :8191]
        MYSQL[(violity-mysql<br/>:33062)]
        REDIS[(violity-redis<br/>:63792)]

        subgraph app[violity-app / queue / scheduler]
            SCHED[Scheduler<br/>каждую минуту<br/>читает cron]
            QUEUE[Queue Worker<br/>читает jobs из БД]

            subgraph cmd[Console Commands]
                PARSE[violity:parse-listing<br/>каждые 30 мин]
                REFRESH[violity:refresh-hot<br/>каждые 5 мин]
                ALERT[violity:alert-window<br/>каждые 2 мин]
            end

            subgraph svc[Services]
                VF[ViolityFetcher]
                VLP[ViolityListing<br/>Parser]
                VLOP[ViolityLot<br/>Parser]
                VAS[ViolityAuction<br/>Saver]
                JOB[AnalyzeAuctionJob]
                SCORER[AuctionScorer<br/>0-100 heuristic]
                AI[CoinAnalyzer<br/>Claude / Gemini]
                VENG[AuctionVerdict<br/>Engine]
                TN[TelegramNotifier]
            end
        end
    end

    SCHED -.запускает.-> PARSE
    SCHED -.запускает.-> REFRESH
    SCHED -.запускает.-> ALERT

    PARSE --> VF
    REFRESH --> VF
    JOB --> VF
    VF -->|POST /v1<br/>request.get| FETCH
    FETCH -->|headless<br/>Chromium| VIOL
    VIOL -->|HTML| FETCH
    FETCH -->|JSON solution| VF

    PARSE --> VLP
    VLP -->|LotPreview[]| VAS
    VAS -->|INSERT/UPDATE| MYSQL
    PARSE -.dispatch.-> QUEUE
    QUEUE -->|read| MYSQL
    QUEUE -->|run| JOB

    JOB --> VLOP
    VLOP -->|LotDetails| VAS

    JOB --> VENG
    VENG --> SCORER
    VENG --> AI
    AI -->|claude| ANTHRO
    AI -->|gemini| GEM
    VENG -.sanity check<br/>для драг металлов.-> NUM
    NUM -.cached 24h.-> REDIS

    VENG -->|verdict + market_uah + margin| JOB
    JOB -->|UPDATE auction_analyses| MYSQL

    REFRESH --> VLOP
    REFRESH -.re-dispatch при bid jump.-> QUEUE

    ALERT -->|SELECT GOOD/PLATINUM<br/>WHERE ends_at < 60min<br/>AND alert_sent=0| MYSQL
    ALERT --> TN
    TN -->|sendMessage| TG
    TN -->|INSERT telegram_alerts<br/>UPDATE alert_sent=1| MYSQL
    TG -.->|📱 уведомление| USER([Пользователь])

    style VIOL fill:#fcd34d,color:#000
    style ANTHRO fill:#a78bfa,color:#fff
    style GEM fill:#60a5fa,color:#fff
    style TG fill:#34d399,color:#fff
    style NUM fill:#f87171,color:#fff
    style FETCH fill:#fb923c,color:#fff
    style MYSQL fill:#94a3b8,color:#fff
    style REDIS fill:#dc2626,color:#fff
    style JOB fill:#fbbf24,color:#000
    style VENG fill:#10b981,color:#fff
    style AI fill:#a78bfa,color:#fff
    style TN fill:#34d399,color:#fff
    style USER fill:#06b6d4,color:#fff
```

**Цветовая легенда:**
- 🟡 violity.com — целевой сайт
- 🟠 FlareSolverr — обход CF
- 🟣 AI-сервисы (Claude / Gemini)
- 🟢 Telegram, VerdictEngine, Notifier — выходные узлы
- 🔴 Numista (опционально), Redis cache
- ⚪ MySQL — состояние

---

## 2. Жизненный цикл одного лота — sequence

Что происходит во времени с конкретным лотом от появления на violity до Telegram-алерта.

```mermaid
sequenceDiagram
    autonumber
    participant V as violity.com
    participant FS as FlareSolverr
    participant SC as Scheduler
    participant PC as parse-listing<br/>Command
    participant Q as Queue Worker
    participant J as AnalyzeAuctionJob
    participant AI as Claude API
    participant DB as MySQL
    participant AC as alert-window<br/>Command
    participant TG as Telegram

    Note over V: T+0: появился лот<br/>"10 рублів 1904, золото"<br/>ends_at = T+3h, bid = 50k UAH

    SC->>PC: каждые 30 мин<br/>тикает по cron
    PC->>FS: getListing(page1..10)
    FS->>V: headless Chromium<br/>обходит CF challenge
    V-->>FS: HTML листинга
    FS-->>PC: clean HTML

    PC->>PC: ViolityListingParser.parse()<br/>60 LotPreview из карточек
    PC->>DB: ViolityAuctionSaver.saveListing()<br/>INSERT violity_auctions<br/>INSERT violity_sellers

    PC->>DB: SELECT active + ends_at<4h<br/>+ нет analysis
    Note over PC,DB: лот попадает в выборку
    PC->>Q: AnalyzeAuctionJob::dispatch(id)<br/>INSERT jobs

    Q->>J: dequeue, handle()
    J->>DB: SELECT auction WHERE id=X

    Note over J: первый анализ —<br/>last_lot_fetch_at = NULL<br/>→ нужен fetch страницы лота

    J->>FS: getLot(auction.url)
    FS->>V: headless Chromium
    V-->>FS: HTML страницы лота
    FS-->>J: clean HTML

    J->>J: ViolityLotParser.parse()<br/>извлекает .e* поля,<br/>фото, current_bid, рейтинг
    J->>DB: ViolityAuctionSaver.saveDetails()<br/>UPDATE auction<br/>UPDATE seller.rating
    J->>DB: INSERT auction_analyses<br/>status=analyzing<br/>analyzed_at_bid=50000

    J->>J: AuctionScorer.scoreDetailed()<br/>keywords + металл + ставки → 65

    Note over J: score ≥ MIN_SCORE=40<br/>→ зовём AI

    J->>AI: POST /v1/messages<br/>с prompt по структурированным полям
    AI-->>J: JSON {coin_type, rarity,<br/>authenticity_risk,<br/>estimated_market_price_uah: 150000,<br/>warnings: [...]}

    J->>J: AuctionVerdictEngine.evaluate()<br/>margin = (150k-50k)/150k × 100 = 66.7%<br/>risk = base + auth_risk + ...<br/>verdict thresholds → GOOD

    J->>DB: UPDATE auction_analyses<br/>verdict=GOOD, margin=66.7,<br/>market_price_uah=150000,<br/>status=completed,<br/>ai_analysis = {...}
    J->>DB: UPDATE seller<br/>analyzed_count++,<br/>good_count++

    Note over V,DB: ... время идёт, лот к концу ...

    Note over SC: T+2h —<br/>лот в окне 60 мин

    SC->>AC: alert-window каждые 2 мин
    AC->>DB: SELECT WHERE active<br/>AND endingWithin(60)<br/>AND alert_sent=0<br/>AND latestAnalysis.verdict<br/>IN (GOOD, PLATINUM)
    DB-->>AC: наш лот

    AC->>TG: TelegramNotifier.notify()<br/>POST /sendMessage<br/>HTML с deal-details
    TG-->>AC: 200 OK
    AC->>DB: INSERT telegram_alerts<br/>UPDATE auction.alert_sent=1

    TG-->>USER: 📱 уведомление<br/>"GOOD: маржа +66.7%<br/>10 рублів 1904 року<br/>50 000 / ~150 000 UAH"

    actor USER as Пользователь
```

---

## 3. Состояния verdict

```mermaid
stateDiagram-v2
    [*] --> Pending: dispatch AnalyzeAuctionJob

    Pending --> Analyzing: job picked by worker
    Analyzing --> Failed: exception / API error
    Analyzing --> Skipped: early_exit<br/>(fake_word, expert_word,<br/>catalog_word, no_photos)
    Analyzing --> Completed: scorer + AI отработали

    Failed --> Pending: retry (tries=2)
    Failed --> [*]: failed_jobs

    Completed --> SKIP: margin<50% OR risk>70<br/>OR base_score<40
    Completed --> PASS: margin 50-100%
    Completed --> OK: margin 100-200%<br/>risk ≤ 80
    Completed --> GOOD: margin 200-400%<br/>risk ≤ 60
    Completed --> PLATINUM: margin ≥ 400%<br/>risk ≤ 40
    Completed --> UNKNOWN: AI не дал цены<br/>(market_price=0)

    GOOD --> AlertSent: alert-window<br/>через ≤ 60 мин до конца
    PLATINUM --> AlertSent: alert-window<br/>через ≤ 60 мин до конца
    AlertSent --> [*]: 📱 Telegram

    SKIP --> ReAnalyzed: refresh-hot:<br/>bid вырос >10%<br/>от analyzed_at_bid
    PASS --> ReAnalyzed: то же
    OK --> ReAnalyzed: то же
    UNKNOWN --> ReAnalyzed: то же

    ReAnalyzed --> Pending: re-dispatch job

    state SKIP <<choice>>
    state PASS <<choice>>
    state OK <<choice>>
    state UNKNOWN <<choice>>
```

---

## 4. Расписание (cron-таблица)

```mermaid
gantt
    title Scheduler — расписание команд (день)
    dateFormat HH:mm
    axisFormat %H:%M

    section parse-listing
    pages=10 --analyze (each 30 min)    :crit, 00:00, 30m
    повтор                                       :30m
    повтор                                       :30m
    повтор                                       :30m
    повтор                                       :30m

    section refresh-hot
    window=60 (each 5 min, lightweight) :active, 00:00, 5m
    повтор × 11                                  :55m

    section alert-window
    window=60 (each 2 min)                       :00:00, 2m
    повтор × 29                                  :58m

    section daily cleanup
    DELETE old auctions + failed_jobs   :milestone, 00:00, 0m
```

---

## Notes

- **Идемпотентность**: `Auction::updateOrCreate(['lot_id' => ...])` — повторный парсинг не дублирует. `AuctionAnalysis::firstOrCreate(['auction_id' => ...])` — один analysis на лот, переанализ обновляет существующий + `re_analyzed_count++`.
- **Защита от двойного алерта**: `auction.alert_sent = 1` после успешной отправки + `notAlerted()` scope в `AlertWindowCommand`.
- **Кэширование AI**: AI-ответ хранится в `auction_analyses.ai_analysis` JSON. Повторный вызов engine для того же лота **не** дёргает Claude — берёт из БД (если `last_lot_fetch_at` не старше 30 мин и `e_description` не пуст в Auction).
- **Скип ради экономии токенов**: если `base_score < 40` или early_exit (fake/expert/catalog/no_photos) — AI **не вызывается**. Это режет ~70% бесполезных запросов.
