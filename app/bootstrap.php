<?php

declare(strict_types=1);

use Mikro\App;
use Mikro\Container\Container;
use Mikro\Middleware\JsonBodyParserMiddleware;
use Mikro\Middleware\RequireJsonMiddleware;
use Mikro\Routing\Router;
use TodoApp\Todo\TodoController;
use TodoApp\Todo\TodoRepository;

/**
 * Sestaví ukázkovou Todo aplikaci.
 *
 * Konfigurace: `dsn` (výchozí proměnná prostředí TODO_DSN, jinak SQLite
 * soubor ve var/), `debug` (podrobnosti chyb v odpovědi).
 *
 * @param array{dsn?: string, debug?: bool} $config
 */
return static function (array $config = []): App {
    $envDsn = getenv('TODO_DSN');
    $dsn = $config['dsn'] ?? (is_string($envDsn) && $envDsn !== '' ? $envDsn : null);
    if ($dsn === null) {
        $dir = dirname(__DIR__) . '/var';
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Cannot create directory %s', $dir));
        }
        $dsn = 'sqlite:' . $dir . '/todos.sqlite';
    }

    $container = new Container();
    $container->singleton(PDO::class, static function () use ($dsn): PDO {
        $pdo = new PDO($dsn, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        TodoRepository::migrate($pdo);

        return $pdo;
    });

    $app = new App(
        $container,
        debug: $config['debug'] ?? false,
        errorReporter: static function (Throwable $e): void {
            error_log((string) $e);
        },
    );
    $app->add(JsonBodyParserMiddleware::class);

    $app->get('/', static fn (Router $router): array => [
        'name' => 'Todo API',
        'endpoints' => [
            'GET ' . $router->url('todos.index'),
            'POST ' . $router->url('todos.index'),
            'GET|PATCH|DELETE ' . $router->url('todos.show', ['id' => 1]),
            'GET /health',
        ],
    ]);

    $app->get('/health', static function (PDO $pdo): array {
        $stmt = $pdo->query('SELECT 1');

        return ['status' => 'ok', 'database' => $stmt !== false && in_array($stmt->fetchColumn(), [1, '1'], true)];
    });

    $app->group('/api', static function (Router $r): void {
        $r->get('/todos', [TodoController::class, 'index'])->name('todos.index');
        $r->post('/todos', [TodoController::class, 'store']);
        $r->get('/todos/{id:\d+}', [TodoController::class, 'show'])->name('todos.show');
        $r->patch('/todos/{id:\d+}', [TodoController::class, 'update']);
        $r->delete('/todos/{id:\d+}', [TodoController::class, 'destroy']);
    }, [RequireJsonMiddleware::class]);

    return $app;
};
