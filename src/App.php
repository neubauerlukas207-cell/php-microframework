<?php

declare(strict_types=1);

namespace Mikro;

use Closure;
use JsonSerializable;
use LogicException;
use Mikro\Container\Container;
use Mikro\Container\ParameterCoercionException;
use Mikro\Http\HttpException;
use Mikro\Http\Request;
use Mikro\Http\Response;
use Mikro\Http\ResponseEmitter;
use Mikro\Middleware\CallableHandler;
use Mikro\Middleware\CallableMiddleware;
use Mikro\Middleware\ErrorHandlerMiddleware;
use Mikro\Middleware\MiddlewareInterface;
use Mikro\Middleware\Pipeline;
use Mikro\Middleware\RequestHandlerInterface;
use Mikro\Routing\Route;
use Mikro\Routing\RouteMatch;
use Mikro\Routing\Router;
use Throwable;

/**
 * Aplikace: spojuje kontejner, router a middlewary.
 *
 * Průchod požadavku:
 *
 *     ErrorHandler → globální middlewary → Router → middlewary skupiny/routy → handler
 *
 * Handler může vrátit Response, pole nebo JsonSerializable (→ JSON 200),
 * řetězec (→ text/html) nebo null (→ 204 No Content).
 *
 * @phpstan-import-type Handler from Route
 * @phpstan-import-type Middleware from Route
 */
final class App implements RequestHandlerInterface
{
    private readonly Router $router;

    private readonly ErrorHandlerMiddleware $errorHandler;

    /** @var list<Middleware> */
    private array $middleware = [];

    /**
     * @param (Closure(Throwable): void)|null $errorReporter
     */
    public function __construct(
        private readonly Container $container = new Container(),
        bool $debug = false,
        ?Closure $errorReporter = null,
    ) {
        $this->router = new Router();
        $this->errorHandler = new ErrorHandlerMiddleware($debug, $errorReporter);
        $container->set(self::class, $this);
        $container->set(Router::class, $this->router);
    }

    public function getContainer(): Container
    {
        return $this->container;
    }

    public function getRouter(): Router
    {
        return $this->router;
    }

    /**
     * Globální middleware: instance, název třídy (vytvoří ji kontejner)
     * nebo closure `fn (Request $r, RequestHandlerInterface $next): Response`.
     *
     * @param Middleware $middleware
     */
    public function add(MiddlewareInterface|Closure|string $middleware): self
    {
        $this->middleware[] = $middleware;

        return $this;
    }

    /**
     * @param Handler $handler
     */
    public function get(string $pattern, Closure|array|string $handler): Route
    {
        return $this->router->get($pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function post(string $pattern, Closure|array|string $handler): Route
    {
        return $this->router->post($pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function put(string $pattern, Closure|array|string $handler): Route
    {
        return $this->router->put($pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function patch(string $pattern, Closure|array|string $handler): Route
    {
        return $this->router->patch($pattern, $handler);
    }

    /**
     * @param Handler $handler
     */
    public function delete(string $pattern, Closure|array|string $handler): Route
    {
        return $this->router->delete($pattern, $handler);
    }

    /**
     * @param Closure(Router): void $routes
     * @param list<Middleware> $middleware
     */
    public function group(string $prefix, Closure $routes, array $middleware = []): void
    {
        $this->router->group($prefix, $routes, $middleware);
    }

    public function handle(Request $request): Response
    {
        $pipeline = new Pipeline(
            new CallableHandler($this->dispatch(...)),
            [$this->errorHandler, ...$this->resolveMiddleware($this->middleware)],
        );
        $response = $pipeline->handle($request);

        // HEAD vrací stejné hlavičky jako GET, ale bez těla
        return $request->getMethod() === 'HEAD' ? $response->withBody('') : $response;
    }

    /**
     * Obslouží požadavek ze superglobálních proměnných a odešle odpověď.
     */
    public function run(): void
    {
        (new ResponseEmitter())->emit($this->handle(Request::fromGlobals()));
    }

    private function dispatch(Request $request): Response
    {
        $match = $this->router->match($request->getMethod(), $request->getPath());
        foreach ($match->params as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        $request = $request->withAttribute(RouteMatch::class, $match);

        $pipeline = new Pipeline(
            new CallableHandler(fn (Request $r): Response => $this->invoke($match, $r)),
            $this->resolveMiddleware($match->route->getMiddleware()),
        );

        return $pipeline->handle($request);
    }

    private function invoke(RouteMatch $match, Request $request): Response
    {
        try {
            $result = $this->container->call(
                $match->route->getHandler(),
                [...$match->params, Request::class => $request],
            );
        } catch (ParameterCoercionException $e) {
            // např. /todos/abc pro handler s `int $id` – takový zdroj neexistuje
            throw new HttpException(404, 'Not Found', previous: $e);
        }

        return self::toResponse($result);
    }

    private static function toResponse(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            $result === null => Response::noContent(),
            is_string($result) => Response::html($result),
            is_array($result), $result instanceof JsonSerializable => Response::json($result),
            default => throw new LogicException(sprintf(
                'Handler returned %s; expected Response, array, JsonSerializable, string or null',
                get_debug_type($result),
            )),
        };
    }

    /**
     * @param list<Middleware> $middleware
     * @return list<MiddlewareInterface>
     */
    private function resolveMiddleware(array $middleware): array
    {
        return array_map(function (MiddlewareInterface|Closure|string $m): MiddlewareInterface {
            if ($m instanceof MiddlewareInterface) {
                return $m;
            }
            if ($m instanceof Closure) {
                return new CallableMiddleware($m);
            }
            $instance = $this->container->get($m);
            if (!$instance instanceof MiddlewareInterface) {
                throw new LogicException(sprintf('"%s" is not a middleware', $m));
            }

            return $instance;
        }, $middleware);
    }
}
