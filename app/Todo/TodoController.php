<?php

declare(strict_types=1);

namespace TodoApp\Todo;

use Mikro\Http\HttpException;
use Mikro\Http\Request;
use Mikro\Http\Response;
use Mikro\Routing\Router;

/**
 * REST API nad úkoly. Závislosti doplní kontejner (autowiring),
 * `int $id` přijde z parametru routy, `Request` podle typu.
 */
final class TodoController
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly TodoRepository $todos,
        private readonly Router $router,
    ) {
    }

    /**
     * GET /api/todos?completed=true&limit=20&offset=0
     *
     * @return array{data: list<Todo>, meta: array{total: int, limit: int, offset: int}}
     */
    public function index(Request $request): array
    {
        $errors = [];
        $completed = self::boolQuery($request->getQueryParam('completed'), 'completed', $errors);
        $limit = self::intQuery($request->getQueryParam('limit'), 'limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT, $errors);
        $offset = self::intQuery($request->getQueryParam('offset'), 'offset', 0, 0, PHP_INT_MAX, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors, 'Invalid query parameters');
        }

        return [
            'data' => $this->todos->list($completed, $limit, $offset),
            'meta' => ['total' => $this->todos->count($completed), 'limit' => $limit, 'offset' => $offset],
        ];
    }

    /**
     * GET /api/todos/{id}
     */
    public function show(int $id): Todo
    {
        return $this->todos->find($id) ?? throw self::notFound($id);
    }

    /**
     * POST /api/todos → 201 Created + Location
     */
    public function store(Request $request): Response
    {
        $input = TodoInput::forCreate($request->getParsedBody());
        $todo = $this->todos->create((string) $input->title, $input->completed ?? false);

        return Response::json($todo, 201)
            ->withHeader('Location', $this->router->url('todos.show', ['id' => $todo->id]));
    }

    /**
     * PATCH /api/todos/{id} – částečná úprava
     */
    public function update(int $id, Request $request): Todo
    {
        $input = TodoInput::forUpdate($request->getParsedBody());

        return $this->todos->update($id, $input->title, $input->completed) ?? throw self::notFound($id);
    }

    /**
     * DELETE /api/todos/{id} → 204 No Content
     */
    public function destroy(int $id): Response
    {
        if (!$this->todos->delete($id)) {
            throw self::notFound($id);
        }

        return Response::noContent();
    }

    private static function notFound(int $id): HttpException
    {
        return HttpException::notFound(sprintf('Todo %d not found', $id));
    }

    /**
     * @param array<string, string> $errors
     */
    private static function boolQuery(mixed $value, string $name, array &$errors): ?bool
    {
        if ($value === null) {
            return null;
        }
        $bool = is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null;
        if ($bool === null) {
            $errors[$name] = 'Must be true or false';
        }

        return $bool;
    }

    /**
     * @param array<string, string> $errors
     */
    private static function intQuery(mixed $value, string $name, int $default, int $min, int $max, array &$errors): int
    {
        if ($value === null) {
            return $default;
        }
        $int = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null;
        if ($int === null || $int < $min || $int > $max) {
            $errors[$name] = $max === PHP_INT_MAX
                ? sprintf('Must be an integer ≥ %d', $min)
                : sprintf('Must be an integer between %d and %d', $min, $max);

            return $default;
        }

        return $int;
    }
}
