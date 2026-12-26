<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

/**
 * Typed reading of a database row. Some drivers return integers as strings.
 *
 * @internal
 */
final readonly class Row
{
    /**
     * @var array<array-key, mixed>
     */
    private array $values;

    /**
     * Wraps a row of the query builder.
     */
    public function __construct(object $row)
    {
        $this->values = get_object_vars($row);
    }

    /**
     * Reads a text column.
     */
    public function text(string $column): string
    {
        $value = $this->values[$column] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException("Column {$column} is not text.");
        }

        return $value;
    }

    /**
     * Reads an integer column.
     */
    public function int(string $column): int
    {
        return $this->intOrNull($column) ?? throw new \UnexpectedValueException("Column {$column} is null.");
    }

    /**
     * Reads an integer column that may be null.
     */
    public function intOrNull(string $column): ?int
    {
        $value = $this->values[$column] ?? null;
        if (null === $value) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);

        return false === $number ? throw new \UnexpectedValueException("Column {$column} is not an integer.") : $number;
    }

    /**
     * Reads a column with seconds since 1970.
     */
    public function time(string $column): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->int($column))->setTimezone(new \DateTimeZone('UTC'));
    }
}
