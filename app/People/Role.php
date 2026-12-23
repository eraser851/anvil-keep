<?php

namespace App\People;

/**
 * What a person of the household may do (Keep 0.7, plan section B, H2).
 *
 *  - Owner: everything, the household's settings included. The account made at
 *    setup, exactly one, never stored in household_people.
 *  - Member: sees and changes everything but the household's settings and the
 *    sample household; opens the vault's files.
 *  - Viewer: sees everything but the vault's files (H5) and changes nothing.
 */
enum Role: string
{
    case Owner = 'owner';
    case Member = 'member';
    case Viewer = 'viewer';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Accounts, transactions, budgets, plans, taxes: anything that is the household's records. */
    public function mayChange(): bool
    {
        return $this !== self::Viewer;
    }

    /** Attachments and tax documents: opening, downloading and checking them. */
    public function mayOpenFiles(): bool
    {
        return $this !== self::Viewer;
    }

    /** The household's own settings in Keep: its people, and the sample household. */
    public function mayManageHousehold(): bool
    {
        return $this === self::Owner;
    }
}
