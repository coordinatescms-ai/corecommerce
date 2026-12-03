<?php

namespace App\Attributes;

/**
 * System type of an attribute. It decides how the value is stored, validated and which filter widget is built.
 */
enum AttributeType: string
{
    case Boolean = 'boolean';
    case Select = 'select';
    case Multiselect = 'multiselect';
    case Number = 'number';

    /** Values come from the dictionary (attribute_values). */
    public function hasValues(): bool
    {
        return $this === self::Select || $this === self::Multiselect;
    }

    /** Only choice attributes can generate variants (SKU). */
    public function canBeOption(): bool
    {
        return $this->hasValues();
    }

    /** Filter widget of the storefront. */
    public function widget(): string
    {
        return match ($this) {
            self::Boolean => 'checkbox',
            self::Select => 'select',
            self::Multiselect => 'checkboxes',
            self::Number => 'range',
        };
    }

    /** Translation key of the type name. */
    public function labelKey(): string
    {
        return 'attribute_type_' . $this->value;
    }
}
