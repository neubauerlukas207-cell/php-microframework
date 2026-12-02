<?php

declare(strict_types=1);

namespace Mikro\Container;

/**
 * Služba není registrovaná a nejde ani vytvořit autowiringem.
 */
final class NotFoundException extends ContainerException
{
}
