# Product import from CSV

Products, prices, stock and photos can be loaded or updated from a CSV file. The import is on the **Products** page of the admin panel, in the block **Import products from CSV** under the product search. The block lists the required and optional columns, and has a link to download a ready CSV template.

## How it works

1. **Choose the file and press "Check the file".** The file is stored outside the web root (`storage/imports/`) and checked as a *dry run*: nothing is written. The report shows how many products will be created, updated, skipped, and which rows have errors, with the row number and the column.
2. **Press "Import".** The same file is imported for real.
3. **Photos** (if the file has an `images` column) are loaded as a second stage, after the rows.

The work is done by the browser asking the server for the next step, so it needs no cron job and no queue worker and does not hit the PHP time limit on ordinary hosting: every step handles about ten seconds of rows, in groups of 50, and each group is saved in one database transaction together with the progress counters. If you close the tab, the import stops; open the page again and press "Continue" to resume from where it stopped. Only one import runs at a time.

Failed rows never stop the import: they are skipped and listed in the report, which can be downloaded as CSV.

## The file

- CSV in UTF-8 (with or without BOM) or Windows-1251 / Windows-1252; UTF-16 is accepted. Excel workbooks (`.xlsx`) are refused: save the sheet as CSV first.
- The delimiter (`,` `;` or tab) is detected. Prices accept a decimal comma or a dot, and a space or a non-breaking space as the thousands separator (`1 299,00`).
- The first row holds the column names (case does not matter, spaces and dashes are treated as `_`). Unknown columns are ignored and named in the report.
- Limits: 8 MB and 50,000 rows per file. Finished or abandoned imports are removed after 7 days.
- The template uses `;` for languages that write the decimal sign as a comma and `,` otherwise, always with a BOM, so that Excel opens it correctly. Cells that start with `=`, `+`, `-` or `@` are quoted in the template and in the report, so a spreadsheet program does not run them as formulas.

## Columns

| Column | Required | Meaning |
| --- | --- | --- |
| `sku` | always | The article number. It is the key: a SKU that exists in the shop updates that product, a new SKU creates one. The comparison ignores case. |
| `name` | new products | Product name. |
| `price` | new products | Price in the shop currency. |
| `brand` | new products | Brand name. A brand that is not in the dictionary is created (the check reports it). |
| `old_price` | no | Crossed-out price. `0` removes it. |
| `stock` | no | Quantity. Written through the warehouse, so it appears in the stock movements. |
| `category` | no | An id, a name, or a path `Parent > Child`. A category is never created: if it is not found, or the name is ambiguous, the row is an error. |
| `description` | no | Product description (HTML allowed, cleaned as in the product form). |
| `slug` | no | URL name; generated from the name when empty. |
| `weight`, `length`, `width`, `height` | no | In the units set in the shop settings. |
| `images` | no | Up to 5 photos, separated by `\|` or a line break. See below. |
| `meta_title`, `meta_description` | no | SEO title and description of the product page. |
| `name_xx`, `description_xx`, `meta_title_xx`, `meta_description_xx` | no | Translations, see below. |

Rules for existing products:

- An **empty cell changes nothing**, so a file with only `sku`, `price` and `stock` updates just prices and stock.
- If the new `price` is not lower than the existing old price and the file has no `old_price`, the old price is cleared (a warning is reported).
- A SKU that belongs to a product **with options** updates only the stock of that option (a warning is reported); everything else is edited in the product form.
- Attributes of the product are not touched by the import.
- A SKU repeated inside one file is reported when the file is uploaded; the later row overwrites the earlier one in the real import.

## Translations

The columns without a suffix hold the texts in the **main language** of the shop. For every other language enabled in the shop settings the file may have `name_xx`, `description_xx`, `meta_title_xx` and `meta_description_xx`, where `xx` is the language code (`name_en`, `description_de`; `pt-br` is written `pt_br`). The downloaded template has these columns at the end.

- An empty cell keeps the stored translation; the import never deletes one (do that in the product form).
- A column of a language that is not enabled, or of the main language (`name_uk` in a Ukrainian shop), is unknown: it is ignored and named in the report.
- A new product still needs `name` in the main language.
- Too long a text is an error of that row, reported under its column.
- For a product with options only the quantity is imported, as above.

## Photos

Each part of the `images` cell is one of:

- an address starting with `https://`;
- the name of a file that you put into the folder `storage/import_images/` of the shop (by FTP or a file manager), for example `shoes/1.jpg`. The folder is created on the first upload. Subfolders are allowed; only `.jpg`, `.jpeg`, `.png` and `.webp` are accepted, and a path leading out of the folder is refused. The files in the folder are only read: they are never moved or deleted, so you can remove them yourself when the import is finished.

Photos are processed exactly like photos added in the product form: checked, converted to WebP in three sizes, watermarked according to the media settings. The result is a copy on your own server, so nothing depends on the supplier's site afterwards.

- The rows are imported first; then the photos, one at a time, with its own progress bar. A product keeps at most 5 photos. The first photo of a product without photos becomes its main photo.
- A photo that cannot be loaded (not found, not a picture, larger than 5 MB, address not reachable) never stops the import: it is a warning of its row in the report. A download that fails is tried three times, the other problems once.
- Addresses are checked: only `https`, port 443, no login in the address, and the host must resolve to a public address (private and reserved networks are refused, redirects are checked again). This stops the shop from being used to reach an internal network.
- Importing the same file again does not duplicate photos: an address or file name that was already imported for the product, and whose photo is still there, is skipped.
- The check (dry run) validates the addresses and file names but downloads nothing.

## Database

Two tables are created by the migrations `2026_12_17_000001_create_product_imports.sql` and `2026_12_17_000002_create_product_import_images.sql` (also part of `database/schema.sql` and `database/corecommerce.sql`): `product_imports` (one row per uploaded file with the counters and the position in the file), `product_import_issues` (the report lines) and `product_import_images` (the photo queue of an import).

## For developers

- The code is in `src/Import/`: `CsvText` (encoding, delimiter, safe CSV output), `CsvReader` (resumable reading), `CategoryResolver`, `ProductRowImporter` (one row, through `ProductService::save()`, so all product rules apply), `ImportImages` and `ImportImageDownloader` (the photo stage), `ProductImportService` (steps, locks, reports) and `ProductImportController` in `src/Admin/Controllers/`.
- `ProductService::save()` accepts the options `validate_only` (validate and write nothing), `keep_attributes` and `brand_pending`, used by the import.
- A MySQL `GET_LOCK` per import stops two browser tabs from running steps at the same time.
- All texts are in the `import_*` keys of the language files. A language pack added later needs these keys too (a missing text is shown in English).
- `php tests/Import/product_import.php` runs an end-to-end test on the database of `.env` (it is also part of `php tests/run_all.php`). The network is replaced by a stub in the test.
