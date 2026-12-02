<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use JsonException;
use Mikro\Http\HttpException;
use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Rozparsuje JSON tělo do `Request::getParsedBody()` jako asociativní pole.
 * Neplatný JSON nebo skalár místo objektu/pole → 400 Bad Request.
 */
final class JsonBodyParserMiddleware implements MiddlewareInterface
{
    /**
     * @param positive-int $maxDepth maximální zanoření JSON struktury
     */
    public function __construct(private readonly int $maxDepth = 64)
    {
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        if (!$request->isJson() || trim($request->getBody()) === '') {
            return $handler->handle($request);
        }

        try {
            $data = json_decode($request->getBody(), true, $this->maxDepth, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw HttpException::badRequest('Invalid JSON body: ' . $e->getMessage(), $e);
        }

        if (!is_array($data)) {
            throw HttpException::badRequest('JSON body must be an object or an array');
        }

        return $handler->handle($request->withParsedBody($data));
    }
}
