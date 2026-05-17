# Диаграмма pipeline: от парсера до Telegram

Каждая секция — PNG (видно в любом markdown-вьювере) + опциональный раскрывающийся Mermaid-исходник для интерактивного просмотра на GitHub.

PNG генерируются из `.mmd` файлов в [`diagrams/`](diagrams/) через `mermaid-cli`:

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd)/docs:/data" minlag/mermaid-cli \
  -i /data/diagrams/pipeline-architecture.mmd \
  -o /data/images/pipeline-architecture.png \
  -b transparent -s 2
```

---

## 1. Архитектура — поток данных

Компоненты и связи на уровне сервисов и контейнеров. Внешние сервисы справа (violity.com, Claude, Gemini, Numista, Telegram), Docker-стек по центру.

![Архитектура](images/pipeline-architecture.png)

**Цветовая легенда:**
- 🟡 violity.com — целевой сайт (Cloudflare)
- 🟠 FlareSolverr — обход CF
- 🟣 AI-сервисы (Claude / Gemini)
- 🟢 Telegram, VerdictEngine, Notifier — выходные узлы
- 🔴 Numista (опциональный sanity check), Redis
- ⚪ MySQL — состояние

<details>
<summary>Mermaid-исходник (интерактивный на GitHub)</summary>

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
    VLP -->|LotPreviews| VAS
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
    VENG -.sanity check.-> NUM
    NUM -.cached 24h.-> REDIS

    VENG -->|verdict + market_uah| JOB
    JOB -->|UPDATE auction_analyses| MYSQL

    REFRESH --> VLOP
    REFRESH -.re-dispatch.-> QUEUE

    ALERT -->|SELECT GOOD/PLATINUM| MYSQL
    ALERT --> TN
    TN -->|sendMessage| TG
    TN -->|INSERT telegram_alerts| MYSQL
    TG -.->|notification| USER([Пользователь])
```

</details>

---

## 2. Жизненный цикл одного лота — sequence

Что происходит во времени с конкретным лотом от появления на violity до Telegram-алерта.

![Sequence diagram](images/pipeline-sequence.png)

<details>
<summary>Mermaid-исходник</summary>

```mermaid
sequenceDiagram
    autonumber
    participant V as violity.com
    participant FS as FlareSolverr
    participant SC as Scheduler
    participant PC as parse-listing
    participant Q as Queue Worker
    participant J as AnalyzeAuctionJob
    participant AI as Claude API
    participant DB as MySQL
    participant AC as alert-window
    participant TG as Telegram
    actor U as Пользователь

    Note over V: T+0: лот появился<br/>"10 рублів 1904, золото"<br/>ends_at = T+3h, bid = 50k UAH

    SC->>PC: каждые 30 мин (cron)
    PC->>FS: getListing(page 1..10)
    FS->>V: headless Chromium<br/>обходит CF
    V-->>FS: HTML листинга
    FS-->>PC: clean HTML

    PC->>PC: ViolityListingParser.parse()<br/>60 LotPreview из карточек
    PC->>DB: saveListing() — INSERT auctions + sellers

    PC->>DB: SELECT active + ends_at<4h + no analysis
    PC->>Q: dispatch AnalyzeAuctionJob

    Q->>J: handle()
    J->>DB: SELECT auction
    J->>FS: getLot(url)
    FS->>V: headless Chromium
    V-->>FS: HTML лота
    FS-->>J: clean HTML

    J->>J: ViolityLotParser.parse()
    J->>DB: saveDetails() + INSERT analysis<br/>status=analyzing

    J->>J: AuctionScorer → 65
    J->>AI: prompt со структурированными полями
    AI-->>J: JSON с market_uah, rarity, risks

    J->>J: AuctionVerdictEngine.evaluate()<br/>margin = 66.7%<br/>verdict → GOOD

    J->>DB: UPDATE analysis: verdict=GOOD,<br/>margin=66.7, market=150k

    Note over V,DB: ... время идёт ...

    SC->>AC: alert-window каждые 2 мин
    AC->>DB: SELECT GOOD/PLATINUM + ≤60min<br/>+ alert_sent=0
    AC->>TG: TelegramNotifier.notify()
    TG-->>AC: 200 OK
    AC->>DB: INSERT telegram_alerts<br/>UPDATE alert_sent=1

    TG-->>U: notification<br/>GOOD: маржа +66.7%
```

</details>

---

## 3. Состояния verdict

Все переходы между статусами analysis и условия алерта/переанализа.

![Verdict states](images/pipeline-states.png)

<details>
<summary>Mermaid-исходник</summary>

```mermaid
stateDiagram-v2
    [*] --> Pending: dispatch AnalyzeAuctionJob

    Pending --> Analyzing: job picked by worker
    Analyzing --> Failed: exception / API error
    Analyzing --> Skipped: early_exit<br/>fake/expert/catalog<br/>no_photos
    Analyzing --> Completed: scorer + AI отработали

    Failed --> Pending: retry (tries=2)
    Failed --> [*]: failed_jobs

    Completed --> SKIP: margin<50%<br/>OR risk>70<br/>OR score<40
    Completed --> PASS: margin 50-100%
    Completed --> OK: margin 100-200%<br/>risk ≤ 80
    Completed --> GOOD: margin 200-400%<br/>risk ≤ 60
    Completed --> PLATINUM: margin ≥ 400%<br/>risk ≤ 40
    Completed --> UNKNOWN: AI не дал цены

    GOOD --> AlertSent: ≤ 60 мин до конца
    PLATINUM --> AlertSent: ≤ 60 мин до конца
    AlertSent --> [*]: Telegram

    SKIP --> ReAnalyzed: bid вырос >10%
    PASS --> ReAnalyzed: bid вырос >10%
    OK --> ReAnalyzed: bid вырос >10%
    UNKNOWN --> ReAnalyzed: bid вырос >10%

    ReAnalyzed --> Pending: re-dispatch
```

</details>

---

## Notes

- **Идемпотентность**: `Auction::updateOrCreate(['lot_id' => ...])` — повторный парсинг не дублирует. `AuctionAnalysis::firstOrCreate(['auction_id' => ...])` — один analysis на лот, переанализ обновляет существующий + `re_analyzed_count++`.
- **Защита от двойного алерта**: `auction.alert_sent = 1` после успешной отправки + `notAlerted()` scope в `AlertWindowCommand`.
- **Кэширование AI**: AI-ответ хранится в `auction_analyses.ai_analysis` JSON. Повторный вызов engine для того же лота **не** дёргает Claude — берёт из БД (если `last_lot_fetch_at` не старше 30 мин и `e_description` не пуст в Auction).
- **Скип ради экономии токенов**: если `base_score < 40` или early_exit (fake/expert/catalog/no_photos) — AI **не вызывается**. Это режет ~70% бесполезных запросов.

## Регенерация диаграмм

При изменении `.mmd` файлов в [`diagrams/`](diagrams/):

```bash
cd docs
for f in diagrams/*.mmd; do
  out="images/$(basename ${f%.mmd}).png"
  docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/data" minlag/mermaid-cli \
    -i "/data/$f" -o "/data/$out" -b transparent -s 2
done
```
