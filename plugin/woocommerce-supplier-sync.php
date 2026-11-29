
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

    return $results;
}

/**
 * Render the Supplier Sync admin page.
 */
function wcss_render_admin_page()
{
    $results = null;
    $valid_count = 0;
    $invalid_count = 0;

    if (isset($_POST['wcss_upload_csv'])) {
        $results = wcss_process_csv_upload();

        if (is_array($results)) {
            foreach ($results as $result) {
                if ($result['valid']) {
                    $valid_count++;
                } else {
                    $invalid_count++;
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
                    required
                >

                <p>
                    <button
                        type="submit"
                        name="wcss_upload_csv"
                        class="button button-primary"
                    >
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

            <?php endif; ?>

        </div>

    </div>

    <?php
}
