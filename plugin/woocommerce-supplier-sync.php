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
 * Handle CSV upload.
 */
function wcss_handle_csv_upload()
{
    if (!isset($_POST['wcss_upload_csv'])) {
        return;
    }

    if (!current_user_can('manage_woocommerce')) {
        wp_die('You are not allowed to perform this action.');
    }

    check_admin_referer('wcss_upload_csv', 'wcss_nonce');

    if (
        !isset($_FILES['supplier_csv']) ||
        $_FILES['supplier_csv']['error'] !== UPLOAD_ERR_OK
    ) {
        return new WP_Error('wcss_upload_error', 'File upload failed.');
    }

    $file = $_FILES['supplier_csv'];

    $extension = strtolower(
        pathinfo($file['name'], PATHINFO_EXTENSION)
    );

    if ($extension !== 'csv') {
        return new WP_Error('wcss_invalid_file', 'Please upload a CSV file.');
    }

    $handle = fopen($file['tmp_name'], 'r');

    if ($handle === false) {
        return new WP_Error('wcss_read_error', 'Unable to read the CSV file.');
    }

    $rows = [];

    while (($row = fgetcsv($handle, 0, ',')) !== false) {
        $rows[] = $row;
    }

    fclose($handle);

    return $rows;
}

/**
 * Render the Supplier Sync admin page.
 */
function wcss_render_admin_page()
{
    $result = null;

    if (isset($_POST['wcss_upload_csv'])) {
        $result = wcss_handle_csv_upload();
    }
    ?>

    <div class="wrap">
        <h1>WooCommerce Supplier Sync</h1>

        <p>
            Import supplier CSV files to update product prices
            and stock quantities automatically.
        </p>

        <div class="card" style="max-width: 700px; padding: 20px;">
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

            <?php if (is_wp_error($result)) : ?>

                <div class="notice notice-error">
                    <p><?php echo esc_html($result->get_error_message()); ?></p>
                </div>

            <?php elseif (is_array($result)) : ?>

                <div class="notice notice-success">
                    <p>
                        CSV successfully read.
                        <?php echo esc_html(count($result)); ?> rows detected.
                    </p>
                </div>

            <?php endif; ?>

        </div>
    </div>

    <?php
}
