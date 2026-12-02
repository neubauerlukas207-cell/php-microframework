<?php

declare(strict_types=1);

namespace Mikro\Container;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * DI kontejner s autowiringem přes reflection.
 *
 * - `get()` vrací sdílenou instanci; třídy, které nikdo neregistroval,
 *   vytvoří sám podle typů parametrů konstruktoru (autowiring).
 * - `singleton()` / `factory()` registrují vlastní továrnu, `bind()` mapuje
 *   rozhraní na implementaci, `set()` uloží hotovou hodnotu.
 * - `call()` zavolá funkci nebo metodu a parametry doplní podle jména
 *   (z předaného pole) nebo podle typu (z kontejneru).
 *
 * Cyklické závislosti se odhalí a nahlásí celým řetězem (A -> B -> A).
 */
final class Container
{
    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, Closure(self): mixed> */
    private array $factories = [];

    /** @var array<string, bool> */
    private array $shared = [];

    /** @var list<string> právě vytvářené služby (detekce cyklů) */
    private array $resolving = [];

    public function __construct()
    {
        $this->instances[self::class] = $this;
    }

    /**
     * Uloží hotovou hodnotu (objekt, konfiguraci…).
     */
    public function set(string $id, mixed $value): void
    {
        unset($this->factories[$id], $this->shared[$id]);
        $this->instances[$id] = $value;
    }

    /**
     * Sdílená služba; bez továrny se třída `$id` vytvoří autowiringem.
     *
     * @param (Closure(self): mixed)|null $factory
     */
    public function singleton(string $id, ?Closure $factory = null): void
    {
        $this->register($id, $factory ?? fn (self $c): object => $c->build($id), true);
    }

    /**
     * Továrna volaná při každém `get()` – pokaždé nová instance.
     *
     * @param Closure(self): mixed $factory
     */
    public function factory(string $id, Closure $factory): void
    {
        $this->register($id, $factory, false);
    }

    /**
     * Rozhraní (nebo abstraktní třída) → konkrétní třída.
     *
     * @param class-string $concrete
     */
    public function bind(string $abstract, string $concrete, bool $shared = true): void
    {
        if (!class_exists($concrete)) {
            throw new NotFoundException(sprintf('Cannot bind "%s" to missing class "%s"', $abstract, $concrete));
        }
        if ((class_exists($abstract) || interface_exists($abstract)) && !is_a($concrete, $abstract, true)) {
            throw new ContainerException(sprintf('"%s" does not implement "%s"', $concrete, $abstract));
        }
        $this->register($abstract, fn (self $c): mixed => $shared ? $c->get($concrete) : $c->make($concrete), $shared);
    }

    public function has(string $id): bool
    {
        if (array_key_exists($id, $this->instances) || isset($this->factories[$id])) {
            return true;
        }

        return class_exists($id) && (new ReflectionClass($id))->isInstantiable();
    }

    /**
     * @template T of object
     * @param string|class-string<T> $id
     * @return ($id is class-string<T> ? T : mixed)
     */
    public function get(string $id): mixed
    {
        $value = $this->resolve($id);
        if ((class_exists($id) || interface_exists($id)) && !$value instanceof $id) {
            throw new ContainerException(sprintf('Service "%s" resolved to %s', $id, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Vždy nová instance třídy. `$params` přepíší parametry konstruktoru podle jména.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $params
     * @return T
     */
    public function make(string $class, array $params = []): object
    {
        return $this->guard($class, fn (): object => $this->build($class, $params));
    }

    /**
     * Zavolá closure, `[objekt|třída, 'metoda']`, `'Třída::metoda'` nebo
     * invokovatelnou třídu. Parametry se hledají podle jména v `$params`,
     * pak podle typu (klíčem v `$params` může být i název třídy), pak
     * v kontejneru, nakonec se použije výchozí hodnota nebo null.
     *
     * @param Closure|array{0: object|string, 1: string}|string $target
     * @param array<string, mixed> $params
     */
    public function call(Closure|array|string $target, array $params = []): mixed
    {
        if ($target instanceof Closure) {
            $function = new ReflectionFunction($target);

            return $function->invokeArgs($this->resolveParameters($function, $params, 'closure'));
        }

        if (is_string($target)) {
            $parts = explode('::', $target, 2);
            $target = [$parts[0], $parts[1] ?? '__invoke'];
        }
        [$classOrObject, $method] = $target;
        $label = (is_object($classOrObject) ? $classOrObject::class : $classOrObject) . '::' . $method;

        if (!method_exists($classOrObject, $method)) {
            throw new ContainerException(sprintf('Handler %s does not exist', $label));
        }
        $reflection = new ReflectionMethod($classOrObject, $method);
        if (!$reflection->isPublic()) {
            throw new ContainerException(sprintf('Handler %s is not public', $label));
        }

        $instance = null;
        if (!$reflection->isStatic()) {
            $instance = is_object($classOrObject) ? $classOrObject : $this->get($classOrObject);
            if (!is_object($instance)) {
                throw new ContainerException(sprintf('Handler %s: service is not an object', $label));
            }
        }

        return $reflection->invokeArgs($instance, $this->resolveParameters($reflection, $params, $label));
    }

    /**
     * @param Closure(self): mixed $factory
     */
    private function register(string $id, Closure $factory, bool $shared): void
    {
        unset($this->instances[$id]);
        $this->factories[$id] = $factory;
        $this->shared[$id] = $shared;
    }

    private function resolve(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (isset($this->factories[$id])) {
            $factory = $this->factories[$id];
            $value = $this->guard($id, fn (): mixed => $factory($this));
            if ($this->shared[$id]) {
                $this->instances[$id] = $value;
            }

            return $value;
        }

        if (class_exists($id)) {
            $object = $this->guard($id, fn (): object => $this->build($id));
            $this->instances[$id] = $object;

            return $object;
        }

        if (interface_exists($id)) {
            throw new NotFoundException(sprintf('Interface "%s" has no binding – register it with bind()', $id));
        }

        throw new NotFoundException(sprintf('Service "%s" not found', $id));
    }

    /**
     * @template R
     * @param Closure(): R $create
     * @return R
     */
    private function guard(string $id, Closure $create): mixed
    {
        if (in_array($id, $this->resolving, true)) {
            throw new ContainerException(sprintf('Circular dependency: %s', implode(' -> ', [...$this->resolving, $id])));
        }
        $this->resolving[] = $id;
        try {
            return $create();
        } finally {
            array_pop($this->resolving);
        }
    }

    /**
     * @template T of object
     * @param class-string<T>|string $class
     * @param array<string, mixed> $params
     * @return ($class is class-string<T> ? T : object)
     */
    private function build(string $class, array $params = []): object
    {
        if (!class_exists($class)) {
            throw new NotFoundException(sprintf('Class "%s" does not exist', $class));
        }
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new ContainerException(sprintf('Class "%s" is not instantiable', $class));
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        return $reflection->newInstanceArgs($this->resolveParameters($constructor, $params, $class));
    }

    /**
     * @param array<string, mixed> $params
     * @return list<mixed>
     */
    private function resolveParameters(ReflectionFunctionAbstract $function, array $params, string $context): array
    {
        $args = [];
        foreach ($function->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (array_key_exists($name, $params)) {
                $args[] = $this->coerce($params[$name], $parameter, $context);
                continue;
            }

            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();
                if (array_key_exists($typeName, $params)) {
                    $args[] = $params[$typeName];
                    continue;
                }
                if ($this->has($typeName) || !$this->isOptional($parameter)) {
                    try {
                        $args[] = $this->get($typeName);
                        continue;
                    } catch (NotFoundException $e) {
                        throw new NotFoundException(
                            sprintf('Cannot resolve parameter $%s of %s: %s', $name, $context, $e->getMessage()),
                            0,
                            $e,
                        );
                    }
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[] = $parameter->getDefaultValue();
                continue;
            }
            if ($parameter->allowsNull()) {
                $args[] = null;
                continue;
            }
            if ($parameter->isVariadic()) {
                break;
            }

            throw new ContainerException(sprintf('Cannot resolve parameter $%s of %s', $name, $context));
        }

        return $args;
    }

    private function isOptional(ReflectionParameter $parameter): bool
    {
        return $parameter->isDefaultValueAvailable() || $parameter->allowsNull();
    }

    /**
     * Řetězce (např. parametry z URL) převede na skalární typ parametru.
     */
    private function coerce(mixed $value, ReflectionParameter $parameter, string $context): mixed
    {
        $type = $parameter->getType();
        if (!is_string($value) || !$type instanceof ReflectionNamedType) {
            return $value;
        }

        $converted = match ($type->getName()) {
            'int' => preg_match('/^-?\d+$/', $value) === 1 ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null,
            'float' => is_numeric($value) ? (float) $value : null,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
            default => $value,
        };

        if ($converted === null) {
            throw new ParameterCoercionException(sprintf(
                'Parameter $%s of %s expects %s, got "%s"',
                $parameter->getName(),
                $context,
                $type->getName(),
                $value,
            ));
        }

        return $converted;
    }
}
