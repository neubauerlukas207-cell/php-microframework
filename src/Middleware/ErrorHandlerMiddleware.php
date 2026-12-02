<?php

declare(strict_types=1);

namespace Mikro\Middleware;

use Closure;
use Mikro\Http\HttpException;
use Mikro\Http\Request;
use Mikro\Http\Response;
use Throwable;

/**
 * Zachytí každou výjimku a vrátí ji jako JSON:
 *
 *     {"error": {"status": 404, "message": "Not Found"}}
 *
 * HttpException určuje status, zprávu, hlavičky a detaily. Ostatní výjimky
 * jsou 500 a jejich zpráva se klientovi ukáže jen v ladicím režimu – v
 * produkci by mohla prozradit interní informace.
 */
final class ErrorHandlerMiddleware implements MiddlewareInterface
{
    /**
     * @param (Closure(Throwable): void)|null $reporter volá se pro chyby 5xx (logování)
     */
    public function __construct(
        private readonly bool $debug = false,
        private readonly ?Closure $reporter = null,
    ) {
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        try {
            return $handler->handle($request);
        } catch (Throwable $e) {
            return $this->render($e);
        }
    }

    public function render(Throwable $e): Response
    {
        $status = $e instanceof HttpException ? $e->getStatusCode() : 500;
        if ($status < 400 || $status > 599) {
            $status = 500; // chybová odpověď musí mít chybový status
        }
        if ($status >= 500 && $this->reporter !== null) {
            ($this->reporter)($e);
        }

        $error = ['status' => $status];
        if ($e instanceof HttpException) {
            $error['message'] = $e->getMessage() !== '' ? $e->getMessage() : self::defaultMessage($status);
            if ($e->getDetails() !== []) {
                $error['details'] = $e->getDetails();
            }
        } else {
            $error['message'] = $this->debug ? $e->getMessage() : 'Internal Server Error';
        }

        if ($this->debug) {
            $error['debug'] = [
                'exception' => $e::class,
                'file' => $e->getFile() . ':' . $e->getLine(),
                'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 15),
            ];
        }

        $response = Response::json(['error' => $error], $status);
        if ($e instanceof HttpException) {
            foreach ($e->getHeaders() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }

    private static function defaultMessage(int $status): string
    {
        $phrase = (new Response($status))->getReasonPhrase();

        return $phrase !== '' ? $phrase : 'Error';
    }
}
