# Functional Specification

## 1. Problem

Small e-commerce businesses often update product prices and stock quantities manually using supplier files.

This process is time-consuming and can cause errors.

## 2. Proposed solution

WooCommerce Supplier Sync is a custom WordPress plugin that imports supplier CSV files and updates matching WooCommerce products.

## 3. Main workflow

1. The administrator uploads a supplier CSV file.
2. The plugin validates the file.
3. Products are matched using their SKU.
4. The plugin compares supplier data with WooCommerce data.
5. A preview of changes is displayed.
6. The administrator launches synchronization.
7. A report displays successful updates and errors.

## 4. CSV fields

- sku
- product_name
- price
- stock_quantity

## 5. MVP features

- CSV upload
- CSV validation
- SKU matching
- Stock updates
- Price updates
- Dry-run mode
- Synchronization report

## 6. Security requirements

- Administrator permissions
- WordPress nonce verification
- File validation
- Input sanitization
- Error handling

## 7. Out of scope for MVP

- Automatic supplier API connections
- Multiple supplier management
- Shopify integration
- Real-time synchronization