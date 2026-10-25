<?php

namespace App\Imports\Ofx;

/**
 * One element of an OFX file: an aggregate (a group of elements, such as
 * STMTTRN) or a leaf with a value (such as TRNAMT).
 */
final class OfxNode
{
    /** @var list<OfxNode> */
    public array $children = [];

    public function __construct(
        public readonly string $name,
        public ?string $value = null,
    ) {}

    /** The first child with this name, or null. */
    public function child(string $name): ?self
    {
        foreach ($this->children as $child) {
            if ($child->name === $name) {
                return $child;
            }
        }

        return null;
    }

    /** The value of the first child with this name (or of a path such as "LEDGERBAL/BALAMT"), trimmed; null when absent or empty. */
    public function get(string $path): ?string
    {
        $node = $this;

        foreach (explode('/', $path) as $name) {
            $node = $node->child($name);

            if ($node === null) {
                return null;
            }
        }

        $value = trim((string) $node->value);

        return $value === '' ? null : $value;
    }

    /**
     * Every element with this name anywhere below this one, in file order.
     *
     * @return list<OfxNode>
     */
    public function findAll(string $name): array
    {
        $found = [];

        foreach ($this->children as $child) {
            if ($child->name === $name) {
                $found[] = $child;
            }

            array_push($found, ...$child->findAll($name));
        }

        return $found;
    }

    /** "NAME=value; NAME=value" for the leaves of this element: what the file says. */
    public function describe(): string
    {
        $parts = [];

        foreach ($this->children as $child) {
            if ($child->children === []) {
                $parts[] = $child->name.'='.trim((string) $child->value);
            } else {
                $parts[] = $child->name.'('.$child->describe().')';
            }
        }

        return implode('; ', $parts);
    }
}
