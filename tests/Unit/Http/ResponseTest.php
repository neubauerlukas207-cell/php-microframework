<?php

declare(strict_types=1);

namespace Mikro\Tests\Unit\Http;

use InvalidArgumentException;
use Mikro\Http\Response;
use Mikro\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ResponseTest extends TestCase
{
    public function testJsonResponseKeepsUnicodeAndSlashes(): void
    {
        $response = Response::json(['title' => 'Koupit mléko', 'url' => '/api/todos/1', 'price' => 10.0], 201);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Created', $response->getReasonPhrase());
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('content-type'));
        self::assertSame('{"title":"Koupit mléko","url":"/api/todos/1","price":10.0}', $response->getBody());
    }

    public function testJsonEncodingFailureThrows(): void
    {
        $this->expectException(\JsonException::class);

        Response::json(['bad' => "\xB1\x31"]);
    }

    public function testFactories(): void
    {
        self::assertSame(204, Response::noContent()->getStatusCode());
        self::assertSame('', Response::noContent()->getBody());
        self::assertSame('text/plain; charset=utf-8', Response::text('ahoj')->getHeaderLine('Content-Type'));
        self::assertSame('<p>ahoj</p>', Response::html('<p>ahoj</p>')->getBody());

        $redirect = Response::redirect('/login', 301);
        self::assertSame(301, $redirect->getStatusCode());
        self::assertSame('/login', $redirect->getHeaderLine('Location'));
    }

    public function testWithStatusAndBodyAreImmutable(): void
    {
        $original = Response::text('a');
        $changed = $original->withStatus(404)->withBody('b');

        self::assertSame(200, $original->getStatusCode());
        self::assertSame('a', $original->getBody());
        self::assertSame(404, $changed->getStatusCode());
        self::assertSame('Not Found', $changed->getReasonPhrase());
        self::assertSame('b', $changed->getBody());
    }

    #[TestWith([99])]
    #[TestWith([600])]
    #[TestWith([-1])]
    public function testInvalidStatusCodeIsRejected(int $status): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Response($status);
    }

    public function testUnknownStatusHasEmptyReasonPhrase(): void
    {
        self::assertSame('', (new Response(299))->getReasonPhrase());
    }
}
