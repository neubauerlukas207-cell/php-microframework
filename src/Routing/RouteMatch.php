<?php

declare(strict_types=1);

namespace Mikro\Routing;

/**
 * Výsledek úspěšného hledání routy.
 */
final readonly class RouteMatch
{
    /**
     * @param array<string, string> $params dekódované parametry z cesty
     */
    public function __construct(
        public Route $route,
        public array $params,
    ) {
    }
}
