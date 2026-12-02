<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Cokoli, co z požadavku udělá odpověď (PSR-15 styl).
 */
interface RequestHandlerInterface
{
    public function handle(Request $request): Response;
}
