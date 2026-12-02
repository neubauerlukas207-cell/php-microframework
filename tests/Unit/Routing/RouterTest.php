<?php

declare(strict_types=1);

namespace Mikro\Tests\Unit\Routing;

use InvalidArgumentException;
use LogicException;
use Mikro\Http\HttpException;
use Mikro\Routing\Router;
use Mikro\Tests\TestCase;

final class RouterTest extends TestCase
{
    private static function handler(): \Closure
    {
        return static fn (): string => 'ok';
    }

    public function testMatchesStaticAndParametrizedRoutes(): void
    {
        $router = new Router();
        $home = $router->get('/', self::handler());
        $show = $router->get('/users/{id}', self::handler());

        self::assertSame($home, $router->match('GET', '/')->route);
        $match = $router->match('GET', '/users/42');
        self::assertSame($show, $match->route);
        self::assertSame(['id' => '42'], $match->params);
    }

    public function testParametersAreUrlDecoded(): void
    {
        $router = new Router();
        $router->get('/tags/{name}', self::handler());

        self::assertSame(['name' => 'čaj a káva'], $router->match('GET', '/tags/%C4%8Daj%20a%20k%C3%A1va')->params);
    }

    public function testConstraintsRestrictWhatMatches(): void
    {
        $router = new Router();
        $byId = $router->get('/posts/{id:\d+}', self::handler());
        $bySlug = $router->get('/posts/{slug:[a-z0-9-]+}', self::handler());
        $archive = $router->get('/archive/{year:\d{4}}/{month:0[1-9]|1[0-2]}', self::handler());

        self::assertSame($byId, $router->match('GET', '/posts/15')->route);
        self::assertSame($bySlug, $router->match('GET', '/posts/hello-world')->route);
        self::assertSame(['year' => '2024', 'month' => '07'], $router->match('GET', '/archive/2024/07')->params);
        self::assertSame($archive, $router->match('GET', '/archive/2024/12')->route);

        foreach (['/archive/24/07', '/archive/2024/13', '/posts/Hello', '/posts/1/2'] as $path) {
            try {
                $router->match('GET', $path);
                self::fail(sprintf('%s neměla odpovídat', $path));
            } catch (HttpException $e) {
                self::assertSame(404, $e->getStatusCode(), $path);
            }
        }
    }

    public function testAlternationInConstraintIsAnchoredAsWhole(): void
    {
        $router = new Router();
        $router->get('/lang/{code:cs|en}', self::handler());

        $this->expectException(HttpException::class);
        // bez uzávorkování by „cs|en“ dovolilo i „csXYZ“
        $router->match('GET', '/lang/csxyz');
    }

    public function testStaticPartsAreNotTreatedAsRegex(): void
    {
        $router = new Router();
        $router->get('/files/report.pdf', self::handler());

        self::assertSame([], $router->match('GET', '/files/report.pdf')->params);
        $this->expectException(HttpException::class);
        $router->match('GET', '/files/reportXpdf');
    }

    public function testUnknownPathIs404(): void
    {
        $router = new Router();
        $router->get('/a', self::handler());

        try {
            $router->match('GET', '/b');
            self::fail('Čekána výjimka');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function testWrongMethodIs405WithSortedAllowHeader(): void
    {
        $router = new Router();
        $router->get('/items', self::handler());
        $router->post('/items', self::handler());
        $router->map(['PUT', 'DELETE'], '/items', self::handler());

        try {
            $router->match('PATCH', '/items');
            self::fail('Čekána výjimka');
        } catch (HttpException $e) {
            self::assertSame(405, $e->getStatusCode());
            self::assertSame(['Allow' => 'DELETE, GET, HEAD, POST, PUT'], $e->getHeaders());
            self::assertSame(['allowed' => ['DELETE', 'GET', 'HEAD', 'POST', 'PUT']], $e->getDetails());
        }
    }

    public function testHeadIsServedByGetRoute(): void
    {
        $router = new Router();
        $get = $router->get('/page', self::handler());

        self::assertSame($get, $router->match('HEAD', '/page')->route);
    }

    public function testTrailingSlashIsIgnored(): void
    {
        $router = new Router();
        $route = $router->get('/todos/', self::handler());

        self::assertSame('/todos', $route->getPattern());
        self::assertSame($route, $router->match('GET', '/todos/')->route);
        self::assertSame($route, $router->match('GET', '/todos')->route);
    }

    public function testFirstRegisteredRouteWins(): void
    {
        $router = new Router();
        $specific = $router->get('/users/me', self::handler());
        $router->get('/users/{id}', self::handler());

        self::assertSame($specific, $router->match('GET', '/users/me')->route);
    }

    public function testNestedGroupsCombinePrefixesAndMiddlewareInOrder(): void
    {
        $router = new Router();
        $router->group('/api', function (Router $r): void {
            $r->get('/status', self::handler());
            $r->group('v1/', function (Router $r): void {
                $r->get('/users', self::handler())->middleware('route');
            }, ['inner']);
        }, ['outer']);
        $outside = $router->get('/status', self::handler());

        $status = $router->match('GET', '/api/status')->route;
        self::assertSame(['outer'], $status->getMiddleware());

        $users = $router->match('GET', '/api/v1/users')->route;
        self::assertSame('/api/v1/users', $users->getPattern());
        self::assertSame(['outer', 'inner', 'route'], $users->getMiddleware());

        // po skončení skupiny se prefix ani middlewary nepřenášejí
        self::assertSame('/status', $outside->getPattern());
        self::assertSame([], $outside->getMiddleware());
    }

    public function testGroupStateIsRestoredWhenCallbackThrows(): void
    {
        $router = new Router();
        try {
            $router->group('/admin', static function (): void {
                throw new \RuntimeException('chyba při registraci');
            }, ['auth']);
        } catch (\RuntimeException) {
        }

        $route = $router->get('/public', self::handler());
        self::assertSame('/public', $route->getPattern());
        self::assertSame([], $route->getMiddleware());
    }

    public function testUrlGenerationEncodesAndValidatesParameters(): void
    {
        $router = new Router();
        $router->get('/users/{id:\d+}/posts/{slug}', self::handler())->name('post');
        $router->get('/', self::handler())->name('home');

        self::assertSame('/', $router->url('home'));
        self::assertSame('/users/7/posts/a%20b%2Fc', $router->url('post', ['id' => 7, 'slug' => 'a b/c']));
        self::assertSame('/users/7/posts/x?page=2&q=caf%C3%A9', $router->url('post', ['id' => 7, 'slug' => 'x'], ['page' => 2, 'q' => 'café']));
    }

    public function testUrlGenerationRejectsInvalidInput(): void
    {
        $router = new Router();
        $router->get('/users/{id:\d+}', self::handler())->name('user');

        $cases = [
            fn () => $router->url('user'),
            fn () => $router->url('user', ['id' => 'abc']),
            fn () => $router->url('nope'),
        ];
        foreach ($cases as $i => $case) {
            try {
                $case();
                self::fail(sprintf('Případ %d měl selhat', $i));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDuplicateRouteNameIsReported(): void
    {
        $router = new Router();
        $router->get('/a', self::handler())->name('same');
        $router->get('/b', self::handler())->name('same');

        $this->expectException(LogicException::class);
        $router->url('same');
    }

    public function testInvalidPatternsAreRejectedAtRegistration(): void
    {
        $router = new Router();
        $patterns = ['/a/{id}/{id}', '/a/{id:[0-9}', '/a/{id', '/a/{ bad }'];
        foreach ($patterns as $pattern) {
            try {
                $router->get($pattern, self::handler());
                self::fail(sprintf('Vzor %s měl být odmítnut', $pattern));
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
