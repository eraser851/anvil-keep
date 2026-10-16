<?php

declare(strict_types=1);

namespace Anvil\Platform;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * Resolves the folder where this install keeps its data, read from config/anvil.php.
 *
 * It only resolves a path. It does not create the folder or touch the disk.
 */
final class DataDirectory
{
    public function __construct(private readonly Repository $config) {}

    /**
     * The data folder, or a path inside it when $relative is given.
     */
    public function path(string $relative = ''): string
    {
        $base = $this->config->get('anvil.data_dir');

        if (! is_string($base) || trim($base) === '') {
            throw new RuntimeException('The anvil.data_dir setting is empty. Set ANVIL_DATA_DIR or remove it to use the default.');
        }

        $base = rtrim($base, '/\\');
        $relative = trim($relative, '/\\');

        return $relative === '' ? $base : $base.DIRECTORY_SEPARATOR.$relative;
    }
}
