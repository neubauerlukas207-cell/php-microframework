<?php

declare(strict_types=1);

namespace Mikro\Tests\Unit\Http;

use InvalidArgumentException;
use Mikro\Http\Request;
use Mikro\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RequestTest extends TestCase
{
    public function testCreateParsesPathAndQuery(): void
    {
        $request = Request::create('get', '/todos?completed=true&tags[]=a&tags[]=b');

        self::assertSame('GET', $request->getMethod());
        self::assertSame('/todos', $request->getPath());
        self::assertSame(['completed' => 'true', 'tags' => ['a', 'b']], $request->getQueryParams());
        self::assertSame('true', $request->getQueryParam('completed'));
        self::assertSame(10, $request->getQueryParam('limit', 10));
    }

    public function testHeadersAreCaseInsensitiveButKeepOriginalName(): void
    {
        $request = Request::create('GET', '/', ['X-Request-Id' => 'abc', 'Accept' => ['text/html', 'application/json']]);

        self::assertTrue($request->hasHeader('x-request-id'));
        self::assertSame(['abc'], $request->getHeader('X-REQUEST-ID'));
        self::assertSame('text/html, application/json', $request->getHeaderLine('accept'));
        self::assertSame([], $request->getHeader('Missing'));
        self::assertSame('', $request->getHeaderLine('Missing'));
        self::assertSame(['X-Request-Id', 'Accept'], array_keys($request->getHeaders()));
    }

    public function testWithersReturnNewInstanceAndKeepOriginal(): void
    {
        $original = Request::create('GET', '/a', ['Accept' => 'text/html']);

        $changed = $original
            ->withHeader('accept', 'application/json')
            ->withAddedHeader('ACCEPT', 'text/plain')
            ->withAttribute('user', 42)
            ->withParsedBody(['x' => 1])
            ->withMethod('post');

        self::assertSame('text/html', $original->getHeaderLine('Accept'));
        self::assertNull($original->getAttribute('user'));
        self::assertNull($original->getParsedBody());
        self::assertSame('GET', $original->getMethod());

        self::assertSame(['application/json', 'text/plain'], $changed->getHeader('Accept'));
        // přidání ke stávající hlavičce zachová název z withHeader()
        self::assertSame(['accept'], array_keys($changed->getHeaders()));
        self::assertSame(42, $changed->getAttribute('user'));
        self::assertSame(['x' => 1], $changed->getParsedBody());
        self::assertSame('POST', $changed->getMethod());
        self::assertFalse($changed->withoutHeader('ACCEPT')->hasHeader('Accept'));
    }

    public function testAttributeDefaultDistinguishesNullValue(): void
    {
        $request = Request::create('GET', '/')->withAttribute('nothing', null);

        self::assertNull($request->getAttribute('nothing', 'default'));
        self::assertSame('default', $request->getAttribute('missing', 'default'));
    }

    public function testHeaderValueWithNewlineIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // pokus o podvržení další hlavičky
        Request::create('GET', '/')->withHeader('X-Name', "value\r\nSet-Cookie: admin=1");
    }

    public function testInvalidHeaderNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Request::create('GET', '/')->withHeader('Bad Header', 'x');
    }

    #[DataProvider('contentTypes')]
    public function testJsonContentTypeDetection(string $contentType, bool $expected): void
    {
        $request = Request::create('POST', '/', ['Content-Type' => $contentType]);

        self::assertSame($expected, $request->isJson());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function contentTypes(): iterable
    {
        yield 'json' => ['application/json', true];
        yield 'json s charsetem' => ['Application/JSON; charset=utf-8', true];
        yield 'problem+json' => ['application/problem+json', true];
        yield 'formulář' => ['application/x-www-form-urlencoded', false];
        yield 'text' => ['text/plain', false];
        yield 'json bez application' => ['text/json', false];
    }

    public function testFromGlobalsReadsServerVariables(): void
    {
        $backup = [$_SERVER, $_GET, $_POST];
        try {
            $_SERVER = [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/api/todos?page=2',
                'HTTP_X_REQUEST_ID' => 'r-1',
                'HTTP_ACCEPT_LANGUAGE' => 'cs',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            ];
            $_GET = ['page' => '2'];
            $_POST = ['title' => 'Nákup'];

            $request = Request::fromGlobals();
        } finally {
            [$_SERVER, $_GET, $_POST] = $backup;
        }

        self::assertSame('POST', $request->getMethod());
        self::assertSame('/api/todos', $request->getPath());
        self::assertSame(['page' => '2'], $request->getQueryParams());
        self::assertSame('r-1', $request->getHeaderLine('X-Request-Id'));
        self::assertSame('cs', $request->getHeaderLine('Accept-Language'));
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertSame(['title' => 'Nákup'], $request->getParsedBody());
    }
}
