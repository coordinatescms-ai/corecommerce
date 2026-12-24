-- WARNING: deletes ALL translations of products, categories, brands, attribute groups, attributes and attribute values (the main language is not touched).
DROP TABLE IF EXISTS `attribute_value_translations`;
DROP TABLE IF EXISTS `attribute_translations`;
DROP TABLE IF EXISTS `attribute_group_translations`;
DROP TABLE IF EXISTS `brand_translations`;
DROP TABLE IF EXISTS `category_translations`;
DROP TABLE IF EXISTS `product_translations`;
