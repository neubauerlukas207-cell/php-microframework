<?php

declare(strict_types=1);

namespace Mikro\Tests\Unit\Middleware;

use Mikro\Http\HttpException;
use Mikro\Http\Request;
use Mikro\Http\Response;
use Mikro\Middleware\CallableHandler;
use Mikro\Middleware\CallableMiddleware;
use Mikro\Middleware\ErrorHandlerMiddleware;
use Mikro\Middleware\JsonBodyParserMiddleware;
use Mikro\Middleware\Pipeline;
use Mikro\Middleware\RequestHandlerInterface;
use Mikro\Middleware\RequireJsonMiddleware;
use Mikro\Tests\TestCase;
use RuntimeException;

final class MiddlewareTest extends TestCase
{
    /** @var list<string> */
    private array $log = [];

    private function recorder(string $name): CallableMiddleware
    {
        return new CallableMiddleware(function (Request $r, RequestHandlerInterface $next) use ($name): Response {
            $this->log[] = "$name:před";
            $response = $next->handle($r);
            $this->log[] = "$name:po";

            return $response;
        });
    }

    private function handler(?Response $response = null): CallableHandler
    {
        return new CallableHandler(function (Request $r) use ($response): Response {
            $this->log[] = 'handler';

            return $response ?? Response::text('ok');
        });
    }

    private static function throwing(\Throwable $e): CallableHandler
    {
        return new CallableHandler(static fn (Request $r): Response => throw $e);
    }

    public function testPipelineRunsMiddlewareLikeAnOnion(): void
    {
        $pipeline = new Pipeline($this->handler(), [$this->recorder('a'), $this->recorder('b')]);

        $pipeline->handle(Request::create('GET', '/'));

        self::assertSame(['a:před', 'b:před', 'handler', 'b:po', 'a:po'], $this->log);
    }

    public function testMiddlewareCanShortCircuit(): void
    {
        $deny = new CallableMiddleware(static fn (Request $r, RequestHandlerInterface $next): Response => Response::text('stop', 403));
        $pipeline = new Pipeline($this->handler(), [$this->recorder('a'), $deny, $this->recorder('b')]);

        $response = $pipeline->handle(Request::create('GET', '/'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['a:před', 'a:po'], $this->log, 'handler ani další middleware se nespustí');
    }

    public function testMiddlewareCanChangeRequestAndResponse(): void
    {
        $middleware = new CallableMiddleware(static function (Request $r, RequestHandlerInterface $next): Response {
            return $next->handle($r->withAttribute('user', 'ada'))->withHeader('X-Powered-By', 'mikro');
        });
        $handler = new CallableHandler(static function (Request $r): Response {
            $user = $r->getAttribute('user');

            return Response::text(is_string($user) ? $user : '-');
        });

        $response = (new Pipeline($handler))->pipe($middleware)->handle(Request::create('GET', '/'));

        self::assertSame('ada', $response->getBody());
        self::assertSame('mikro', $response->getHeaderLine('X-Powered-By'));
    }

    public function testPipeReturnsNewPipeline(): void
    {
        $base = new Pipeline($this->handler());
        $extended = $base->pipe($this->recorder('a'));

        $base->handle(Request::create('GET', '/'));
        self::assertSame(['handler'], $this->log);

        $this->log = [];
        $extended->handle(Request::create('GET', '/'));
        self::assertSame(['a:před', 'handler', 'a:po'], $this->log);
    }

    public function testErrorHandlerRendersHttpExceptionAsJson(): void
    {
        $handler = self::throwing(HttpException::methodNotAllowed(['GET', 'POST']));

        $response = (new ErrorHandlerMiddleware())->process(Request::create('PUT', '/'), $handler);

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, POST', $response->getHeaderLine('Allow'));
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['error' => ['status' => 405, 'message' => 'Method Not Allowed', 'details' => ['allowed' => ['GET', 'POST']]]],
            $response->decodeJson(),
        );
    }

    public function testEmptyHttpExceptionMessageFallsBackToReasonPhrase(): void
    {
        $response = (new ErrorHandlerMiddleware())->process(Request::create('GET', '/'), self::throwing(new HttpException(429)));

        self::assertSame('Too Many Requests', self::jsonPath($response, 'error.message'));
    }

    public function testNonErrorStatusInHttpExceptionBecomes500(): void
    {
        $response = (new ErrorHandlerMiddleware())->process(Request::create('GET', '/'), self::throwing(new HttpException(200, 'Odd')));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(500, self::jsonPath($response, 'error.status'));
    }

    public function testUnexpectedErrorsDoNotLeakDetailsInProduction(): void
    {
        $reported = [];
        $middleware = new ErrorHandlerMiddleware(false, static function (\Throwable $e) use (&$reported): void {
            $reported[] = $e->getMessage();
        });

        $response = $middleware->process(Request::create('GET', '/'), self::throwing(new RuntimeException('DB password is hunter2')));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['error' => ['status' => 500, 'message' => 'Internal Server Error']], $response->decodeJson());
        self::assertStringNotContainsString('hunter2', $response->getBody());
        self::assertSame(['DB password is hunter2'], $reported, 'chyba 5xx se nahlásí do logu');
    }

    public function testClientErrorsAreNotReported(): void
    {
        $reported = 0;
        $middleware = new ErrorHandlerMiddleware(false, static function () use (&$reported): void {
            $reported++;
        });

        $middleware->process(Request::create('GET', '/'), self::throwing(HttpException::notFound()));

        self::assertSame(0, $reported);
    }

    public function testDebugModeShowsExceptionDetails(): void
    {
        $response = (new ErrorHandlerMiddleware(true))->process(
            Request::create('GET', '/'),
            self::throwing(new \LogicException('Broken invariant')),
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Broken invariant', self::jsonPath($response, 'error.message'));
        self::assertSame(\LogicException::class, self::jsonPath($response, 'error.debug.exception'));
        self::assertIsArray(self::jsonPath($response, 'error.debug.trace'));
    }

    public function testJsonBodyIsParsedIntoArray(): void
    {
        $seen = null;
        $handler = new CallableHandler(static function (Request $r) use (&$seen): Response {
            $seen = $r->getParsedBody();

            return Response::noContent();
        });

        (new JsonBodyParserMiddleware())->process(self::jsonRequest('POST', '/', '{"title":"Čaj","tags":["a"]}'), $handler);

        self::assertSame(['title' => 'Čaj', 'tags' => ['a']], $seen);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidJsonBodies(): iterable
    {
        yield 'syntaktická chyba' => ['{"title": '];
        yield 'skalár' => ['"just a string"'];
        yield 'číslo' => ['42'];
        yield 'příliš hluboké' => [str_repeat('[', 10) . str_repeat(']', 10)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidJsonBodies')]
    public function testInvalidJsonBodyIsBadRequest(string $body): void
    {
        try {
            (new JsonBodyParserMiddleware(5))->process(self::jsonRequest('POST', '/', $body), $this->handler());
            self::fail('Čekána výjimka');
        } catch (HttpException $e) {
            self::assertSame(400, $e->getStatusCode());
        }
        self::assertSame([], $this->log, 'handler se nespustí');
    }

    public function testNonJsonAndEmptyBodiesPassThroughUntouched(): void
    {
        $parser = new JsonBodyParserMiddleware();
        $form = Request::create('POST', '/', ['Content-Type' => 'text/plain'], '{"not":"parsed"}');
        $seen = [];
        $handler = new CallableHandler(static function (Request $r) use (&$seen): Response {
            $seen[] = $r->getParsedBody();

            return Response::noContent();
        });

        $parser->process($form, $handler);
        $parser->process(self::jsonRequest('POST', '/', ''), $handler);

        self::assertSame([null, null], $seen);
    }

    public function testRequireJsonRejectsBodiesWithOtherContentType(): void
    {
        $middleware = new RequireJsonMiddleware();

        try {
            $middleware->process(Request::create('POST', '/', ['Content-Type' => 'text/plain'], 'x'), $this->handler());
            self::fail('Čekána výjimka');
        } catch (HttpException $e) {
            self::assertSame(415, $e->getStatusCode());
        }

        // GET a DELETE tělo nemají, projdou
        self::assertSame(200, $middleware->process(Request::create('GET', '/'), $this->handler())->getStatusCode());
        self::assertSame(200, $middleware->process(Request::create('DELETE', '/'), $this->handler())->getStatusCode());
        self::assertSame(200, $middleware->process(self::jsonRequest('PATCH', '/', '{}'), $this->handler())->getStatusCode());
    }
}
