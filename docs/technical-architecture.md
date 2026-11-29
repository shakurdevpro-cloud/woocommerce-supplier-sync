# Technical Architecture

## Application architecture

WooCommerce Supplier Sync will be developed as a custom WordPress plugin.

## Main components

- Admin interface: CSV upload and synchronization dashboard.
- CSV parser: reads and validates supplier files.
- Product matcher: matches products using SKU.
- Synchronization service: updates prices and stock quantities.
- Logger: records synchronization results and errors.

## Planned plugin structure

woocommerce-supplier-sync/
    woocommerce-supplier-sync.php
    includes/
        class-admin.php
        class-csv-importer.php
        class-product-matcher.php
        class-sync-service.php
        class-logger.php
    assets/
        css/
        js/
    samples/
        supplier-products.csv

## Data flow

Supplier CSV
    ↓
CSV validation
    ↓
Product matching by SKU
    ↓
Dry-run preview
    ↓
Synchronization
    ↓
Execution report