<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Mikro\Http\HttpException;
use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Požadavky s tělem (POST, PUT, PATCH) musí posílat JSON, jinak 415.
 */
final class RequireJsonMiddleware implements MiddlewareInterface
{
    private const METHODS_WITH_BODY = ['POST', 'PUT', 'PATCH'];

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        if (in_array($request->getMethod(), self::METHODS_WITH_BODY, true) && !$request->isJson()) {
            throw HttpException::unsupportedMediaType('Content-Type must be application/json');
        }

        return $handler->handle($request);
    }
}
