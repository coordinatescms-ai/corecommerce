<?php

namespace App\Delivery;

use App\Delivery\Contracts\DestinationField;

/** Helper for carriers: validates the buyer's input against the declared destination fields. */
final class DestinationNormalizer
{
    /**
     * @param DestinationField[] $fields
     * @return array{data: array<string,string>, errors: array<string,string>}
     */
    public static function normalize(array $fields, array $input): array
    {
        $data = [];
        $errors = [];

        foreach ($fields as $field) {
            $raw = $input[$field->key] ?? '';
            $value = is_string($raw) ? trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw) ?? '') : '';

            if ($value === '') {
                if ($field->required) {
                    $errors[$field->key] = 'error_delivery_field_required';
                }

                continue;
            }

            if (mb_strlen($value) > $field->maxLength) {
                $errors[$field->key] = 'error_delivery_field_too_long';

                continue;
            }

            $data[$field->key] = $value;
        }

        return ['data' => $data, 'errors' => $errors];
    }
}
