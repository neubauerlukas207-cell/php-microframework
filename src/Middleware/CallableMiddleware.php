<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Closure;
use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Middleware zapsaný jako closure `fn (Request $r, RequestHandlerInterface $next): Response`.
 */
final class CallableMiddleware implements MiddlewareInterface
{
    /**
     * @param Closure(Request, RequestHandlerInterface): Response $middleware
     */
    public function __construct(private readonly Closure $middleware)
    {
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        return ($this->middleware)($request, $handler);
    }
}
