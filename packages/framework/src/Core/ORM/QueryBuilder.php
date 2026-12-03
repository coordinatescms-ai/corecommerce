<?php

declare(strict_types=1);

namespace CoreCommerce\Core\ORM;

use CoreCommerce\Core\Database\ColumnValidator;
use CoreCommerce\Core\Database\Connection;
use PDO;

class QueryBuilder
{
    private string $modelClass;
    private array $wheres = [];
    private array $orders = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private array $bindings = [];

    public function __construct(string $modelClass)
    {
        $this->modelClass = $modelClass;
    }

    private function column(string $column): string
    {
        return ColumnValidator::assertColumn($this->modelClass::getTable(), $column);
    }

    public function where(string $column, string $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type' => 'basic',
            'column' => $this->column($column),
            'operator' => ColumnValidator::assertOperator($operator),
            'value' => $value,
            'boolean' => 'and',
        ];

        $this->bindings[] = $value;

        return $this;
    }

    public function orWhere(string $column, string $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type' => 'basic',
            'column' => $this->column($column),
            'operator' => ColumnValidator::assertOperator($operator),
            'value' => $value,
            'boolean' => 'or',
        ];

        $this->bindings[] = $value;

        return $this;
    }

    public function whereIn(string $column, array $values): self
    {
        $values = array_values($values);

        $this->wheres[] = [
            'type' => 'in',
            'column' => $this->column($column),
            'values' => $values,
            'boolean' => 'and',
        ];

        $this->bindings = array_merge($this->bindings, $values);

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);
        if (!in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'asc';
        }

        $this->orders[] = [
            'column' => $this->column($column),
            'direction' => $direction,
        ];

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    public function get(): array
    {
        $sql = $this->buildQuery();
        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute($this->bindings);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $models = [];
        foreach ($results as $data) {
            $models[] = $this->modelClass::hydrate($data);
        }

        return $models;
    }

    public function first(): ?Model
    {
        $this->limit(1);
        $results = $this->get();

        return $results[0] ?? null;
    }

    public function count(): int
    {
        $table = $this->modelClass::getTable();
        $fullTable = Connection::getQuotedTableName($table);

        $sql = "SELECT COUNT(*) as count FROM {$fullTable}";

        if (!empty($this->wheres)) {
            $sql .= ' ' . $this->buildWhereClause();
        }

        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute($this->bindings);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int)($result['count'] ?? 0);
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    public function update(array $attributes): int
    {
        $table = $this->modelClass::getTable();
        $fullTable = Connection::getQuotedTableName($table);

        if (empty($attributes)) {
            return 0;
        }

        $setParts = [];
        $values = [];

        foreach ($attributes as $column => $value) {
            $setParts[] = $this->column((string)$column) . ' = ?';
            $values[] = $value;
        }

        $values = array_merge($values, $this->bindings);
        $setClause = implode(', ', $setParts);

        $sql = "UPDATE {$fullTable} SET {$setClause}";

        if (!empty($this->wheres)) {
            $sql .= ' ' . $this->buildWhereClause();
        }

        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute($values);

        return $stmt->rowCount();
    }

    public function delete(): int
    {
        $table = $this->modelClass::getTable();
        $fullTable = Connection::getQuotedTableName($table);

        $sql = "DELETE FROM {$fullTable}";

        if (!empty($this->wheres)) {
            $sql .= ' ' . $this->buildWhereClause();
        }

        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute($this->bindings);

        return $stmt->rowCount();
    }

    private function buildQuery(): string
    {
        $table = $this->modelClass::getTable();
        $fullTable = Connection::getQuotedTableName($table);

        $sql = "SELECT * FROM {$fullTable}";

        if (!empty($this->wheres)) {
            $sql .= ' ' . $this->buildWhereClause();
        }

        if (!empty($this->orders)) {
            $sql .= ' ' . $this->buildOrderByClause();
        }

        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }

        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }

        return $sql;
    }

    private function buildWhereClause(): string
    {
        $clauses = [];

        foreach ($this->wheres as $index => $where) {
            if ($where['type'] === 'basic') {
                $condition = "{$where['column']} {$where['operator']} ?";
            } elseif ($where['type'] === 'in') {
                if (empty($where['values'])) {
                    $condition = '0 = 1';
                } else {
                    $placeholders = implode(', ', array_fill(0, count($where['values']), '?'));
                    $condition = "{$where['column']} IN ({$placeholders})";
                }
            } else {
                continue;
            }

            $clauses[] = $index === 0
                ? $condition
                : ($where['boolean'] === 'or' ? 'OR ' : 'AND ') . $condition;
        }

        return 'WHERE ' . implode(' ', $clauses);
    }

    private function buildOrderByClause(): string
    {
        $orders = [];
        foreach ($this->orders as $order) {
            $orders[] = "{$order['column']} {$order['direction']}";
        }

        return 'ORDER BY ' . implode(', ', $orders);
    }
}
