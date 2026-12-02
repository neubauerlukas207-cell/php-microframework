<?php

declare(strict_types=1);

namespace Mikro\Tests\Integration;

use Closure;
use Mikro\App;
use Mikro\Http\Request;
use Mikro\Http\Response;
use Mikro\Tests\TestCase;
use TodoApp\Todo\TodoInput;

/**
 * Celá ukázková aplikace nad SQLite v paměti – od HTTP požadavku po databázi.
 */
final class TodoApiTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        /** @var Closure(array{dsn?: string, debug?: bool}): App $createApp */
        $createApp = require dirname(__DIR__, 2) . '/app/bootstrap.php';
        $this->app = $createApp(['dsn' => 'sqlite::memory:']);
    }

    /**
     * @param array<mixed>|string|null $json
     */
    private function send(string $method, string $uri, array|string|null $json = null): Response
    {
        return $this->app->handle(self::jsonRequest($method, $uri, $json));
    }

    private function createTodo(string $title, bool $completed = false): int
    {
        $response = $this->send('POST', '/api/todos', ['title' => $title, 'completed' => $completed]);
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
        $id = self::jsonPath($response, 'id');
        self::assertIsInt($id);

        return $id;
    }

    public function testFullCrudLifecycle(): void
    {
        $created = $this->send('POST', '/api/todos', ['title' => '  Koupit mléko  ']);
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('/api/todos/1', $created->getHeaderLine('Location'));
        self::assertSame('Koupit mléko', self::jsonPath($created, 'title'), 'mezery se ořežou');
        self::assertFalse(self::jsonPath($created, 'completed'));

        $shown = $this->send('GET', '/api/todos/1');
        self::assertSame(200, $shown->getStatusCode());
        self::assertSame($created->decodeJson(), $shown->decodeJson());

        $updated = $this->send('PATCH', '/api/todos/1', ['completed' => true]);
        self::assertSame(200, $updated->getStatusCode());
        self::assertTrue(self::jsonPath($updated, 'completed'));
        self::assertSame('Koupit mléko', self::jsonPath($updated, 'title'), 'PATCH nemění neposlaná pole');

        $renamed = $this->send('PATCH', '/api/todos/1', ['title' => 'Koupit kefír']);
        self::assertSame('Koupit kefír', self::jsonPath($renamed, 'title'));
        self::assertTrue(self::jsonPath($renamed, 'completed'));

        $deleted = $this->send('DELETE', '/api/todos/1');
        self::assertSame(204, $deleted->getStatusCode());
        self::assertSame('', $deleted->getBody());

        self::assertSame(404, $this->send('GET', '/api/todos/1')->getStatusCode());
        self::assertSame(404, $this->send('DELETE', '/api/todos/1')->getStatusCode());
    }

    public function testListFiltersAndPaginates(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E'] as $i => $title) {
            $this->createTodo($title, $i % 2 === 0);
        }

        $all = $this->send('GET', '/api/todos');
        self::assertSame(['total' => 5, 'limit' => 20, 'offset' => 0], self::jsonPath($all, 'meta'));
        self::assertSame('A', self::jsonPath($all, 'data.0.title'));

        $done = $this->send('GET', '/api/todos?completed=true');
        self::assertSame(3, self::jsonPath($done, 'meta.total'));
        self::assertSame('C', self::jsonPath($done, 'data.1.title'));

        $open = $this->send('GET', '/api/todos?completed=false');
        self::assertSame(2, self::jsonPath($open, 'meta.total'));

        $page = $this->send('GET', '/api/todos?limit=2&offset=2');
        $data = self::jsonPath($page, 'data');
        self::assertIsArray($data);
        self::assertCount(2, $data);
        self::assertSame('C', self::jsonPath($page, 'data.0.title'));
        self::assertSame(5, self::jsonPath($page, 'meta.total'), 'total počítá všechny, ne jen stránku');
    }

    public function testInvalidQueryParametersAreReportedTogether(): void
    {
        $response = $this->send('GET', '/api/todos?completed=maybe&limit=500&offset=-1');

        self::assertSame(422, $response->getStatusCode());
        $fields = self::jsonPath($response, 'error.details.fields');
        self::assertIsArray($fields);
        self::assertSame(['completed', 'limit', 'offset'], array_keys($fields));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'chybí title' => [['completed' => true], 'title'];
        yield 'prázdný title' => [['title' => '   '], 'title'];
        yield 'title není řetězec' => [['title' => 42], 'title'];
        yield 'dlouhý title' => [['title' => str_repeat('á', TodoInput::MAX_TITLE_LENGTH + 1)], 'title'];
        yield 'completed není bool' => [['title' => 'x', 'completed' => 'yes'], 'completed'];
        yield 'neznámé pole' => [['title' => 'x', 'priority' => 1], 'priority'];
        yield 'pole místo objektu' => [['a', 'b'], 'body'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBodies')]
    public function testCreateValidation(mixed $body, string $field): void
    {
        $response = $this->send('POST', '/api/todos', is_array($body) ? $body : null);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Validation failed', self::jsonPath($response, 'error.message'));
        self::assertIsString(self::jsonPath($response, 'error.details.fields.' . $field));
        self::assertSame(0, self::jsonPath($this->send('GET', '/api/todos'), 'meta.total'), 'nic se neuložilo');
    }

    public function testTitleAtMaximumLengthIsAccepted(): void
    {
        $title = str_repeat('ř', TodoInput::MAX_TITLE_LENGTH);

        $response = $this->send('POST', '/api/todos', ['title' => $title]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame($title, self::jsonPath($response, 'title'));
    }

    public function testEmptyPatchIsRejected(): void
    {
        $id = $this->createTodo('Něco');

        $response = $this->send('PATCH', '/api/todos/' . $id, []);

        self::assertSame(422, $response->getStatusCode());
        self::assertIsString(self::jsonPath($response, 'error.details.fields.body'));
    }

    public function testPatchOfMissingTodoIs404(): void
    {
        $response = $this->send('PATCH', '/api/todos/999', ['completed' => true]);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Todo 999 not found', self::jsonPath($response, 'error.message'));
    }

    public function testMalformedJsonIs400(): void
    {
        $response = $this->send('POST', '/api/todos', '{"title": "unterminated');

        self::assertSame(400, $response->getStatusCode());
        self::assertIsString(self::jsonPath($response, 'error.message'));
    }

    public function testNonJsonBodyIs415(): void
    {
        $request = Request::create('POST', '/api/todos', ['Content-Type' => 'application/x-www-form-urlencoded'], 'title=x');

        self::assertSame(415, $this->app->handle($request)->getStatusCode());
    }

    public function testRoutingErrors(): void
    {
        // {id:\d+} nepustí text dál – 404 místo chyby v handleru
        self::assertSame(404, $this->send('GET', '/api/todos/abc')->getStatusCode());

        $response = $this->send('PUT', '/api/todos/1', ['title' => 'x']);
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('DELETE, GET, HEAD, PATCH', $response->getHeaderLine('Allow'));
    }

    public function testHealthAndIndex(): void
    {
        $health = $this->send('GET', '/health');
        self::assertSame(['status' => 'ok', 'database' => true], $health->decodeJson());

        $index = $this->send('GET', '/');
        self::assertSame('Todo API', self::jsonPath($index, 'name'));
        self::assertSame('GET /api/todos', self::jsonPath($index, 'endpoints.0'));
    }

    public function testSqlInjectionAttemptIsStoredAsPlainText(): void
    {
        $title = "x'); DROP TABLE todos; --";
        $id = $this->createTodo($title);

        self::assertSame($title, self::jsonPath($this->send('GET', '/api/todos/' . $id), 'title'));
        self::assertSame(1, self::jsonPath($this->send('GET', '/api/todos'), 'meta.total'));
    }
}
