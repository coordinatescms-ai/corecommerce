<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;

/**
 * Rebuilds the filter read-model (product_facets) of a product from its source tables:
 * static values (choices, numbers, flags) and the option values of its ACTIVE variants.
 * Call it inside the transaction that changed the product.
 */
class FacetIndexer
{
    public function reindex(int $productId): void
    {
        $pdo = Connection::getInstance();
        $facets = Connection::getQuotedTableName('product_facets');
        $choices = Connection::getQuotedTableName('product_attribute_choices');
        $numbers = Connection::getQuotedTableName('product_attribute_numbers');
        $flags = Connection::getQuotedTableName('product_attribute_flags');
        $optionValues = Connection::getQuotedTableName('variant_option_values');
        $variants = Connection::getQuotedTableName('product_variants');

        $delete = $pdo->prepare("DELETE FROM {$facets} WHERE product_id = ?");
        $delete->execute([$productId]);

        // UNION removes the same (attribute, value) coming from a static value and from a variant.
        $insert = $pdo->prepare(
            "INSERT INTO {$facets} (product_id, attribute_id, value_id, value_number)
             SELECT product_id, attribute_id, value_id, NULL FROM {$choices} WHERE product_id = :p1
             UNION
             SELECT o.product_id, o.attribute_id, o.value_id, NULL
               FROM {$optionValues} o JOIN {$variants} v ON v.id = o.variant_id AND v.product_id = o.product_id
              WHERE o.product_id = :p2 AND v.is_active = 1
             UNION
             SELECT product_id, attribute_id, 0, value FROM {$numbers} WHERE product_id = :p3
             UNION
             SELECT product_id, attribute_id, 0, value FROM {$flags} WHERE product_id = :p4"
        );
        $insert->execute(['p1' => $productId, 'p2' => $productId, 'p3' => $productId, 'p4' => $productId]);
    }
}
