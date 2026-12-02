<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Mikro\Http\Request;
use Mikro\Http\Response;

/**
 * Řetěz middlewarů kolem koncového handleru („cibule“).
 *
 * První middleware v seznamu je nejvíc venku: požadavek vidí jako první
 * a odpověď jako poslední.
 */
final class Pipeline implements RequestHandlerInterface
{
    /**
     * @param list<MiddlewareInterface> $middleware
     */
    public function __construct(
        private readonly RequestHandlerInterface $handler,
        private readonly array $middleware = [],
    ) {
    }

    /**
     * Nová pipeline s middlewarem přidaným na konec (nejblíž handleru).
     */
    public function pipe(MiddlewareInterface $middleware): self
    {
        return new self($this->handler, [...$this->middleware, $middleware]);
    }

    public function handle(Request $request): Response
    {
        return $this->dispatch(0, $request);
    }

    private function dispatch(int $index, Request $request): Response
    {
        if (!isset($this->middleware[$index])) {
            return $this->handler->handle($request);
        }

        $next = new CallableHandler(fn (Request $r): Response => $this->dispatch($index + 1, $r));

        return $this->middleware[$index]->process($request, $next);
    }
}
