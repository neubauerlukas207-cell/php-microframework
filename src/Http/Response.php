<?php

declare(strict_types=1);

namespace Mikro\Http;

use InvalidArgumentException;

/**
 * Neměnná HTTP odpověď ve stylu PSR-7. Tělo je řetězec – pro REST API
 * a malé aplikace stačí, streamování framework neřeší.
 */
final class Response
{
    use MessageHeaders;

    public const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    private const REASON_PHRASES = [
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        204 => 'No Content',
        301 => 'Moved Permanently',
        302 => 'Found',
        304 => 'Not Modified',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        415 => 'Unsupported Media Type',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    private int $status;

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(int $status = 200, array $headers = [], private string $body = '')
    {
        $this->status = self::assertStatus($status);
        foreach ($headers as $name => $value) {
            $this->setHeader($name, $value);
        }
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'], json_encode($data, self::JSON_FLAGS));
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'text/plain; charset=utf-8'], $text);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'text/html; charset=utf-8'], $html);
    }

    public static function noContent(): self
    {
        return new self(204);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, ['Location' => $location]);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getReasonPhrase(): string
    {
        return self::REASON_PHRASES[$this->status] ?? '';
    }

    public function withStatus(int $status): self
    {
        $clone = clone $this;
        $clone->status = self::assertStatus($status);

        return $clone;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function withBody(string $body): self
    {
        $clone = clone $this;
        $clone->body = $body;

        return $clone;
    }

    /**
     * Dekóduje JSON tělo (pohodlné hlavně v testech).
     */
    public function decodeJson(): mixed
    {
        return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function assertStatus(int $status): int
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException(sprintf('Invalid HTTP status code %d', $status));
        }

        return $status;
    }
}
