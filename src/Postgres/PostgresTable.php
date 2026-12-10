<?php

declare(strict_types=1);

namespace Kaly\Db\Postgres;

use InvalidArgumentException;
use Kaly\Db\Parameter;
use Kaly\Db\SqlFragment;
use Kaly\Db\Table;
use LogicException;
use PDO;
use RuntimeException;

/**
 * PostgreSQL-specific operations plus the common table contract.
 * @template T
 * @extends Table<T>
 */
final readonly class PostgresTable extends Table
{
    /**
     * Atomically insert a row or return the existing row conflicting on `$key`.
     * PostgreSQL 19 or newer only: the key must exactly match a usable non-partial unique index or constraint,
     * must be non-empty and cannot contain null. Initialization values cannot overwrite
     * key columns. An existing row is never updated; a missing matching unique index or an
     * unsupported server fails explicitly. PostgreSQL only guarantees the alternative select
     * when no independent error occurs: a simultaneous conflict on another unique constraint
     * may fail instead of returning the row selected by the target key.
     * No hidden transaction or retry is used. The insertion is genuinely attempted:
     * sequences may advance and BEFORE INSERT triggers may run even for an existing row.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @return T
     */
    public function getOrCreate(array $key, array $values = []): mixed
    {
        $crud = $this->db->crudSql();
        if ($crud->driver() !== 'pgsql' || !$this->supportsGetOrCreate()) {
            throw new LogicException('getOrCreate requires PostgreSQL 19 or newer');
        }

        $query = $crud->getOrCreate($this->name, $this->encodeKey($key), $values);
        $raw = $this->db->fetchOne($query->sql, $query->params);
        if ($raw === null) {
            throw new RuntimeException('getOrCreate did not return a row');
        }
        if ($this->map === null) {
            /** @var T $row */
            $row = $raw;
            return $row;
        }
        $map = $this->map;
        return $map($raw);
    }

    /**
     * @param non-empty-array<string,mixed> $key
     * @return non-empty-array<string,Parameter>
     */
    private function encodeKey(array $key): array
    {
        $parameters = [];
        foreach ($key as $column => $value) {
            if ($value instanceof SqlFragment) {
                throw new InvalidArgumentException('Get-or-create keys accept values only, not SQL expressions');
            }
            $parameter = $this->db->encodeParameter($value);
            if ($parameter->value === null) {
                throw new InvalidArgumentException('Get-or-create keys cannot contain null');
            }
            $parameters[$column] = $parameter;
        }
        return $parameters;
    }

    private function supportsGetOrCreate(): bool
    {
        $version = $this->db->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!is_string($version) && !is_int($version) && !is_float($version)) {
            return false;
        }
        $matches = [];
        if (preg_match('/\A(\d+)/', (string) $version, $matches) !== 1) {
            return false;
        }
        return (int) $matches[1] >= 19;
    }
}
