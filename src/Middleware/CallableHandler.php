<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Closure;
use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Obalí closure `fn (Request): Response` do RequestHandlerInterface.
 */
final class CallableHandler implements RequestHandlerInterface
{
    /**
     * @param Closure(Request): Response $handler
     */
    public function __construct(private readonly Closure $handler)
    {
    }

    public function handle(Request $request): Response
    {
        return ($this->handler)($request);
    }
}
