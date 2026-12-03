<?php

declare(strict_types=1);

namespace CoreCommerce\Core\ORM;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Database\ColumnValidator;
use CoreCommerce\Core\TransactionManager;
use PDO;

abstract class Model
{
    protected static string $table;
    protected static string $primaryKey = 'id';
    protected array $attributes = [];
    protected bool $exists = false;

    public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    public static function getTable(): string
    {
        return static::$table;
    }

    public static function getPrimaryKey(): string
    {
        return static::$primaryKey;
    }

    public function fill(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function getAttribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function __get(string $name): mixed
    {
        return $this->getAttribute($name);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    public function __isset(string $name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    public static function hydrate(array $data): static
    {
        $model = new static($data);
        $model->exists = true;
        return $model;
    }

    public static function find(int $id): ?self
    {
        $table = static::getTable();
        $primaryKey = ColumnValidator::quoteIdentifier(static::getPrimaryKey());
        $fullTable = Connection::getQuotedTableName($table);

        $stmt = Connection::getInstance()->prepare(
            "SELECT * FROM {$fullTable} WHERE {$primaryKey} = :id LIMIT 1"
        );
        $stmt->execute(['id' => $id]);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($data === false) {
            return null;
        }

        $model = new static($data);
        $model->exists = true;
        return $model;
    }

    public static function all(): array
    {
        $table = static::getTable();
        $fullTable = Connection::getQuotedTableName($table);

        $stmt = Connection::getInstance()->query("SELECT * FROM {$fullTable}");
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $models = [];
        foreach ($results as $data) {
            $model = new static($data);
            $model->exists = true;
            $models[] = $model;
        }

        return $models;
    }

    public static function where(string $column, string $operator, mixed $value = null): QueryBuilder
    {
        $query = new QueryBuilder(static::class);

        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        return $query->where($column, $operator, $value);
    }

    public static function whereIn(string $column, array $values): QueryBuilder
    {
        return (new QueryBuilder(static::class))->whereIn($column, $values);
    }

    public static function create(array $attributes): self
    {
        $model = new static($attributes);
        $model->save();
        return $model;
    }

    public function save(): bool
    {
        if ($this->exists) {
            return $this->update();
        }

        return $this->insert();
    }

    protected function insert(): bool
    {
        $table = static::getTable();
        $fullTable = Connection::getQuotedTableName($table);
        $primaryKey = static::getPrimaryKey();

        $attributes = $this->getAttributes();
        if (empty($attributes)) {
            return false;
        }

        $columns = array_keys($attributes);
        $placeholders = array_fill(0, count($columns), '?');
        $values = array_values($attributes);

        $quotedColumns = array_map(
            fn ($column) => ColumnValidator::assertColumn($table, (string)$column),
            $columns
        );
        $columnList = implode(', ', $quotedColumns);
        $placeholderList = implode(', ', $placeholders);

        $sql = "INSERT INTO {$fullTable} ({$columnList}) VALUES ({$placeholderList})";

        try {
            $stmt = Connection::getInstance()->prepare($sql);
            $stmt->execute($values);

            $this->setAttribute($primaryKey, (int)Connection::getInstance()->lastInsertId());
            $this->exists = true;

            return true;
        } catch (\PDOException $e) {
            throw new \RuntimeException('Failed to insert record: ' . $e->getMessage(), 0, $e);
        }
    }

    protected function update(): bool
    {
        $table = static::getTable();
        $fullTable = Connection::getQuotedTableName($table);
        $primaryKey = static::getPrimaryKey();

        $attributes = $this->getAttributes();
        if (!isset($attributes[$primaryKey])) {
            throw new \RuntimeException('Primary key not set for update');
        }

        $id = $attributes[$primaryKey];
        unset($attributes[$primaryKey]);

        if (empty($attributes)) {
            return true;
        }

        $setParts = [];
        $values = [];

        foreach ($attributes as $column => $value) {
            // Timestamps are maintained by the database (DEFAULT / ON UPDATE CURRENT_TIMESTAMP).
            // A hydrated model carries the old values, writing them back would freeze updated_at.
            if ($column === 'created_at' || $column === 'updated_at') {
                continue;
            }

            $setParts[] = ColumnValidator::assertColumn($table, (string)$column) . ' = ?';
            $values[] = $value;
        }

        if ($setParts === []) {
            return true;
        }

        $values[] = $id;
        $setClause = implode(', ', $setParts);
        $quotedPrimaryKey = ColumnValidator::assertColumn($table, $primaryKey);

        $sql = "UPDATE {$fullTable} SET {$setClause} WHERE {$quotedPrimaryKey} = ?";

        try {
            $stmt = Connection::getInstance()->prepare($sql);
            $stmt->execute($values);

            return $stmt->rowCount() > 0;
        } catch (\PDOException $e) {
            throw new \RuntimeException('Failed to update record: ' . $e->getMessage(), 0, $e);
        }
    }

    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $table = static::getTable();
        $fullTable = Connection::getQuotedTableName($table);
        $primaryKey = static::getPrimaryKey();
        $id = $this->getAttribute($primaryKey);

        if ($id === null) {
            throw new \RuntimeException('Primary key not set for delete');
        }

        $quotedPrimaryKey = ColumnValidator::quoteIdentifier($primaryKey);
        $sql = "DELETE FROM {$fullTable} WHERE {$quotedPrimaryKey} = ?";

        try {
            $stmt = Connection::getInstance()->prepare($sql);
            $stmt->execute([$id]);

            $this->exists = false;
            return $stmt->rowCount() > 0;
        } catch (\PDOException $e) {
            throw new \RuntimeException('Failed to delete record: ' . $e->getMessage(), 0, $e);
        }
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    public function toArray(): array
    {
        return $this->attributes;
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray());
    }
}
