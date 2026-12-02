<?php

declare(strict_types=1);

namespace Mikro\Http;

use RuntimeException;
use Throwable;

/**
 * Výjimka nesoucí HTTP status. Error handler z ní udělá JSON odpověď
 * se stejným statusem, zprávou, hlavičkami a případnými detaily.
 */
class HttpException extends RuntimeException
{
    /**
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $details
     */
    public function __construct(
        private readonly int $statusCode,
        string $message = '',
        private readonly array $headers = [],
        private readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function badRequest(string $message = 'Bad Request', ?Throwable $previous = null): self
    {
        return new self(400, $message, previous: $previous);
    }

    public static function notFound(string $message = 'Not Found'): self
    {
        return new self(404, $message);
    }

    /**
     * @param list<string> $allowedMethods
     */
    public static function methodNotAllowed(array $allowedMethods): self
    {
        return new self(
            405,
            'Method Not Allowed',
            ['Allow' => implode(', ', $allowedMethods)],
            ['allowed' => $allowedMethods],
        );
    }

    public static function unsupportedMediaType(string $message = 'Unsupported Media Type'): self
    {
        return new self(415, $message);
    }

    /**
     * Chyby validace po jednotlivých polích, např. `['title' => 'Title is required']`.
     *
     * @param array<string, string> $errors
     */
    public static function validation(array $errors, string $message = 'Validation failed'): self
    {
        return new self(422, $message, details: ['fields' => $errors]);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
