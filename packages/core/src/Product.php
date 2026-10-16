<?php

declare(strict_types=1);

namespace Anvil\Core;

use Illuminate\Contracts\Config\Repository;

/**
 * Which Anvil product this install is, read from config/anvil.php.
 */
final class Product
{
    public function __construct(private readonly Repository $config) {}

    /**
     * The display name, for example "Anvil Keep".
     */
    public function name(): string
    {
        return (string) $this->config->get('anvil.name', 'Anvil');
    }

    /**
     * The short product key, for example "keep".
     */
    public function key(): string
    {
        return (string) $this->config->get('anvil.product', '');
    }
}
