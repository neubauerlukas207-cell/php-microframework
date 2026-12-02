<?php

declare(strict_types=1);

namespace Mikro\Routing;

use Closure;
use InvalidArgumentException;
use LogicException;
use Mikro\Middleware\MiddlewareInterface;

/**
 * Jedna routa: metody, vzor cesty, handler a vlastní middlewary.
 *
 * Vzor může obsahovat parametry `{id}` (výchozí omezení `[^/]+`) nebo
 * s vlastním regulárním výrazem `{id:\d+}`, `{year:\d{4}}`, `{slug:[a-z0-9-]+}`.
 * Vzor se při vytvoření přeloží na jeden regulární výraz.
 *
 * @phpstan-type Handler Closure|array{0: object|string, 1: string}|string
 * @phpstan-type Middleware MiddlewareInterface|Closure|string
 */
final class Route
{
    private const DEFAULT_CONSTRAINT = '[^/]+';

    /** parametr: {název} nebo {název:regex}, regex smí obsahovat jednu úroveň závorek {} */
    private const PARAM_PATTERN = '~\{([A-Za-z_][A-Za-z0-9_]*)(?::((?:[^{}]++|\{[^{}]*\})+))?\}~';

    private ?string $name = null;

    /** @var list<Middleware> */
    private array $middleware = [];

    private readonly string $regex;

    /** @var array<string, string> název parametru => omezení */
    private readonly array $constraints;

    /** @var list<string> */
    private readonly array $methods;

    private readonly string $pattern;

    /**
     * @param list<string> $methods
     * @param Handler $handler
     */
    public function __construct(
        array $methods,
        string $pattern,
        private readonly Closure|array|string $handler,
    ) {
        if ($methods === []) {
            throw new InvalidArgumentException('Route needs at least one HTTP method');
        }
        $this->methods = array_values(array_unique(array_map(strtoupper(...), $methods)));
        $this->pattern = self::normalizePattern($pattern);
        [$this->regex, $this->constraints] = self::compile($this->pattern);
    }

    /**
     * @return list<string>
     */
    public function getMethods(): array
    {
        return $this->methods;
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    /**
     * @return Handler
     */
    public function getHandler(): Closure|array|string
    {
        return $this->handler;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function name(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @return list<Middleware>
     */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    /**
     * @param Middleware ...$middleware
     */
    public function middleware(MiddlewareInterface|Closure|string ...$middleware): self
    {
        $this->middleware = [...$this->middleware, ...array_values($middleware)];

        return $this;
    }

    /**
     * Middlewary skupiny se přidávají před vlastní middlewary routy.
     *
     * @param list<Middleware> $middleware
     *
     * @internal používá Router při registraci ve skupině
     */
    public function prependMiddleware(array $middleware): self
    {
        $this->middleware = [...$middleware, ...$this->middleware];

        return $this;
    }

    public function allowsMethod(string $method): bool
    {
        return in_array(strtoupper($method), $this->methods, true);
    }

    /**
     * Odpovídá cesta vzoru? Vrací dekódované parametry, nebo null.
     *
     * @return array<string, string>|null
     */
    public function match(string $path): ?array
    {
        if (preg_match($this->regex, $path, $matches) !== 1) {
            return null;
        }
        $params = [];
        foreach (array_keys($this->constraints) as $name) {
            $params[$name] = rawurldecode($matches[$name]);
        }

        return $params;
    }

    /**
     * Sestaví URL z parametrů; hodnoty musí splňovat omezení.
     *
     * @param array<string, string|int> $params
     */
    public function generate(array $params = []): string
    {
        $missing = array_diff(array_keys($this->constraints), array_keys($params));
        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf('Missing route parameter(s): %s', implode(', ', $missing)));
        }

        return (string) preg_replace_callback(
            self::PARAM_PATTERN,
            function (array $m) use ($params): string {
                $name = $m[1];
                $value = (string) $params[$name];
                // omezení platí pro cestu tak, jak ji uvidí router – tedy zakódovanou
                $encoded = rawurlencode($value);
                if (preg_match('~^(?:' . $this->constraints[$name] . ')$~u', $encoded) !== 1) {
                    throw new InvalidArgumentException(sprintf(
                        'Parameter "%s" with value "%s" does not match constraint "%s"',
                        $name,
                        $value,
                        $this->constraints[$name],
                    ));
                }

                return $encoded;
            },
            $this->pattern,
        );
    }

    private static function normalizePattern(string $pattern): string
    {
        $pattern = '/' . trim($pattern, '/');

        return $pattern === '/' ? '/' : $pattern;
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function compile(string $pattern): array
    {
        preg_match_all(self::PARAM_PATTERN, $pattern, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $regex = '';
        $constraints = [];
        $offset = 0;
        foreach ($found as $match) {
            [$whole, $start] = $match[0];
            $name = $match[1][0];
            $constraint = isset($match[2]) ? $match[2][0] : self::DEFAULT_CONSTRAINT;

            if (isset($constraints[$name])) {
                throw new LogicException(sprintf('Duplicate parameter "%s" in route "%s"', $name, $pattern));
            }
            if (!self::isValidRegex('~^(?:' . $constraint . ')$~u')) {
                throw new LogicException(sprintf('Invalid constraint "%s" for parameter "%s"', $constraint, $name));
            }

            $regex .= self::quoteStatic(substr($pattern, $offset, $start - $offset), $pattern);
            $regex .= '(?P<' . $name . '>' . $constraint . ')';
            $constraints[$name] = $constraint;
            $offset = $start + strlen($whole);
        }
        $regex .= self::quoteStatic(substr($pattern, $offset), $pattern);

        return ['~^' . $regex . '$~u', $constraints];
    }

    /**
     * Pevná část vzoru jako regex; zbylé závorky znamenají špatně zapsaný parametr.
     */
    private static function quoteStatic(string $part, string $pattern): string
    {
        if (str_contains($part, '{') || str_contains($part, '}')) {
            throw new LogicException(sprintf('Malformed parameter in route "%s"', $pattern));
        }

        return preg_quote($part, '~');
    }

    private static function isValidRegex(string $regex): bool
    {
        // neplatný regex vyvolá warning – tady je to očekávaný stav, ne chyba
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}
