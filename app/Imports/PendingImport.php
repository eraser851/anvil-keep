<?php

namespace App\Imports;

use Closure;

/**
 * A statement file waiting between the steps of the import flow (see
 * PendingImports): its name, the choices made so far, and its bytes, read
 * when they are needed.
 */
final class PendingImport
{
    private ?string $bytes = null;

    /**
     * @param  array<string, mixed>  $choices  account_id, columns, remember_columns, accounts, remember_ids, new_accounts
     * @param  Closure(): string  $read
     */
    public function __construct(
        public readonly string $token,
        public readonly string $fileName,
        public readonly array $choices,
        private readonly Closure $read,
    ) {}

    public function bytes(): string
    {
        return $this->bytes ??= ($this->read)();
    }
}
