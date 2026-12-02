<?php

declare(strict_types=1);

namespace Mikro\Http;

/**
 * Neměnný HTTP požadavek ve stylu PSR-7.
 *
 * Cesta je uložená tak, jak přišla (percent-encoded); parametry rout se
 * dekódují až v routeru. Atributy slouží k předávání dat mezi middlewary
 * a handlerem (např. parametry routy).
 */
final class Request
{
    use MessageHeaders;

    private string $method;

    private string $path;

    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $query
     * @param array<string, mixed> $serverParams
     */
    public function __construct(
        string $method,
        string $path,
        array $headers = [],
        private array $query = [],
        private string $body = '',
        private mixed $parsedBody = null,
        private array $serverParams = [],
    ) {
        $this->method = strtoupper($method);
        $this->path = $path === '' ? '/' : $path;
        foreach ($headers as $name => $value) {
            $this->setHeader($name, $value);
        }
    }

    /**
     * Pohodlné vytvoření požadavku, hlavně pro testy: `create('GET', '/todos?page=2')`.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function create(string $method, string $uri, array $headers = [], string $body = ''): self
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $queryString = parse_url($uri, PHP_URL_QUERY);
        $query = [];
        if (is_string($queryString)) {
            parse_str($queryString, $query);
        }

        return new self(
            $method,
            is_string($path) ? $path : '/',
            $headers,
            self::stringKeys($query),
            $body,
        );
    }

    /**
     * Sestaví požadavek ze superglobálních proměnných PHP.
     */
    public static function fromGlobals(): self
    {
        $server = self::stringKeys($_SERVER);
        $method = is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET';
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $path = parse_url($uri, PHP_URL_PATH);

        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[self::headerNameFromServerKey(substr($key, 5))] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[self::headerNameFromServerKey($key)] = $value;
            }
        }

        $body = file_get_contents('php://input');
        $request = new self(
            $method,
            is_string($path) ? $path : '/',
            $headers,
            self::stringKeys($_GET),
            $body === false ? '' : $body,
            null,
            $server,
        );

        // formuláře rozparsuje už PHP; JSON řeší JsonBodyParserMiddleware
        if ($method === 'POST' && $_POST !== []) {
            $request = $request->withParsedBody(self::stringKeys($_POST));
        }

        return $request;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): self
    {
        $clone = clone $this;
        $clone->method = strtoupper($method);

        return $clone;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQueryParams(): array
    {
        return $this->query;
    }

    public function getQueryParam(string $name, mixed $default = null): mixed
    {
        return $this->query[$name] ?? $default;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function withQueryParams(array $query): self
    {
        $clone = clone $this;
        $clone->query = $query;

        return $clone;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getParsedBody(): mixed
    {
        return $this->parsedBody;
    }

    public function withParsedBody(mixed $data): self
    {
        $clone = clone $this;
        $clone->parsedBody = $data;

        return $clone;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;

        return $clone;
    }

    /**
     * @return array<string, mixed>
     */
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /**
     * Je tělo požadavku JSON (`application/json` nebo `application/*+json`)?
     */
    public function isJson(): bool
    {
        $type = strtolower(trim(explode(';', $this->getHeaderLine('Content-Type'))[0]));

        return $type === 'application/json' || (str_starts_with($type, 'application/') && str_ends_with($type, '+json'));
    }

    private static function headerNameFromServerKey(string $key): string
    {
        return str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $key))));
    }

    /**
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private static function stringKeys(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
