-- WARNING: deletes the history of product imports (the report of every import and its problems). Products already imported stay.
DROP TABLE IF EXISTS `product_import_issues`;
DROP TABLE IF EXISTS `product_imports`;
