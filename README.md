# php-microframework

[![CI](https://github.com/neubauerlukas207-cell/php-microframework/actions/workflows/ci.yml/badge.svg)](https://github.com/neubauerlukas207-cell/php-microframework/actions/workflows/ci.yml)

Mikroframework pro PHP 8.2+ napsaný od nuly a **bez jediné běhové závislosti** (Composer slouží jen k autoloadu a vývojovým nástrojům). Obsahuje **router s parametry, constrainty a skupinami**, neměnné **HTTP zprávy ve stylu PSR-7**, **middleware pipeline ve stylu PSR-15**, **DI kontejner s autowiringem přes reflection** a error handler, který každou chybu vrátí jako JSON. Ukázkou je REST API pro úkoly nad SQLite.

```php
$app = new App();
$app->add(JsonBodyParserMiddleware::class);                    // middleware vytvoří kontejner

$app->group('/api', function (Router $r): void {
    $r->get('/todos', [TodoController::class, 'index'])->name('todos.index');
    $r->get('/todos/{id:\d+}', [TodoController::class, 'show'])->name('todos.show');
    $r->post('/todos', [TodoController::class, 'store']);
}, [RequireJsonMiddleware::class]);                            // jen pro tuto skupinu

final class TodoController
{
    public function __construct(private TodoRepository $todos) {}   // autowiring (TodoRepository ← PDO)

    public function show(int $id): Todo                              // "42" z URL → int 42
    {
        return $this->todos->find($id) ?? throw HttpException::notFound("Todo $id not found");
    }                                                                // Todo je JsonSerializable → JSON 200
}
```

```console
$ curl -i -X POST localhost:8080/api/todos -H 'Content-Type: application/json' -d '{"title":"Koupit mléko"}'
HTTP/1.1 201 Created
Location: /api/todos/1
Content-Type: application/json; charset=utf-8

{"id":1,"title":"Koupit mléko","completed":false,"createdAt":"2026-12-02T10:15:00Z","updatedAt":"2026-12-02T10:15:00Z"}

$ curl -i -X POST localhost:8080/api/todos -H 'Content-Type: application/json' -d '{"title":"","done":1}'
HTTP/1.1 422 Unprocessable Content

{"error":{"status":422,"message":"Validation failed","details":{"fields":{"done":"Unknown field","title":"Title must not be empty"}}}}

$ curl -i -X PUT localhost:8080/api/todos/1
HTTP/1.1 405 Method Not Allowed
Allow: DELETE, GET, HEAD, PATCH

{"error":{"status":405,"message":"Method Not Allowed","details":{"allowed":["DELETE","GET","HEAD","PATCH"]}}}
```

## Jak to funguje

```
 Request::fromGlobals()
        │
        ▼
 ErrorHandler ─► globální middlewary ─► Router ─► middlewary skupiny a routy ─► handler
   (výjimka → JSON)                     │ 404 / 405 + Allow                     │ Container::call()
        ▲                                ▼                                        ▼
        └──────────── Response ◄── pole / JsonSerializable / string / null / Response
```

| Část | Soubor | Co dělá |
|---|---|---|
| HTTP | `src/Http/Request.php`, `Response.php` | neměnné zprávy (`with*()` vrací kopii), hlavičky bez ohledu na velikost písmen, ochrana proti vložení CR/LF do hlavičky |
| Middleware | `src/Middleware/Pipeline.php` | „cibule“: první middleware vidí požadavek první a odpověď poslední; middleware může požadavek ukončit sám |
| Router | `src/Routing/Route.php`, `Router.php` | vzor `/posts/{year:\d{4}}/{slug}` se přeloží na jeden regex, statické části se escapují, parametry se URL-dekódují; 404 vs. 405 s `Allow`, `HEAD` obslouží `GET`, pojmenované routy a generování URL s kontrolou constraintů |
| Kontejner | `src/Container/Container.php` | autowiring konstruktorů podle typů, sdílené služby, továrny, `bind()` rozhraní → třída, detekce cyklických závislostí s celým řetězem (`A -> B -> A`) |
| Volání handleru | `Container::call()` | parametry podle jména (parametry routy, převod `"42"` → `int`), podle typu (`Request`) a z kontejneru; nepřevoditelný parametr z URL → 404 |
| Chyby | `src/Middleware/ErrorHandlerMiddleware.php` | `HttpException` určuje status, hlavičky a detaily; ostatní výjimky jsou 500 bez úniku interní zprávy (v ladicím režimu i s výjimkou a trasou) |
| Ukázka | `app/` | todo API: repozitář nad PDO s připravenými dotazy, validace vstupu, stránkování a filtr, `Location` u 201 |

### API ukázkové aplikace

| Metoda | Cesta | Popis |
|---|---|---|
| `GET` | `/api/todos?completed=true&limit=20&offset=0` | seznam s filtrem a stránkováním, v `meta` je celkový počet |
| `POST` | `/api/todos` | vytvoří úkol (`title`, volitelně `completed`) → 201 + `Location` |
| `GET` | `/api/todos/{id}` | detail |
| `PATCH` | `/api/todos/{id}` | částečná úprava |
| `DELETE` | `/api/todos/{id}` | smazání → 204 |
| `GET` | `/health` | stav aplikace a databáze |

## Spuštění

Potřeba je PHP 8.2+ s rozšířeními `pdo_sqlite` a `mbstring`.

```bash
composer install
composer serve            # php -S 127.0.0.1:8080 -t public public/index.php
```

Databáze se vytvoří v `var/todos.sqlite`, jinou lze zadat proměnnou `TODO_DSN` (např. `TODO_DSN=sqlite::memory:`). `APP_DEBUG=1` zapne podrobné chyby.

## Testy a kvalita

```bash
composer test             # PHPUnit
composer analyse          # PHPStan, level max (včetně testů)
```

**101 testů** v PHPUnit 11 (náhodné pořadí, selhání i na varování a deprecations):

- **Router** – constrainty včetně `\d{4}` a alternací (`cs|en` se ukotví celé, `csxyz` neprojde), escapování statických částí (`report.pdf` ≠ `reportXpdf`), URL-dekódování, 404 vs. 405 se seřazenou hlavičkou `Allow`, vnořené skupiny a pořadí middlewarů, obnovení stavu po výjimce ve skupině, generování URL (kódování, chybějící parametr, porušený constraint), odmítnutí chybných vzorů.
- **Kontejner** – autowiring grafu se sdílenými instancemi, `make()` s přepsanými parametry, volitelné závislosti, singleton vs. továrna, srozumitelné chyby (nenavázané rozhraní, skalár bez výchozí hodnoty, abstraktní třída), cyklická závislost i s řetězem, převod skalárů z URL včetně přetečení intu.
- **Middleware a chyby** – pořadí „cibule“, předčasné ukončení, JSON chyby, žádný únik interní zprávy v produkci, hlášení jen chyb 5xx, neplatné/příliš hluboké JSON tělo → 400, 415 pro tělo v jiném formátu.
- **Integrační test API** – celý životní cyklus úkolu nad SQLite v paměti, filtr a stránkování, validace všech polí (včetně délky v UTF-8), prázdný PATCH, chyby routingu, pokus o SQL injection uložený jako obyčejný text.

CI navíc spouští testy na **PHP 8.2, 8.3, 8.4 a 8.5**, PHPStan na nejvyšší úrovni a **smoke test**: nainstaluje projekt bez dev závislostí, spustí `php -S` a curlem projde celé API včetně chybových stavů.

Že testy něco hlídají, jsem ověřil schválně zanesenými chybami v CI na dočasných větvích (chybějící `$` na konci regexu routy, obrácené pořadí middlewarů vnořené skupiny, tichý převod `"abc"` na `int`) – pokaždé selhaly.

## Omezení a další kroky

Tělo zprávy je řetězec (žádné streamy ani nahrávání souborů) a rozhraní jsou jen *ve stylu* PSR-7/PSR-15 – nejsou to přímo `psr/http-message`, aby framework neměl závislosti. Router zkouší routy postupně (pro stovky rout by se hodil jeden spojený regex nebo strom podle segmentů). Dalšími kroky by byly adaptéry na skutečné PSR rozhraní, cache zkompilovaných rout a kontejneru, CORS a autentizační middleware.

## Licence

MIT
