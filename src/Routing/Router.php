<?php

declare(strict_types=1);

namespace Mikro\Routing;

use Closure;
use InvalidArgumentException;
use LogicException;
use Mikro\Http\HttpException;

/**
 * Registr rout se skupinami, pojmenovanými routami a generováním URL.
 *
 * Routy se zkoušejí v pořadí registrace. Když cesta odpovídá, ale metoda
 * ne, vrátí se 405 s hlavičkou `Allow`; když neodpovídá nic, 404.
 * `HEAD` se obslouží routou pro `GET`. Koncové lomítko se ignoruje.
 *
 * @phpstan-import-type Handler from Route
 * @phpstan-import-type Middleware from Route
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    private string $groupPrefix = '';

    /** @var list<Middleware> */
    private array $groupMiddleware = [];

    /**
     * @param Handler $handler
     */
    public function get(string $pattern, Closure|array|string $handler): Route
    {
        return $this->map(['GET'], $pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function post(string $pattern, Closure|array|string $handler): Route
    {
        return $this->map(['POST'], $pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function put(string $pattern, Closure|array|string $handler): Route
    {
        return $this->map(['PUT'], $pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function patch(string $pattern, Closure|array|string $handler): Route
    {
        return $this->map(['PATCH'], $pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function delete(string $pattern, Closure|array|string $handler): Route
    {
        return $this->map(['DELETE'], $pattern, $handler);
    }

    /**
     * @param list<string> $methods
     * @param Handler $handler
     */
    public function map(array $methods, string $pattern, Closure|array|string $handler): Route
    {
        $route = new Route($methods, $this->groupPrefix . '/' . ltrim($pattern, '/'), $handler);
        $route->prependMiddleware($this->groupMiddleware);
        $this->routes[] = $route;

        return $route;
    }

    /**
     * Skupina rout se společným prefixem a middlewary. Skupiny lze vnořovat;
     * middlewary vnější skupiny se spustí dřív než middlewary vnitřní.
     *
     * @param Closure(self): void $routes
     * @param list<Middleware> $middleware
     */
    public function group(string $prefix, Closure $routes, array $middleware = []): void
    {
        $previousPrefix = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;
        $this->groupPrefix = rtrim($previousPrefix . '/' . trim($prefix, '/'), '/');
        $this->groupMiddleware = [...$previousMiddleware, ...$middleware];
        try {
            $routes($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }
    }

    /**
     * @return list<Route>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * @throws HttpException 404, nebo 405 s hlavičkou Allow
     */
    public function match(string $method, string $path): RouteMatch
    {
        $method = strtoupper($method);
        $path = $path === '/' ? '/' : rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        $allowed = [];
        foreach ($this->routes as $route) {
            $params = $route->match($path);
            if ($params === null) {
                continue;
            }
            if ($route->allowsMethod($method) || ($method === 'HEAD' && $route->allowsMethod('GET'))) {
                return new RouteMatch($route, $params);
            }
            array_push($allowed, ...$route->getMethods());
        }

        if ($allowed === []) {
            throw HttpException::notFound(sprintf('No route for %s %s', $method, $path));
        }

        if (in_array('GET', $allowed, true)) {
            $allowed[] = 'HEAD';
        }
        $allowed = array_values(array_unique($allowed));
        sort($allowed);

        throw HttpException::methodNotAllowed($allowed);
    }

    /**
     * URL pojmenované routy, volitelně s query stringem.
     *
     * @param array<string, string|int> $params
     * @param array<string, mixed> $query
     */
    public function url(string $name, array $params = [], array $query = []): string
    {
        $route = $this->findNamed($name) ?? throw new InvalidArgumentException(sprintf('Unknown route "%s"', $name));
        $url = $route->generate($params);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function findNamed(string $name): ?Route
    {
        $found = null;
        foreach ($this->routes as $route) {
            if ($route->getName() !== $name) {
                continue;
            }
            if ($found !== null) {
                throw new LogicException(sprintf('Route name "%s" is used more than once', $name));
            }
            $found = $route;
        }

        return $found;
    }
}
