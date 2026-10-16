<?php

declare(strict_types=1);

namespace Anvil\Ui;

use Illuminate\Contracts\Config\Repository;

/**
 * The theme keys the product offers, read from config/anvil.php.
 */
final class Palettes
{
    public function __construct(private readonly Repository $config) {}

    /**
     * Every theme key, in display order.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_values(array_map(
            strval(...),
            (array) $this->config->get('anvil.palettes', []),
        ));
    }

    /**
     * The theme a new install opens in.
     */
    public function default(): string
    {
        return (string) $this->config->get('anvil.palette', '');
    }

    public function has(string $key): bool
    {
        return in_array($key, $this->keys(), true);
    }
}
