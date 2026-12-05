# ORM and transactions

CoreCommerce ships a small ORM in the framework (`CoreCommerce\Core\ORM`). It is built on PDO, always uses bound parameters, and checks every column name before it reaches SQL.

Controllers do not contain SQL. Queries live in models and services.

## Models

A model is a class with a table name and a primary key:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class Brand extends Model
{
    protected static string $table = 'brands';
    protected static string $primaryKey = 'id';
}
```

Static methods:

| Method | Result |
|---|---|
| `Brand::find(int $id)` | A model or `null` |
| `Brand::all()` | Array of models |
| `Brand::where($column, $operator, $value)` | A `QueryBuilder` |
| `Brand::whereIn($column, array $values)` | A `QueryBuilder` |
| `Brand::create(array $attributes)` | Inserts and returns the model |

Instance methods: `save()`, `delete()`, `exists()`, `fill()`, `getAttribute()`, `setAttribute()`, `getAttributes()`, `toArray()`, `toJson()`. Attributes are also available as properties (`$brand->name`).

```php
$brand = Brand::create(['name' => 'Acme']);
$brand->name = 'Acme Ltd';
$brand->save();
$brand->delete();
```

## Query builder

`where()` returns a `QueryBuilder`. With two arguments the operator is `=`.

```php
$rows = Product::where('category_id', 5)
    ->where('stock', '>', 0)
    ->orderBy('created_at', 'desc')
    ->limit(20)
    ->offset(40)
    ->get();

$first  = Product::where('slug', 'blue-shirt')->first();   // model or null
$total  = Product::where('is_new', 1)->count();
$exists = Product::where('slug', 'blue-shirt')->exists();

Product::where('stock', '<', 1)->update(['is_new' => 0]);  // returns affected rows
Product::where('id', 7)->delete();                          // returns affected rows
```

Available methods: `where`, `orWhere`, `whereIn`, `orderBy`, `limit`, `offset`, `get`, `first`, `count`, `exists`, `update`, `delete`.

Allowed operators: `=`, `<`, `<=`, `>`, `>=`, `!=`, `<>`, `LIKE`, `NOT LIKE`. Any other operator throws an exception. Values are always bound as parameters, never concatenated.

Large reports and joins are written as prepared statements inside a service, not in a controller.

## ColumnValidator

`ColumnValidator` protects the column names, which cannot be bound as parameters.

1. **Identifier check.** Every column name must be a plain identifier (a letter or underscore, then letters, digits or underscores). Anything else throws an exception. Names are quoted with backticks.
2. **Whitelist (optional per table).** When a whitelist is registered for a table, only the listed columns are accepted for that table. A column outside the list throws an exception. A table without a whitelist only gets the identifier check.

The core registers whitelists for its tables in `Application::registerColumnWhitelists()`. Register one for your own table:

```php
use CoreCommerce\Core\Database\ColumnValidator;

ColumnValidator::registerWhitelist('brands', ['id', 'name', 'slug', 'created_at', 'updated_at']);
```

Useful helpers: `registerWhitelists(array)`, `hasWhitelist($table)`, `getValidColumns($table)`, `validateColumn($table, $column)`, `filterValidColumns($table, $columns)`, `clearWhitelist($table)`.

Use `filterValidColumns()` when you build a column list from user input: unknown names are dropped. `validateColumn()`, `getValidColumns()` and `filterValidColumns()` throw if the table has no whitelist, so check `hasWhitelist()` first.

If you add a column to a table that has a whitelist, add it to the list too. Otherwise the ORM rejects it.

## Transactions

`TransactionManager` supports nested transactions. The first `begin()` starts a real transaction. Later calls create a `SAVEPOINT`. A rollback of an inner level rolls back to its savepoint only.

The recommended form takes a callback:

```php
use CoreCommerce\Core\TransactionManager;

$orderId = TransactionManager::transaction(function () use ($data) {
    $order = Order::create($data);
    // Other services may open their own transactions: it is safe.
    $this->stock->reserve($order);

    return $order->id;
});
```

Behaviour:

- The callback value is returned.
- An exception rolls back the current level and is rethrown.
- Only the **outermost** transaction is retried, up to `$attempts` times (default 3). It is retried when MySQL reports a deadlock (1213), a lock wait timeout (1205) or SQLSTATE `40001`. Nothing of the failed attempt is kept.
- Because of retries, a callback must only work with the database. Do not send mail, call payment APIs or write files inside it. Do that after the transaction, or through a queue.

Manual control is also available: `begin()`, `commit()`, `rollback()`, `isInTransaction()`, `getTransactionLevel()`, `reset()`.

## Migrations

Schema changes are SQL files in `database/migrations/`. A fresh installation uses `database/schema.sql` (empty) or `database/corecommerce.sql` (with demo data). See [Installation](installation.md) and [Updates](updates.md). Plugins carry their own migrations (see the plugin guide).
