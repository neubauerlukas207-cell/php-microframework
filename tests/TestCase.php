<?php

declare(strict_types=1);

namespace Mikro\Tests;

use Mikro\Http\Request;
use Mikro\Http\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Požadavek s JSON tělem (pole se zakóduje, řetězec se pošle tak, jak je).
     *
     * @param array<mixed>|string|null $json
     */
    protected static function jsonRequest(string $method, string $uri, array|string|null $json = null): Request
    {
        $body = is_array($json) ? json_encode($json, JSON_THROW_ON_ERROR) : ($json ?? '');

        return Request::create($method, $uri, ['Content-Type' => 'application/json'], $body);
    }

    /**
     * Hodnota z JSON těla odpovědi podle cesty s tečkami, např. `error.details.fields.title`.
     */
    protected static function jsonPath(Response $response, string $path): mixed
    {
        $value = $response->decodeJson();
        foreach (explode('.', $path) as $key) {
            self::assertIsArray($value, sprintf('Na cestě "%s" není pole', $path));
            self::assertArrayHasKey($key, $value, sprintf('Klíč "%s" chybí v %s', $key, $response->getBody()));
            $value = $value[$key];
        }

        return $value;
    }
}
