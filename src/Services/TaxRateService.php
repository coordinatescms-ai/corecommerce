<?php

namespace App\Services;

use App\Delivery\IsoCountries;
use App\Tax\RegionCatalog;
use CoreCommerce\Core\Database\Connection;

/**
 * Tax rates by zone (table tax_rates): a name for the receipt ("VAT"), a country, optionally a state / province, a tax class and a percentage.
 * One rate per (country, region, class). A rate of a region wins over the rate of its country.
 */
class TaxRateService
{
    public const NAME_MAX = 100;

    public function __construct(private TaxClassService $classes)
    {
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        $rates = Connection::getQuotedTableName('tax_rates');
        $classes = Connection::getQuotedTableName('tax_classes');
        $rows = Connection::getInstance()->query(
            "SELECT r.*, c.name AS class_name FROM {$rates} r JOIN {$classes} c ON c.id = r.tax_class_id ORDER BY r.country, r.region, c.sort_order, c.name, r.id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $r): array => $this->hydrate($r), $rows);
    }

    public function find(int $id): ?array
    {
        foreach ($this->all() as $rate) {
            if ($rate['id'] === $id) {
                return $rate;
            }
        }

        return null;
    }

    /**
     * The rates that apply to a destination: class id => ['name' => ..., 'rate_bp' => ...]. A region's rate wins over the country's one.
     *
     * @return array<int,array{name:string,rate_bp:int}>
     */
    public function ratesFor(string $country, ?string $region): array
    {
        $table = Connection::getQuotedTableName('tax_rates');
        $stmt = Connection::getInstance()->prepare("SELECT name, region, tax_class_id, rate_bp FROM {$table} WHERE is_enabled = 1 AND country = ? AND region IN (?, '')");
        $stmt->execute([$country, (string) $region]);
        $map = [];
        $isRegional = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $class = (int) $row['tax_class_id'];
            $regional = $row['region'] !== '';

            if (!isset($map[$class]) || ($regional && !$isRegional[$class])) {
                $map[$class] = ['name' => (string) $row['name'], 'rate_bp' => (int) $row['rate_bp']];
                $isRegional[$class] = $regional;
            }
        }

        return $map;
    }

    /** Does an enabled rate exist for a state / province of this country? Then checkout asks the buyer for the region. */
    public function hasRegionalRates(string $country): bool
    {
        $table = Connection::getQuotedTableName('tax_rates');
        $stmt = Connection::getInstance()->prepare("SELECT 1 FROM {$table} WHERE is_enabled = 1 AND country = ? AND region <> '' LIMIT 1");
        $stmt->execute([$country]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array{name:string,country:string,region:string,tax_class_id:string,rate:string,is_enabled:bool} */
    public function emptyValues(?string $country = null): array
    {
        return ['name' => '', 'country' => $country ?? '', 'region' => '', 'tax_class_id' => (string) ($this->classes->defaultId() ?? ''), 'rate' => '', 'is_enabled' => true];
    }

    /** A stored rate as form values. */
    public function formValues(array $rate): array
    {
        return [
            'name' => $rate['name'], 'country' => $rate['country'], 'region' => $rate['region'], 'tax_class_id' => (string) $rate['tax_class_id'],
            'rate' => rtrim(rtrim(number_format($rate['rate_bp'] / 100, 2, '.', ''), '0'), '.') ?: '0', 'is_enabled' => $rate['is_enabled'],
        ];
    }

    /**
     * @param array $input raw $_POST: name, country, region, tax_class_id, rate, is_enabled
     * @return array{saved: bool, id: ?int, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(?int $id, array $input): array
    {
        $text = fn (string $key): string => trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($input[$key] ?? null) ? $input[$key] : '') ?? '');
        $values = [
            'name' => preg_replace('/\s+/u', ' ', $text('name')) ?? '',
            'country' => strtoupper($text('country')),
            'region' => $text('region'),
            'tax_class_id' => $text('tax_class_id'),
            'rate' => $text('rate'),
            'is_enabled' => !empty($input['is_enabled']),
        ];
        $errors = [];
        $params = [];

        if ($id !== null && $this->find($id) === null) {
            return ['saved' => false, 'id' => $id, 'errors' => ['name' => 'error_tax_rate_not_found'], 'params' => [], 'values' => $values];
        }

        if ($values['name'] === '') {
            $errors['name'] = 'error_tax_rate_name_required';
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'error_tax_too_long';
            $params['name'] = ['max' => self::NAME_MAX];
        }

        if (!IsoCountries::isValid($values['country'])) {
            $errors['country'] = 'error_tax_country_invalid';
        } elseif ($values['region'] !== '' && !RegionCatalog::has($values['country'], $values['region'])) {
            $errors['region'] = 'error_tax_region_invalid';
        }

        $classId = ctype_digit($values['tax_class_id']) && $values['tax_class_id'] !== '' ? (int) $values['tax_class_id'] : 0;

        if ($classId < 1 || !$this->classes->exists($classId)) {
            $errors['tax_class_id'] = 'error_tax_class_invalid';
        }

        $bp = null;

        if (preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?$/', $values['rate'], $m)) {
            $bp = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        }

        if ($bp === null || $bp > 10000) {
            $errors['rate'] = 'error_tax_rate_invalid';
            $bp = null;
        }

        if ($errors === []) {
            $table = Connection::getQuotedTableName('tax_rates');
            $stmt = Connection::getInstance()->prepare("SELECT id FROM {$table} WHERE country = ? AND region = ? AND tax_class_id = ?");
            $stmt->execute([$values['country'], $values['region'], $classId]);
            $other = $stmt->fetchColumn();

            if ($other !== false && (int) $other !== $id) {
                $errors['country'] = 'error_tax_rate_duplicate';
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'id' => $id, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $table = Connection::getQuotedTableName('tax_rates');
        $pdo = Connection::getInstance();
        $args = [$values['name'], $values['country'], $values['region'], $classId, $bp, $values['is_enabled'] ? 1 : 0];

        if ($id === null) {
            $pdo->prepare("INSERT INTO {$table} (name, country, region, tax_class_id, rate_bp, is_enabled) VALUES (?, ?, ?, ?, ?, ?)")->execute($args);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare("UPDATE {$table} SET name = ?, country = ?, region = ?, tax_class_id = ?, rate_bp = ?, is_enabled = ? WHERE id = ?")->execute([...$args, $id]);
        }

        return ['saved' => true, 'id' => $id, 'errors' => [], 'params' => [], 'values' => $values];
    }

    public function delete(int $id): bool
    {
        $table = Connection::getQuotedTableName('tax_rates');
        $stmt = Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    private function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'country' => (string) $row['country'], 'region' => (string) $row['region'],
            'tax_class_id' => (int) $row['tax_class_id'], 'class_name' => (string) $row['class_name'], 'rate_bp' => (int) $row['rate_bp'],
            'is_enabled' => (int) $row['is_enabled'] === 1,
        ];
    }
}
