<?php

declare(strict_types=1);

namespace Mikro\Http;

use InvalidArgumentException;

/**
 * Společná práce s hlavičkami pro Request i Response.
 *
 * Názvy hlaviček jsou bez ohledu na velikost písmen (jako v HTTP), ale
 * zachovává se tvar, v jakém byly poprvé nastaveny. Všechny změny vracejí
 * novou instanci – zprávy jsou neměnné (immutable).
 */
trait MessageHeaders
{
    /** @var array<string, list<string>> klíčem je název malými písmeny */
    private array $headers = [];

    /** @var array<string, string> název malými písmeny => původní tvar */
    private array $headerNames = [];

    /**
     * @return array<string, list<string>>
     */
    public function getHeaders(): array
    {
        $result = [];
        foreach ($this->headers as $normalized => $values) {
            $result[$this->headerNames[$normalized]] = $values;
        }

        return $result;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /**
     * @return list<string>
     */
    public function getHeader(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    /**
     * @param string|list<string> $value
     */
    public function withHeader(string $name, string|array $value): static
    {
        $clone = clone $this;
        $clone->setHeader($name, $value);

        return $clone;
    }

    /**
     * @param string|list<string> $value
     */
    public function withAddedHeader(string $name, string|array $value): static
    {
        $normalized = strtolower($name);
        $existing = $this->headers[$normalized] ?? [];
        $clone = clone $this;
        $clone->setHeader($this->headerNames[$normalized] ?? $name, [...$existing, ...self::normalizeValues($value)]);

        return $clone;
    }

    public function withoutHeader(string $name): static
    {
        $normalized = strtolower($name);
        $clone = clone $this;
        unset($clone->headers[$normalized], $clone->headerNames[$normalized]);

        return $clone;
    }

    /**
     * @param string|list<string> $value
     */
    private function setHeader(string $name, string|array $value): void
    {
        // token podle RFC 9110
        if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid header name "%s"', $name));
        }
        $normalized = strtolower($name);
        $this->headers[$normalized] = self::normalizeValues($value);
        $this->headerNames[$normalized] = $name;
    }

    /**
     * @param string|list<string> $value
     * @return list<string>
     */
    private static function normalizeValues(string|array $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $result = [];
        foreach ($values as $v) {
            // CR/LF v hodnotě by umožnil podvrhnout další hlavičku (header injection)
            if (preg_match('/[\r\n\0]/', $v) === 1) {
                throw new InvalidArgumentException('Header value must not contain CR, LF or NUL');
            }
            $result[] = trim($v, " \t");
        }

        return $result;
    }
}
