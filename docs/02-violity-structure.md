# Структура violity.com

## Стек сайта

- **Backend**: PHP + **Yii2** (опознан по cookies `_identity`, `_csrf`, `cookie-consent` со serialize-формат `%3A2%3A%7B...`)
- **Рендеринг**: server-side (HTML уже наполнен данными, не SPA — не Vue/React/Nuxt)
- **Real-time**: WebSocket на отдельном поддомене + порту
- **Локализация**: `/ua/...`, `/ru/...`
- **Cloudflare**: Managed Challenge + Bot Management

## URL patterns

| Что | URL |
|---|---|
| Категория | `/ua/auction/174-numizmatika` |
| Категория, страница N | `/ua/auction/174-numizmatika/pageN?filter=…&sort=…` |
| Лот | `/ua/{lot_id}-{slug}` (пример: `/ua/123228099-monety-2-sht-2-13`) |
| Продавец | `/ua/vi{seller_id}` (пример: `/ua/vi555408`) |
| Фото HD | `https://st.violity.com/auction/big/auctions/{NN/NN/NN/N}/{photo_id}.jpg` |
| API создания ставки | `/api/bid/create?id={lot_id}&alias={slug}` (POST с CSRF) |
| API "Купити зараз" | `/api/bid/create?id={lot_id}&alias={slug}` (тот же endpoint, режим `blitz`) |
| API auth check | `/api/user/find-out` (POST с `_csrf`) |
| Прочие API | `/api/comment/*`, `/api/complaint/create`, `/api/request-relot/create`, `/api/cookie-consent/set`, `/api/language/change`, `/api/snippet/view`, `/api/user/set-region` |

## Параметры листинга

### `filter=N` — фильтры

| filter | Значение |
|---|---|
| 1 | Активні (default) |
| **2** | **Закінчення сьогодні** ← для нашей задачи (~18000 лотов в нумизматике, 300 страниц по 60) |
| 3 | Додані за 24 години |
| 4 | Цікаві |
| 6 | Нові |
| 8 | Знижки |
| 9 | Купити зараз |
| 11 | Від 1 грн |
| 12 | Пропозиція ціни |

### `sort=N` — сортировки

| sort | Значение |
|---|---|
| 12 | За останньою дією (default cookie) |
| 22 | За популярністю |
| 31 | Ціна |
| 42 | Ставки |
| **51** | **Час** ← по времени окончания (ASC, лоты ближайшие к концу первыми) |
| 62 | Стежить |

### `opts=N` — материал монеты

`opts=75` (золото), `opts=76` (електр), `opts=77` (срібло), `opts=78` (білон), `opts=79` (мідь), `opts=80` (бронза), `opts=81` (латунь), `opts=82-86` (сталь и сплавы), `opts=87` (залізо), `opts=88` (іридій), `opts=89` (титан), `opts=90` (алюміній), `opts=91` (алюмінієва бронза), `opts=92` (мідно-нікель), `opts=93` (мельхіор), `opts=94` (нейзильбер), … (полный список — см. в HTML).

Для нашей задачи `opts` не нужен (материал лота уже структурирован в `.eMaterial` на странице лота).

## Inline state — `window.appData`

### На странице категории
```js
window.appData = {
  token: "eyJ0eXAi...",                  // JWT, для общего WS-канала
  wsUrl: "wss://ws.violity.com:8893/ws", // порт 8893
  locale: "uk-UA",
  auctionId: 1,                          // ID самого аукциона (не категории)
  sectionId: 174,                        // ID секции (нумизматика)
  clientCurrencyId: 980,                 // UAH (ISO 4217)
  viewerId: 0,                           // 0 = guest, иначе user_id
  cp: "cd728bb8102c212b68c13891060fb301"
}
```

### На странице лота
```js
window.appData = {
  token: "<base64 JSON>",                // подпись для подписки на конкретный лот
  wsUrl: "wss://ws.violity.com:8892/ws", // порт 8892 (другой!)
  uid: "cfcd208495"
}
// decoded token:
// {"lotId":"114466283","timestamp":"1776893838","signature":"862734f2d472ff486f2cea760da6ae356f3cac1f7cb13cfac01b9cb46a55a6c"}
```

`signature` — HMAC лота, который сервер проверит при подписке через WS. `timestamp` совпадает с `og:updated_time` лота.

## Структура карточки лота (в листинге)

В листинге **60 карточек на странице** (для нашего фильтра — 39 активных + 17 без ставок + 4 buy_now из 60).

### Распределение классов

| Класс | Значение |
|---|---|
| `.lot` | Активный аукцион (есть ставки) |
| `.lot.no_counters` | Без ставок (только стартовая цена) |
| `.lot.buy_now` | Купити зараз (фиксированная цена) |
| `.lot.has_video` | С видео-превью |
| `.lot.marketplace` | Marketplace-режим |
| `.lot.buy_now.no_counters` | Buy_now без счётчиков |

### Селекторы карточки

```css
article#item{NNNNNN}.lot

  /* фото */
  .preview .img a[href]                → URL лота
  .preview .img img[data-src]          → главное фото (превью)
  .preview .img img[alt]               → название (alt)
  .mark.mark_new                       → бейдж "Новий" (если есть)

  /* верхняя линия */
  .h .ending b                         → "сьогодні" / "завтра" / дата
  .h .ending span                      → "21:34:15" (время или полная дата)

  /* счётчики (только для .lot, не .no_counters) */
  .h .counters .watchers               → число (наблюдатели)
  .h .counters .watchers[data-tooltip] → "24 людини стежить за лотом"
  .h .counters .bids                   → число (ставки)
  .h .counters .bids[data-tooltip]     → "48 ставок"

  /* основные поля */
  .title a                             → название + URL
  .seller a[href]                      → /ua/vi{seller_id}
  .seller a u                          → ник продавца
  .price .current p                    → "1 251" (UAH; пробел-разделитель тысяч)

  /* время */
  .time .created span                  → "23.04.2026, 12:05:47"
  .time .ending b + span               → "сьогодні" + "21:34:15" (или полная дата)
```

### Извлечение полей (псевдокод PHP/Symfony DomCrawler)

```php
$lotId = (int) ltrim($article->attr('id'), 'item');
$url = $article->filter('.preview .img a')->attr('href');
$image = $article->filter('.preview .img img')->attr('data-src');
$title = trim($article->filter('.title a')->text());
$sellerUrl = $article->filter('.seller a')->attr('href');
$sellerId = (int) ltrim(basename($sellerUrl), 'vi');
$sellerNick = trim($article->filter('.seller a u')->text());
$priceStr = $article->filter('.price .current p')->text();           // "1 251"
$currentBid = (int) preg_replace('/\D/', '', $priceStr);
$bidsCount = $article->filter('.h .counters .bids')->count()
    ? (int) $article->filter('.h .counters .bids')->text()
    : 0;
$watchersCount = ...;
$createdStr = $article->filter('.time .created span')->text();
$createdAt = DateTime::createFromFormat('d.m.Y, H:i:s', $createdStr);

// ending — особый случай (формат меняется)
$endingB = $article->filter('.time .ending b')->text();   // "сьогодні" / "завтра" / "" (пусто = дата в span)
$endingSpan = $article->filter('.time .ending span')->text();
$endsAt = parseEnding($endingB, $endingSpan);
```

## Структура страницы лота

URL: `/ua/{lot_id}-{slug}` (пример: `/ua/114466283-one-crown-1888-roku-victoria-sriblo-925-proba`)

### Текущая ставка (current_bid) — ВАЖНО

На странице лота **два** блока с похожими данными — не путать:

```css
/* НАСТОЯЩАЯ текущая ставка (та что в листинге, та что для расчёта margin) */
.price_block.green .ticket .values .current  → "15 880" грн

/* Макс. ставка от автобида одного юзера — информационная, НЕ использовать для margin */
.about_lot_title .li.max_bet                 → "Макс. ставка: 7259 грн"
```

### Структурированные характеристики (золото!)

`section.about_lot_txt` содержит готовые CSS-классы для каждого поля — **парсить тривиально**, не нужно regex/AI:

| Селектор | Поле | Пример |
|---|---|---|
| `.eMaterial` | Матеріал | "як на фото" |
| `.eCondition` | Стан | "Срібло 925 проба. В хорошому стані." |
| `.eRestoration` | Реставрація | "не було." |
| `.eDefects` | Дефекти | "в хорошому стані." |
| `.eLocation` | Місцезнаходження | "Україна, Волинська область, Луцьк" |
| `.ePayment` | Оплата | "Накладений платіж, Приватбанк, ФОП" |
| `.eDelivery` | Доставка | "Нова пошта, Укрпошта" |
| `.eDescription` | Опис (свободный текст) | "1 Крона королеви Вікторії 1888 року. 925 проба." |

В заголовке секции `.caption` стоит метал (например "Метал: Срібло") — отдельное поле, **не путать с `.eMaterial`** (.eMaterial = материал упаковки/носителя).

### Сводка `.about_lot_title`

Одна строка с разделителями:
- `Ставок: 32` — bids_count
- `Макс. ставка: 7259 грн` — max-bid от автобида (НЕ current_bid)
- `Додано: 23.04.2026, 00:37` — created_at
- `Стежить за лотом: 20 людей` — watchers
- `Yuriy99(25.76)` — продавец + **рейтинг** (в листинге рейтинга нет)

### Шаг ставки

`Крок ціни від 1 грн` — встречается несколько раз. Минимальный шаг — единственный важный показатель.

### Галерея HD-фото

Pattern: `https://st.violity.com/auction/big/auctions/{NN/NN/NN/N/}{photo_id}.jpg`

Реальные фото лота имеют последовательные `photo_id` (например `150410396, 150410397, ...150410403` для одного лота — 8 фото). На странице много "соседних" фото (превью связанных лотов) — нужно фильтровать по контексту (галерея в `.gallery`/`.photos` блоке, либо по группировке id).

### OpenGraph meta-теги (fallback)

```
og:title           → название
og:description     → "название (lot_id) Ціна: X.XX USD від користувача N"
og:image           → главное фото HD
og:availability    → in stock / ended
og:condition       → used / new
og:updated_time    → последнее обновление (RFC 822)
product.price.amount    → цена в USD (НЕ UAH!) — для соцсетей
product.price.currency  → USD
```

⚠️ **OG-цена в USD**, в карточке/блоке `.current` — UAH. Использовать UAH для расчётов margin.

## WebSocket для real-time ставок

### URL и порты
- **Порт 8893** — общий канал (на странице категории/листинга)
- **Порт 8892** — канал лотов (на странице лота)

Оба `wss://ws.violity.com:NNNN/ws`.

### Auth
- На странице лота `window.appData.token` — base64 JSON `{lotId, timestamp, signature}`
- Подпись валидируется сервером, по всей видимости для подписки на bid-события одного лота

### Что нужно ещё разобрать

Точный протокол сообщений (формат subscribe, формат bid_placed event) — **не разобран**. План:
1. Открыть страницу лота в Chrome → DevTools → Network → WS → посмотреть фрейм сообщений
2. Либо тестовое подключение через wscat с JWT-token из window.appData

## История ставок

В HTML страницы лота **истории ставок нет** — вероятно подгружается AJAX. Для нашей задачи это не критично — `bids_count` и `current_bid` уже доступны. Если понадобится история — копать DevTools → Network → XHR.

## Авторизация (для справки, в production-парсере не используется)

Сайт использует Yii2 `_identity` cookie + `PHPSESSID`. Для гостевого парсинга **не нужно** — листинг и страницы лотов отдают всё необходимое анонимам.

Если когда-нибудь понадобится:
- Залогиниться в Chrome
- Скопировать `_identity` + `PHPSESSID` cookies
- Передать их в `cookies` параметр FlareSolverr-запроса
- CSRF-токен на каждом POST брать из `<meta name="csrf-token">` свежей страницы
