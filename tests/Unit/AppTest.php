<?php

declare(strict_types=1);

namespace Mikro\Tests\Unit;

use Mikro\App;
use Mikro\Http\Request;
use Mikro\Http\Response;
use Mikro\Middleware\MiddlewareInterface;
use Mikro\Middleware\RequestHandlerInterface;
use Mikro\Routing\RouteMatch;
use Mikro\Routing\Router;
use Mikro\Tests\TestCase;

final class AppTest extends TestCase
{
    public function testHandlerReturnValuesAreConvertedToResponses(): void
    {
        $app = new App();
        $app->get('/array', static fn (): array => ['ok' => true]);
        $app->get('/json', static fn (): \JsonSerializable => new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['serialized' => 1];
            }
        });
        $app->get('/string', static fn (): string => '<h1>Ahoj</h1>');
        $app->get('/null', static fn () => null);
        $app->get('/response', static fn (): Response => Response::text('raw', 202));

        $array = $app->handle(Request::create('GET', '/array'));
        self::assertSame(200, $array->getStatusCode());
        self::assertSame('{"ok":true}', $array->getBody());

        self::assertSame('{"serialized":1}', $app->handle(Request::create('GET', '/json'))->getBody());

        $html = $app->handle(Request::create('GET', '/string'));
        self::assertSame('text/html; charset=utf-8', $html->getHeaderLine('Content-Type'));
        self::assertSame('<h1>Ahoj</h1>', $html->getBody());

        self::assertSame(204, $app->handle(Request::create('GET', '/null'))->getStatusCode());
        self::assertSame(202, $app->handle(Request::create('GET', '/response'))->getStatusCode());
    }

    public function testUnsupportedReturnValueBecomesJson500(): void
    {
        $app = new App();
        $app->get('/bad', static fn (): int => 42);

        $response = $app->handle(Request::create('GET', '/bad'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Internal Server Error', self::jsonPath($response, 'error.message'));
    }

    public function testRouteParametersAreInjectedAndCoerced(): void
    {
        $app = new App();
        $app->get('/users/{id}/posts/{slug}', static fn (int $id, string $slug, Request $request): array => [
            'id' => $id,
            'slug' => $slug,
            'attr' => $request->getAttribute('slug'),
            'route' => $request->getAttribute(RouteMatch::class) instanceof RouteMatch,
        ]);

        $response = $app->handle(Request::create('GET', '/users/7/posts/hello'));

        self::assertSame(['id' => 7, 'slug' => 'hello', 'attr' => 'hello', 'route' => true], $response->decodeJson());
    }

    public function testParameterThatCannotBeCoercedIs404(): void
    {
        $app = new App();
        $app->get('/users/{id}', static fn (int $id): array => ['id' => $id]);

        $response = $app->handle(Request::create('GET', '/users/abc'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testControllersAreAutowiredFromContainer(): void
    {
        $app = new App();
        $app->get('/hello/{name}', [HelloController::class, 'hello'])->name('hello');

        $response = $app->handle(Request::create('GET', '/hello/Ada%20Lovelace'));

        // Router přišel z kontejneru, skalár s výchozí hodnotou zůstal výchozí
        self::assertSame(['message' => 'Hello, Ada Lovelace', 'self' => '/hello/Ada%20Lovelace'], $response->decodeJson());
    }

    public function testErrorsBecomeJsonWithCorrectStatus(): void
    {
        $app = new App();
        $app->get('/items', static fn (): array => []);

        $notFound = $app->handle(Request::create('GET', '/nothing'));
        self::assertSame(404, $notFound->getStatusCode());
        self::assertSame(404, self::jsonPath($notFound, 'error.status'));

        $wrongMethod = $app->handle(Request::create('DELETE', '/items'));
        self::assertSame(405, $wrongMethod->getStatusCode());
        self::assertSame('GET, HEAD', $wrongMethod->getHeaderLine('Allow'));
    }

    public function testHeadRequestHasHeadersButNoBody(): void
    {
        $app = new App();
        $app->get('/doc', static fn (): Response => Response::text('long body')->withHeader('X-Version', '2'));

        $response = $app->handle(Request::create('HEAD', '/doc'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2', $response->getHeaderLine('X-Version'));
        self::assertSame('', $response->getBody());
    }

    public function testGlobalGroupAndRouteMiddlewareRunInOrder(): void
    {
        $app = new App();
        $app->add(static fn (Request $r, RequestHandlerInterface $next): Response => $next->handle($r->withAttribute('trace', ['global'])));
        $app->add(TraceMiddleware::class);
        $app->group('/admin', static function (Router $r): void {
            $r->get('/stats', static fn (Request $request): array => ['trace' => $request->getAttribute('trace')])
                ->middleware(new TraceMiddleware('route'));
        }, [new TraceMiddleware('group')]);
        $app->get('/public', static fn (Request $request): array => ['trace' => $request->getAttribute('trace')]);

        self::assertSame(
            ['trace' => ['global', 'class', 'group', 'route']],
            $app->handle(Request::create('GET', '/admin/stats'))->decodeJson(),
        );
        self::assertSame(['trace' => ['global', 'class']], $app->handle(Request::create('GET', '/public'))->decodeJson());
    }

    public function testExceptionInMiddlewareIsAlsoRenderedAsJson(): void
    {
        $app = new App();
        $app->add(static fn (): Response => throw new \RuntimeException('boom'));
        $app->get('/', static fn (): array => []);

        $response = $app->handle(Request::create('GET', '/'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Internal Server Error', self::jsonPath($response, 'error.message'));
    }

    public function testDebugModeExposesMessage(): void
    {
        $app = new App(debug: true);
        $app->get('/', static fn (): never => throw new \DomainException('Detailní zpráva'));

        self::assertSame('Detailní zpráva', self::jsonPath($app->handle(Request::create('GET', '/')), 'error.message'));
    }
}

final class HelloController
{
    public function __construct(private readonly Router $router, private readonly string $greeting = 'Hello')
    {
    }

    /**
     * @return array{message: string, self: string}
     */
    public function hello(string $name): array
    {
        return ['message' => $this->greeting . ', ' . $name, 'self' => $this->router->url('hello', ['name' => $name])];
    }
}

final class TraceMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $label = 'class')
    {
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $trace = $request->getAttribute('trace', []);
        $trace = is_array($trace) ? $trace : [];
        $trace[] = $this->label;

        return $handler->handle($request->withAttribute('trace', $trace));
    }
}
