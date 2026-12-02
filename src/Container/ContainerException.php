<?php

declare(strict_types=1);

namespace Mikro\Container;

use RuntimeException;

/**
 * Službu se nepodařilo vytvořit (nevyřešitelný parametr, cyklická závislost…).
 */
class ContainerException extends RuntimeException
{
}
