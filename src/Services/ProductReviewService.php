<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;

final class ProductReviewService
{
    public const PAGE_SIZE = 5;
    public const BODY_MAX = 3000;

    public function summary(int $productId): array
    {
        $table = Connection::getQuotedTableName('product_reviews');
        $stmt = Connection::getInstance()->prepare("SELECT rating, COUNT(*) AS total FROM {$table} WHERE product_id = ? AND parent_id IS NULL AND is_visible = 1 GROUP BY rating");
        $stmt->execute([$productId]);
        $counts = array_fill(1, 5, 0);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['rating']] = (int) $row['total'];
        }
        $total = array_sum($counts);
        $weighted = 0;
        foreach ($counts as $rating => $count) {
            $weighted += $rating * $count;
        }
        return ['total' => $total, 'average' => $total ? round($weighted / $total, 1) : 0, 'distribution' => $counts];
    }

    public function page(int $productId, int $offset = 0, int $limit = self::PAGE_SIZE): array
    {
        $table = Connection::getQuotedTableName('product_reviews');
        $stmt = Connection::getInstance()->prepare("SELECT id, product_id, parent_id, author_name, rating, body, created_at FROM {$table} WHERE product_id = ? AND parent_id IS NULL AND is_visible = 1 ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?");
        $stmt->bindValue(1, $productId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $reply = Connection::getInstance()->prepare("SELECT id, product_id, parent_id, author_name, rating, body, created_at FROM {$table} WHERE parent_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND is_visible = 1 ORDER BY created_at, id");
        $reply->execute($ids);
        $byParent = [];
        foreach ($reply->fetchAll(\PDO::FETCH_ASSOC) as $item) {
            $byParent[(int) $item['parent_id']][] = $this->format($item);
        }
        return array_map(function (array $row) use ($byParent): array {
            $row = $this->format($row);
            $row['replies'] = $byParent[(int) $row['id']] ?? [];
            return $row;
        }, $rows);
    }

    public function add(int $productId, ?int $parentId, string $name, string $body, ?int $rating, ?int $userId): array
    {
        $name = trim($name);
        $body = trim($body);
        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'reviews_error_name';
        }
        if ($body === '' || mb_strlen($body) > self::BODY_MAX) {
            $errors['body'] = 'reviews_error_body';
        }
        if ($parentId === null && ($rating === null || $rating < 1 || $rating > 5)) {
            $errors['rating'] = 'reviews_error_rating';
        }
        if ($parentId !== null) {
            $table = Connection::getQuotedTableName('product_reviews');
            $stmt = Connection::getInstance()->prepare("SELECT id FROM {$table} WHERE id = ? AND product_id = ? AND parent_id IS NULL AND is_visible = 1");
            $stmt->execute([$parentId, $productId]);
            if (!$stmt->fetchColumn()) {
                $errors['parent'] = 'reviews_error_parent';
            }
        }
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $table = Connection::getQuotedTableName('product_reviews');
        Connection::getInstance()->prepare("INSERT INTO {$table} (product_id, parent_id, user_id, author_name, rating, body) VALUES (?, ?, ?, ?, ?, ?)")->execute([$productId, $parentId, $userId, $name, $parentId === null ? $rating : null, $body]);
        return ['ok' => true, 'id' => (int) Connection::getInstance()->lastInsertId()];
    }

    public function adminList(string $query, string $status): array
    {
        $table = Connection::getQuotedTableName('product_reviews');
        $products = Connection::getQuotedTableName('products');
        $sql = "SELECT r.*, p.name AS product_name, p.slug AS product_slug FROM {$table} r JOIN {$products} p ON p.id = r.product_id WHERE (r.author_name LIKE ? OR r.body LIKE ? OR p.name LIKE ?)";
        if ($status === 'visible') {
            $sql .= ' AND r.is_visible = 1';
        } elseif (in_array($status, ['hidden', 'blocked'], true)) {
            $sql .= ' AND r.is_visible = 0';
        }
        $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT 200';
        $term = '%' . $query . '%';
        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute([$term, $term, $term]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function setVisible(int $id, bool $visible): void
    {
        $table = Connection::getQuotedTableName('product_reviews');
        Connection::getInstance()->prepare("UPDATE {$table} SET is_visible = ? WHERE id = ?")->execute([$visible ? 1 : 0, $id]);
    }

    /** @param list<int> $ids */
    public function bulk(array $ids, string $action): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !in_array($action, ['publish', 'block', 'delete'], true)) {
            return;
        }
        $table = Connection::getQuotedTableName('product_reviews');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        if ($action === 'delete') {
            Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id IN ({$marks})")->execute($ids);
            return;
        }
        Connection::getInstance()->prepare("UPDATE {$table} SET is_visible = ? WHERE id IN ({$marks})")->execute(array_merge([$action === 'publish' ? 1 : 0], $ids));
    }

    public function findVisible(int $id): ?array
    {
        $table = Connection::getQuotedTableName('product_reviews');
        $stmt = Connection::getInstance()->prepare("SELECT id, product_id, parent_id, author_name, rating, body, created_at FROM {$table} WHERE id = ? AND is_visible = 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->format($row) : null;
    }

    public function delete(int $id): void
    {
        $table = Connection::getQuotedTableName('product_reviews');
        Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
    }

    private function format(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['rating'] = $row['rating'] === null ? null : (int) $row['rating'];
        return $row;
    }
}
