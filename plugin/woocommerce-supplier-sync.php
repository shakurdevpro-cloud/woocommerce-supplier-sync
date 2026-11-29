<?php

/**
 * Plugin Name: WooCommerce Supplier Sync
 * Description: Synchronize WooCommerce product prices and stock quantities from supplier CSV files.
 * Version: 1.0.0
 * Author: Supplier Sync Demo
 * Text Domain: woocommerce-supplier-sync
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Register the Supplier Sync admin page.
 */
function wcss_register_admin_menu()
{
    add_submenu_page(
        'woocommerce',
        'Supplier Sync',
        'Supplier Sync',
        'manage_woocommerce',
        'supplier-sync',
        'wcss_render_admin_page'
    );
}
add_action('admin_menu', 'wcss_register_admin_menu');

/**
 * Validate one supplier CSV row.
 */
function wcss_validate_csv_row($row, $line_number, $columns)
{
    $sku = sanitize_text_field(trim($row[$columns['sku']] ?? ''));
    $price = trim($row[$columns['price']] ?? '');
    $stock = trim($row[$columns['stock_quantity']] ?? '');

    $errors = [];

    if ($sku === '') {
        $errors[] = 'Missing SKU';
    } elseif (!wc_get_product_id_by_sku($sku)) {
        $errors[] = 'Unknown SKU';
    }

    if ($price === '' || !is_numeric($price) || (float) $price < 0) {
        $errors[] = 'Invalid price';
    }

    if (
        $stock === '' ||
        !preg_match('/^\d+$/', $stock)
    ) {
        $errors[] = 'Invalid stock';
    }

    return [
        'line' => $line_number,
        'sku' => $sku,
        'price' => $price,
        'stock' => $stock,
        'valid' => empty($errors),
        'status' => empty($errors) ? 'Valid' : implode(', ', $errors),
    ];
}

/**
 * Read and validate the supplier CSV file.
 */
function wcss_process_csv_upload()
{
    if (!current_user_can('manage_woocommerce')) {
        wp_die('You are not allowed to perform this action.');
    }

    check_admin_referer('wcss_upload_csv', 'wcss_nonce');

    if (
        !isset($_FILES['supplier_csv']) ||
        $_FILES['supplier_csv']['error'] !== UPLOAD_ERR_OK
    ) {
        return new WP_Error(
            'wcss_upload_error',
            'File upload failed.'
        );
    }

    $file = $_FILES['supplier_csv'];

    if (
        empty($file['tmp_name']) ||
        !is_uploaded_file($file['tmp_name'])
    ) {
        return new WP_Error(
            'wcss_invalid_upload',
            'Invalid uploaded file.'
        );
    }

    if ($file['size'] > 2 * MB_IN_BYTES) {
        return new WP_Error(
            'wcss_file_too_large',
            'The CSV file must not exceed 2 MB.'
        );
    }

    $extension = strtolower(
        pathinfo($file['name'], PATHINFO_EXTENSION)
    );

    if ($extension !== 'csv') {
        return new WP_Error(
            'wcss_invalid_file',
            'Please upload a CSV file.'
        );
    }

    $handle = fopen($file['tmp_name'], 'r');

    if ($handle === false) {
        return new WP_Error(
            'wcss_read_error',
            'Unable to read the CSV file.'
        );
    }

    $header = fgetcsv($handle, 0, ',', '"', '\\');

    if (!is_array($header)) {
        fclose($handle);

        return new WP_Error(
            'wcss_empty_file',
            'The CSV file is empty.'
        );
    }

    // Remove UTF-8 BOM if present.
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);

    $header = array_map(
        static fn($value) => strtolower(trim($value)),
        $header
    );

    $required_columns = [
        'sku',
        'price',
        'stock_quantity',
    ];

    foreach ($required_columns as $column) {
        if (!in_array($column, $header, true)) {
            fclose($handle);

            return new WP_Error(
                'wcss_invalid_header',
                'Missing required CSV column: ' . $column
            );
        }
    }

    $columns = array_flip($header);
    $results = [];
    $line_number = 1;

    while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $line_number++;

        // Ignore empty lines.
        if ($row === [null] || $row === []) {
            continue;
        }

        if (count($row) !== count($header)) {
            $results[] = [
                'line' => $line_number,
                'sku' => '',
                'price' => '',
                'stock' => '',
                'valid' => false,
                'status' => 'Invalid column count',
            ];

            continue;
        }

        $results[] = wcss_validate_csv_row(
            $row,
            $line_number,
            $columns
        );
    }

    fclose($handle);

    // Detect duplicate SKUs in the supplier CSV.
    $sku_occurrences = [];

    foreach ($results as $index => $result) {
        if ($result['sku'] !== '') {
            $sku_occurrences[$result['sku']][] = $index;
        }
    }

    foreach ($sku_occurrences as $sku => $indexes) {
        if (count($indexes) > 1) {
            foreach ($indexes as $index) {
                $results[$index]['valid'] = false;

                if ($results[$index]['status'] === 'Valid') {
                    $results[$index]['status'] = 'Duplicate SKU';
                } else {
                    $results[$index]['status'] .= ', Duplicate SKU';
                }
            }
        }
    }

    return $results;
}

/**
 * Build a dry-run report without modifying WooCommerce products.
 */
function wcss_build_dry_run($results)
{
    $dry_run = [];

    foreach ($results as $result) {

        // Only simulate valid CSV rows.
        if (!$result['valid']) {
            continue;
        }

        $product_id = wc_get_product_id_by_sku($result['sku']);

        if (!$product_id) {
            continue;
        }

        $product = wc_get_product($product_id);

        if (!$product) {
            continue;
        }

        $current_price = $product->get_regular_price();
        $new_price = (float) $result['price'];

        $current_stock = $product->get_stock_quantity();
        $new_stock = (int) $result['stock'];

        $price_changed = (
            $current_price === '' ||
            abs((float) $current_price - $new_price) > 0.00001
        );

        $stock_changed = (
            !$product->get_manage_stock() ||
            (int) $current_stock !== $new_stock
        );

        $dry_run[] = [
            'sku' => $result['sku'],
            'product_name' => $product->get_name(),
            'current_price' => $current_price,
            'new_price' => $new_price,
            'price_changed' => $price_changed,
            'current_stock' => $product->get_manage_stock()
                ? $current_stock
                : 'Not managed',
            'new_stock' => $new_stock,
            'stock_changed' => $stock_changed,
            'action' => ($price_changed || $stock_changed)
                ? 'Update required'
                : 'No changes',
        ];
    }

    return $dry_run;
}


/**
 * Apply validated supplier data to WooCommerce products.
 */
function wcss_apply_synchronization($results)
{
    if (!current_user_can('manage_woocommerce')) {
        return new WP_Error(
            'wcss_permission_error',
            'You are not allowed to synchronize products.'
        );
    }

    $report = [];

    foreach ($results as $result) {

        if (!$result['valid']) {
            continue;
        }

        $product_id = wc_get_product_id_by_sku($result['sku']);

        if (!$product_id) {
            $report[] = [
                'sku' => $result['sku'],
                'product_name' => 'Unknown product',
                'old_price' => '',
                'new_price' => $result['price'],
                'old_stock' => '',
                'new_stock' => $result['stock'],
                'status' => 'Error: Product not found',
            ];

            continue;
        }

        $product = wc_get_product($product_id);

        if (!$product) {
            $report[] = [
                'sku' => $result['sku'],
                'product_name' => 'Unknown product',
                'old_price' => '',
                'new_price' => $result['price'],
                'old_stock' => '',
                'new_stock' => $result['stock'],
                'status' => 'Error: Unable to load product',
            ];

            continue;
        }

        $old_price = $product->get_regular_price();
        $old_stock = $product->get_stock_quantity();

        $new_price = (string) wc_format_decimal($result['price']);
        $new_stock = (int) $result['stock'];

        $price_changed = (
            $old_price === '' ||
            abs((float) $old_price - (float) $new_price) > 0.00001
        );

        $stock_changed = (
            !$product->get_manage_stock() ||
            (int) $old_stock !== $new_stock
        );

        if (!$price_changed && !$stock_changed) {
            $report[] = [
                'sku' => $result['sku'],
                'product_name' => $product->get_name(),
                'old_price' => $old_price,
                'new_price' => $new_price,
                'old_stock' => $old_stock,
                'new_stock' => $new_stock,
                'status' => 'Unchanged',
            ];

            continue;
        }

        try {
            if ($price_changed) {
                $product->set_regular_price($new_price);
            }

            if ($stock_changed) {
                $product->set_manage_stock(true);
                $product->set_stock_quantity($new_stock);
            }

            $saved_product_id = $product->save();

            if (!$saved_product_id) {
                throw new Exception('Product could not be saved.');
            }

            $report[] = [
                'sku' => $result['sku'],
                'product_name' => $product->get_name(),
                'old_price' => $old_price,
                'new_price' => $new_price,
                'old_stock' => $old_stock,
                'new_stock' => $new_stock,
                'status' => 'Updated',
            ];
        } catch (Throwable $exception) {

            $report[] = [
                'sku' => $result['sku'],
                'product_name' => $product->get_name(),
                'old_price' => $old_price,
                'new_price' => $new_price,
                'old_stock' => $old_stock,
                'new_stock' => $new_stock,
                'status' => 'Error: ' . $exception->getMessage(),
            ];
        }
    }

    return $report;
}


/**
 * Render the Supplier Sync admin page.
 */
function wcss_render_admin_page()
{
    $results = null;
    $dry_run = [];
    $sync_report = null;

    $sync_token = null;

    $valid_count = 0;
    $invalid_count = 0;
    $update_count = 0;
    $unchanged_count = 0;

    if (isset($_POST['wcss_apply_sync'])) {

        if (!current_user_can('manage_woocommerce')) {
            wp_die('You are not allowed to perform this action.');
        }

        check_admin_referer(
            'wcss_apply_sync',
            'wcss_sync_nonce'
        );

        $token = isset($_POST['wcss_sync_token'])
            ? sanitize_text_field(wp_unslash($_POST['wcss_sync_token']))
            : '';

        if (!preg_match('/^[a-zA-Z0-9]{32}$/', $token)) {
            $sync_report = new WP_Error(
                'wcss_invalid_token',
                'Invalid or expired synchronization token.'
            );
        } else {

            $transient_key = 'wcss_sync_' . get_current_user_id() . '_' . $token;

            $stored_results = get_transient($transient_key);

            if (!is_array($stored_results)) {
                $sync_report = new WP_Error(
                    'wcss_expired_token',
                    'Synchronization session expired. Please upload the CSV again.'
                );
            } else {

                // Delete the token before applying changes to prevent replay.
                delete_transient($transient_key);

                $sync_report = wcss_apply_synchronization($stored_results);
                $results = $stored_results;
            }
        }
    }

    if (isset($_POST['wcss_upload_csv'])) {
        $results = wcss_process_csv_upload();

        if (is_array($results)) {

            $sync_token = wp_generate_password(32, false, false);

            set_transient(
                'wcss_sync_' . get_current_user_id() . '_' . $sync_token,
                $results,
                15 * MINUTE_IN_SECONDS
            );

            foreach ($results as $result) {
                if ($result['valid']) {
                    $valid_count++;
                } else {
                    $invalid_count++;
                }
            }

            $dry_run = wcss_build_dry_run($results);

            foreach ($dry_run as $simulation) {
                if (
                    $simulation['price_changed'] ||
                    $simulation['stock_changed']
                ) {
                    $update_count++;
                } else {
                    $unchanged_count++;
                }
            }
        }
    }
?>

    <div class="wrap">

        <h1>WooCommerce Supplier Sync</h1>

        <p>
            Import supplier CSV files to update product prices
            and stock quantities automatically.
        </p>

        <div class="card" style="max-width: 900px; padding: 20px;">

            <h2>Import Supplier File</h2>

            <form method="post" enctype="multipart/form-data">

                <?php wp_nonce_field('wcss_upload_csv', 'wcss_nonce'); ?>

                <input
                    type="file"
                    name="supplier_csv"
                    accept=".csv,text/csv"
                    required>

                <p>
                    <button
                        type="submit"
                        name="wcss_upload_csv"
                        class="button button-primary">
                        Upload CSV
                    </button>
                </p>

            </form>

            <?php if (is_wp_error($results)) : ?>

                <div class="notice notice-error">
                    <p>
                        <?php echo esc_html($results->get_error_message()); ?>
                    </p>
                </div>

            <?php elseif (is_wp_error($sync_report)) : ?>

                <div class="notice notice-error">
                    <p>
                        <?php echo esc_html($sync_report->get_error_message()); ?>
                    </p>
                </div>

            <?php elseif (is_array($sync_report)) : ?>

                <hr>

                <h2>Synchronization Report</h2>

                <div class="notice notice-success">
                    <p>
                        Synchronization completed successfully.
                        <?php echo esc_html(count($sync_report)); ?>
                        products processed.
                    </p>
                </div>

                <?php if (!empty($sync_report)) : ?>

                    <table class="widefat striped">

                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Product</th>
                                <th>Previous Price</th>
                                <th>New Price</th>
                                <th>Previous Stock</th>
                                <th>New Stock</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($sync_report as $item) : ?>

                                <tr>
                                    <td><?php echo esc_html($item['sku']); ?></td>
                                    <td><?php echo esc_html($item['product_name']); ?></td>
                                    <td><?php echo esc_html($item['old_price']); ?></td>
                                    <td><?php echo esc_html($item['new_price']); ?></td>
                                    <td><?php echo esc_html($item['old_stock']); ?></td>
                                    <td><?php echo esc_html($item['new_stock']); ?></td>
                                    <td><?php echo esc_html($item['status']); ?></td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                <?php else : ?>

                    <p>No products were synchronized.</p>

                <?php endif; ?>

            <?php elseif (is_array($results)) : ?>
                <hr>

                <h2>Validation Summary</h2>

                <p>
                    Total rows: <strong><?php echo esc_html(count($results)); ?></strong>
                    |
                    Valid: <strong><?php echo esc_html($valid_count); ?></strong>
                    |
                    Invalid: <strong><?php echo esc_html($invalid_count); ?></strong>
                </p>

                <h2>CSV Preview</h2>

                <table class="widefat striped">

                    <thead>
                        <tr>
                            <th>Line</th>
                            <th>SKU</th>
                            <th>Price</th>
                            <th>Stock Quantity</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($results as $result) : ?>

                            <tr>
                                <td><?php echo esc_html($result['line']); ?></td>

                                <td><?php echo esc_html($result['sku']); ?></td>

                                <td><?php echo esc_html($result['price']); ?></td>

                                <td><?php echo esc_html($result['stock']); ?></td>

                                <td>
                                    <?php if ($result['valid']) : ?>
                                        <span style="color: green;">
                                            <?php echo esc_html($result['status']); ?>
                                        </span>
                                    <?php else : ?>
                                        <span style="color: red;">
                                            <?php echo esc_html($result['status']); ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

                <hr>

                <h2>Dry Run - Synchronization Preview</h2>

                <p>
                    Products requiring updates:
                    <strong><?php echo esc_html($update_count); ?></strong>
                    |
                    Products unchanged:
                    <strong><?php echo esc_html($unchanged_count); ?></strong>
                </p>

                <?php if (!empty($dry_run)) : ?>

                    <table class="widefat striped">

                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Product</th>
                                <th>Current Price</th>
                                <th>New Price</th>
                                <th>Current Stock</th>
                                <th>New Stock</th>
                                <th>Planned Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($dry_run as $simulation) : ?>

                                <tr>
                                    <td>
                                        <?php echo esc_html($simulation['sku']); ?>
                                    </td>

                                    <td>
                                        <?php echo esc_html($simulation['product_name']); ?>
                                    </td>

                                    <td>
                                        <?php echo esc_html($simulation['current_price']); ?>
                                    </td>

                                    <td>
                                        <?php echo esc_html($simulation['new_price']); ?>
                                    </td>

                                    <td>
                                        <?php echo esc_html($simulation['current_stock']); ?>
                                    </td>

                                    <td>
                                        <?php echo esc_html($simulation['new_stock']); ?>
                                    </td>

                                    <td>
                                        <?php if ($simulation['action'] === 'Update required') : ?>
                                            <span style="color: #d97706;">
                                                Update required
                                            </span>
                                        <?php else : ?>
                                            <span style="color: green;">
                                                No changes
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                <?php else : ?>

                    <p>No valid products available for simulation.</p>

                <?php endif; ?>
                <p>
                    <em>
                        Dry Run only: no WooCommerce products have been modified.
                    </em>
                </p>

                <?php if ($update_count > 0) : ?>

                    <hr>

                    <h2>Apply Synchronization</h2>

                    <p>
                        You are about to update
                        <strong><?php echo esc_html($update_count); ?></strong>
                        WooCommerce products.
                    </p>

                    <form method="post"
                        onsubmit="return confirm('Are you sure you want to update these WooCommerce products?');">

                        <?php
                        wp_nonce_field(
                            'wcss_apply_sync',
                            'wcss_sync_nonce'
                        );
                        ?>
                        <input
                            type="hidden"
                            name="wcss_sync_token"
                            value="<?php echo esc_attr($sync_token); ?>">
                        <button
                            type="submit"
                            name="wcss_apply_sync"
                            class="button button-primary">
                            Apply Synchronization
                        </button>

                    </form>

                <?php endif; ?>
            <?php endif; ?>

        </div>

    </div>

<?php
}
