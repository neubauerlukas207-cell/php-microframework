<?php

declare(strict_types=1);

namespace Mikro\Container;

/**
 * Řetězcovou hodnotu (typicky parametr z URL) nejde převést na typ parametru,
 * např. `"abc"` pro `int $id`.
 */
final class ParameterCoercionException extends ContainerException
{
}
