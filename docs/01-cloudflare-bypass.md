# Cloudflare bypass

## Проблема

Весь домен violity.com под Cloudflare Managed Challenge ("Just a moment..."). Любой обычный HTTP-клиент (Guzzle, curl, requests) получает HTTP 403, причём не только на HTML-страницах — даже `/robots.txt` и `/sitemap.xml` блокируются.

## Что было проверено

| Подход | Результат |
|---|---|
| `curl` с обычным User-Agent | 403 — Just a moment |
| `WebFetch` (внутренний tool) | 403 |
| `curl` с полным набором cookies (включая авторизацию + `cf_clearance`) | **403** ← неожиданно |
| `curl` точная копия рабочего запроса из браузера (`Copy as cURL`) | **403** |

Точная копия рабочего запроса из Chrome всё равно блокируется. **Причина — TLS-fingerprint (JA3/JA4)**: Cloudflare Bot Management проверяет порядок cipher suites, расширения TLS, ALPN — у curl/OpenSSL они отличаются от Chrome/BoringSSL. Cookies, IP, UA, sec-ch-ua headers, всё остальное — корректно. Блокировка происходит на этапе TLS handshake, до проверки cookies.

## Сравнение вариантов обхода

### Класс 1: подделка TLS handshake (без браузера)

| Инструмент | Размер | Chrome версия | Минус |
|---|---|---|---|
| `lwthiker/curl-impersonate` (Docker) | ~80 MB | 116 | Устаревший Chrome, может перестать обманывать CF |
| `curl_cffi` (Python) | ~30 MB | 99-131 | Расхождение со стеком olx-parser (PHP) |
| `cycletls` (Go) | ~20 MB | настраиваемый | Дополнительный язык |

### Класс 2: готовые CF-bypass прокси

| Инструмент | Размер | Минус |
|---|---|---|
| **FlareSolverr** (Docker) | ~700 MB | 15-30 сек первый запрос, ~500 MB RAM |
| **Byparr** (FlareSolverr fork) | ~700 MB | то же |

### Класс 3: настоящий браузер

| Инструмент | Размер | Минус |
|---|---|---|
| Playwright (Node/Python) | ~400 MB | 5-15 сек на запрос, тяжёлый |
| CDP к открытому Chrome пользователя | 0 MB | Требует, чтобы Chrome был открыт |
| botasaurus / nodriver | ~400 MB | то же |

## Решение

**FlareSolverr fork `21hsmw/flaresolverr:nodriver`** (активный форк на библиотеке `nodriver`, поддерживает свежие CF-челленджи включая Turnstile).

Причины выбора:
- Ноль кода (REST API)
- Переживает обновления CF без правок
- На первом тестовом запросе **прошёл за 4.3 секунды без challenge** (`Challenge not detected!`)
- 500-700 MB RAM — приемлемо при 16 GB на машине
- Для нашей частоты парсинга (раз в 5-15 мин на листинг) скорость некритична

## Команды (живая инструкция)

### Запуск
```bash
docker pull 21hsmw/flaresolverr:nodriver

docker run -d \
  --name violity-fetcher \
  --restart unless-stopped \
  -p 8191:8191 \
  -e LOG_LEVEL=info \
  -e TZ=Europe/Kyiv \
  21hsmw/flaresolverr:nodriver
```

### Healthcheck
```bash
curl -s http://localhost:8191/
# {"msg": "FlareSolverr is ready!", "version": "3.4.0", "userAgent": "...Chrome/133.0.0.0..."}
```

### Тестовый запрос
```bash
curl -sX POST http://localhost:8191/v1 \
  -H "Content-Type: application/json" \
  -d '{
    "cmd": "request.get",
    "url": "https://violity.com/ua/auction/174-numizmatika?filter=2&sort=51",
    "maxTimeout": 60000
  }'
```

Ответ:
```json
{
  "status": "ok",
  "message": "Challenge not detected!",
  "solution": {
    "url": "...",
    "status": 200,
    "response": "<html>...полный HTML...</html>",
    "cookies": [...],
    "userAgent": "Mozilla/5.0 ... Chrome/133.0.0.0 ..."
  }
}
```

## Важные замечания

1. **Cookies из браузера НЕ нужны** для гостевого парсинга. FlareSolverr заходит как анонимный пользователь, листинг полностью доступен без авторизации (тег `<body class="violity guest ...">`).
2. **Если когда-нибудь понадобится авторизация** (например, делать ставки, видеть скрытые поля) — передавать cookies через параметр `cookies` в теле запроса к FlareSolverr.
3. **Fallback при поломке CF**: если `21hsmw/flaresolverr:nodriver` начнёт падать — переключиться на `flaresolverr/flaresolverr` или поднять Playwright-микросервис.
4. **IP-привязка**: при переезде на VPS всё придётся перепроверить — CF может на VPS-IP отдавать другой challenge (ASN datacenter блокируется агрессивнее).

## Cookies и сессия (на будущее, если понадобится)

Файл с авторизованными cookies сохранён локально: `cookies.txt` (Netscape format), gitignored. Содержит `PHPSESSID`, `_identity`, `cf_clearance` — но в production-парсере **они не используются** (гостевой режим достаточен).

CSRF-токен в Yii2 — masked, меняется в каждом ответе. В meta-теге `<meta name="csrf-token">`. Нужен только для POST-запросов (нам не нужен — мы только GET).
