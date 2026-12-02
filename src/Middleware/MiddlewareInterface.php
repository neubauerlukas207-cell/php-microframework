<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Middleware ve stylu PSR-15: může upravit požadavek, předat ho dál
 * (`$handler->handle()`), upravit odpověď, nebo vrátit odpověď hned.
 */
interface MiddlewareInterface
{
    public function process(Request $request, RequestHandlerInterface $handler): Response;
}
