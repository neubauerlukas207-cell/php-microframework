<?php

declare(strict_types=1);

namespace Mikro\Http;

/**
 * Odešle odpověď klientovi přes SAPI (`header()` + `echo`).
 */
final class ResponseEmitter
{
    public function emit(Response $response): void
    {
        if (!headers_sent()) {
            http_response_code($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                foreach ($values as $value) {
                    header(sprintf('%s: %s', $name, $value), false);
                }
            }
        }

        echo $response->getBody();
    }
}
