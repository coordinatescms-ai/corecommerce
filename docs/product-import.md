# Product import and export (CSV)

Products, prices, stock, photos, attributes, options and additional categories can be loaded or updated from a CSV file, and the products of the shop can be [exported](#export) in the same format. The import is on the **Products** page of the admin panel, in the block **Import products from CSV** under the product search. The block lists the required and optional columns, and has a link to download a ready CSV template.

## How it works

1. **Choose the file and press "Check the file".** The file is stored outside the web root (`storage/imports/`) and checked as a *dry run*: nothing is written. The report shows how many products will be created, updated, skipped, and which rows have errors, with the row number and the column.
2. **Press "Import".** The same file is imported for real.
3. **Photos** (if the file has an `images` column) are loaded as a second stage, after the rows.

The rows are handled by the browser asking the server for the next step, so this stage does not hit the PHP time limit on ordinary hosting: every step handles about ten seconds of rows, in groups of 50, and each group is saved in one database transaction together with the progress counters. If you close the tab during this stage, the import stops; open the page again and press "Continue". Only one file is imported at a time.

### Photos in the background

When cron works, the photo stage is handed over to it and **the tab may be closed**. Open the Products page later to see the progress and the photos that could not be loaded. A new file may be imported while the photos of an earlier one are still loading.

- "Cron works" means: `cron_manager.php` ran within the last 3 minutes and the task that works the job queue is enabled and planned at least every 5 minutes (see [cron-and-queue.md](cron-and-queue.md)).
- Each run of that task spends up to 45 seconds on photos, after the ordinary jobs.
- Without cron the page says so before the import starts and loads the photos itself, as long as the tab stays open. If cron stops in the middle, the page offers "Continue here".
- The photo jobs are in the queue `background`, which `QUEUE_DRIVER=sync` never runs inside a web request.

Failed rows never stop the import: they are skipped and listed in the report, which can be downloaded as CSV.

## The file

- CSV in UTF-8 (with or without BOM) or Windows-1251 / Windows-1252; UTF-16 is accepted. Excel workbooks (`.xlsx`) are refused: save the sheet as CSV first.
- The delimiter (`,` `;`, tab or `\|`) is detected. Prices accept a decimal comma or a dot, and a space or a non-breaking space as the thousands separator (`1 299,00`).
- The first row holds the column names (case does not matter, spaces and dashes are treated as `_`). Unknown columns are ignored and named in the report.
- Limits: 8 MB and 50,000 rows per file. Finished or abandoned imports are removed after 7 days.
- The template uses `;` for languages that write the decimal sign as a comma and `,` otherwise, always with a BOM, so that Excel opens it correctly. Cells that start with `=`, `+`, `-` or `@` are quoted in the template and in the report, so a spreadsheet program does not run them as formulas.

## Columns

| Column | Required | Meaning |
| --- | --- | --- |
| `sku` | always | The article number. It is the key: a SKU that exists in the shop updates that product, a new SKU creates one. The comparison ignores case. |
| `group` | no | Joins rows into one product with options, see below. |
| `name` | new products | Product name. |
| `price` | new products | Price in the shop currency. |
| `brand` | new products | Brand name. A brand that is not in the dictionary is created (the check reports it). |
| `old_price` | no | Crossed-out price. `0` removes it. |
| `stock` | no | Quantity. Written through the warehouse, so it appears in the stock movements. |
| `cost` | no | Purchase price of one unit (up to 4 decimals). It replaces the stored cost; buyers never see it. |
| `category` | no | An id, a name, or a path `Parent > Child`. A category is never created: if it is not found, or the name is ambiguous, the row is an error. |
| `extra_categories` | no | Additional categories, separated by `\|`; each written like `category`. The cell replaces the stored list, `0` empties it. The main category is never repeated. |
| `description` | no | Product description (HTML allowed, cleaned as in the product form). |
| `slug` | no | URL name; generated from the name when empty. |
| `weight`, `length`, `width`, `height` | no | In the units set in the shop settings. |
| `images` | no | Up to 5 photos, separated by `\|` or a line break. See below. |
| `meta_title`, `meta_description` | no | SEO title and description of the product page. |
| `opt_<code>` | no | Option value of a SKU, see below. |
| `attr_<code>` | no | A static attribute of the product, see below. |
| `name_xx`, `description_xx`, `meta_title_xx`, `meta_description_xx` | no | Translations, see below. |

Rules for existing products:

- An **empty cell changes nothing**, so a file with only `sku`, `price` and `stock` updates just prices and stock.
- If the new `price` is not lower than the existing old price and the file has no `old_price`, the old price is cleared (a warning is reported).
- A SKU of a product **with options** in a row **without** `group` updates only the stock and cost of that option (a warning is reported if other cells are filled). To change prices or texts of such a product, use `group`, see [Products with options](#products-with-options).
- Attributes change only through the filled `attr_<code>` cells.
- A SKU repeated inside one file is reported when the file is uploaded; the later row overwrites the earlier one in the real import.

## Attributes

One column per attribute: `attr_` and the attribute code (`attr_color`, `attr_screen_size`; a `-` in a code may be written as `-` or `_`). The downloaded template has all of them.

| Type | Cell |
|---|---|
| yes / no | `1` or `0` |
| number | `6.5` or `6,5`, no more decimals than the attribute allows |
| one value of a list | the value as shown in the shop; case does not matter |
| several values | values separated by `\|` (a value that contains `\|` cannot be imported) |

- An empty cell keeps the stored value; `-` removes the attribute from the product.
- The attribute must exist; a filled cell under an unknown `attr_` column is an error of the row.
- A new value of a list is created, only for a row without mistakes. The check lists the new values before anything is written.
- Attributes that are options of a product (they make variants) are not set by these columns.

## Products with options

One row per SKU. The rows of one product carry the same value in `group` (any mark, not stored) and follow each other; at most 200 rows. The options are in `opt_<code>` columns (select and multiselect attributes).

```
sku;group;name;brand;price;stock;opt_color;opt_size
TS-R-S;shirt1;T-shirt;Acme;10;5;Red;S
TS-R-M;shirt1;;;12;3;Red;M
TS-B-S;shirt1;;;11;0;Blue;S
```

- `price` is the full price of the SKU. The shop stores a base price and one surcharge per option value, so the prices must fit: here Red/M - Red/S must equal Blue/M - Blue/S. Prices that do not fit are an error and nothing of the group is written.
- `old_price`, when filled, is higher than `price` by the same amount for every SKU; `0` removes it.
- Combinations that the file does not list are created switched off.
- Name, brand, category, description, photos, attributes and translations come from the first row that has them.
- The product is found by the SKUs. To add a SKU to an existing product, the group needs at least one of its SKUs; a new SKU needs `price` and every option value. A file without a known SKU creates a new product.
- A partial file changes only what it lists. The import does not add or remove option attributes of an existing product, does not move a SKU to other values, and does not turn a product without options into one with options.
- A group is saved as a whole: a mistake in one row skips all of them.

## Translations

The columns without a suffix hold the texts in the **main language** of the shop. For every other language enabled in the shop settings the file may have `name_xx`, `description_xx`, `meta_title_xx` and `meta_description_xx`, where `xx` is the language code (`name_en`, `description_de`; `pt-br` is written `pt_br`). The downloaded template has these columns at the end.

- An empty cell keeps the stored translation; the import never deletes one (do that in the product form).
- A column of a language that is not enabled, or of the main language (`name_uk` in a Ukrainian shop), is unknown: it is ignored and named in the report.
- A new product still needs `name` in the main language.
- Too long a text is an error of that row, reported under its column.
- For a product with options, the translations are imported from the rows of a `group`; a row without `group` does not change them.

## Photos

Each part of the `images` cell is one of:

- an address starting with `https://`;
- the name of a file that you put into the folder `storage/import_images/` of the shop (by FTP or a file manager), for example `shoes/1.jpg`. The folder is created on the first upload. Subfolders are allowed; only `.jpg`, `.jpeg`, `.png` and `.webp` are accepted, and a path leading out of the folder is refused. The files in the folder are only read: they are never moved or deleted, so you can remove them yourself when the import is finished.

Photos are processed exactly like photos added in the product form: checked, converted to WebP in three sizes, watermarked according to the media settings. The result is a copy on your own server, so nothing depends on the supplier's site afterwards.

- The rows are imported first; then the photos, one at a time, with their own progress bar. A product keeps at most 5 photos. The first photo of a product without photos becomes its main photo.
- A photo that cannot be loaded (not found, not a picture, larger than 5 MB, address not reachable) never stops the import: it is a warning of its row in the report. A download that fails is tried three times, the other problems once.
- Addresses are checked: only `https`, port 443, no login in the address, and the host must resolve to a public address (private and reserved networks are refused, redirects are checked again). This stops the shop from being used to reach an internal network.
- Importing the same file again does not duplicate photos: an address or file name that was already imported for the product, and whose photo is still there, is skipped.
- The check (dry run) validates the addresses and file names but downloads nothing.

## Export

The button **Export CSV** on the **Products** page downloads the products in the same columns as the import. It follows the search and the category filter of the list; without them the whole catalogue is exported. The delimiter and the decimal sign follow the language of the admin panel, as in the template.

Typical use: export, change prices or quantities in a spreadsheet, import the file. Importing an untouched file into the same shop changes nothing.

- **The quantity is the one at the moment of the export.** If orders came in since then, importing the file overwrites the newer quantities. Delete the `stock` column when you only change prices or texts.
- A product with options takes one row per switched-on SKU; `group` is its address (slug). Switched-off SKUs are not written and stay as they are.
- Categories are written as a full path, or as the id when the path does not point to exactly one category.
- Photos are written as addresses of this shop (from `APP_URL`). Importing them back is skipped. Another shop downloads them only from an `https` address on a public host, and gets the watermark if one was applied.
- An empty cell keeps the stored value on import, so clearing a field needs the product form (`old_price` accepts `0`, attributes accept `-`).
- Not in the file: tax class, HS code, country of origin, customs description and the product badges.
- A multiselect or select value that contains `|` cannot be written; its cell is left empty.
- A catalogue larger than one import takes (8 MB, 50,000 rows) is downloaded as a ZIP with several files; the rows of one product are never split. Import the files one after another. The ZIP needs the PHP extension `zip`.
- A cell that starts with `=`, `+`, `-` or `@` gets a leading `'`, which the import removes.

## Database

The additional categories are in the table `product_categories` (migration `2026_12_30_000001_create_product_categories.sql`, also part of both full SQL files). An update from the admin panel runs it by itself; if you update the files by hand, run it on **Migrations** (`/admin/migrations`) or with `php bin/console migrate`.

Two tables are created by the migrations `2026_12_17_000001_create_product_imports.sql` and `2026_12_17_000002_create_product_import_images.sql` (also part of `database/schema.sql` and `database/corecommerce.sql`): `product_imports` (one row per uploaded file with the counters and the position in the file), `product_import_issues` (the report lines) and `product_import_images` (the photo queue of an import).

## For developers

- The code is in `src/Import/`: `CsvText` (encoding, delimiter, safe CSV output), `CsvReader` (resumable reading), `CategoryResolver`, `ProductRowImporter` (one row or one `group`, through `ProductService::save()`, so all product rules apply), `ImportAttributes` (`attr_` columns), `ImportVariants` (`opt_` columns, base price and surcharges), `ImportRollback` (cancels the transaction of a checked or faulty group), `ProductExporter` (the export), `ImportImages` and `ImportImageDownloader` (the photo stage), `ImportPhotoQueue` and `ImportPhotoJob` (the photo stage in cron), `ProductImportService` (steps, locks, reports) and `ProductImportController` in `src/Admin/Controllers/`.
- `ProductService::save()` accepts the options `validate_only` (validate and write nothing), `keep_attributes` and `brand_pending`, used by the import.
- A MySQL `GET_LOCK` per import stops two browser tabs from running steps at the same time.
- All texts are in the `import_*` keys of the language files. A language pack added later needs these keys too (a missing text is shown in English).
- The end-to-end tests are in `tests/Import/` (`product_import`, `photo_background`, `attributes`, `variants`, and `export` for the round trip). They use the database of `.env` and are part of `php tests/run_all.php --db`. The network is replaced by a stub.
- A new CSV column has to be written by `ProductExporter` too, otherwise it is missing from the export.
