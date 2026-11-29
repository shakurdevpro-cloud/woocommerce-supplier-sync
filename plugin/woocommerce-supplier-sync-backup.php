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
 * Render the Supplier Sync admin page.
 */
function wcss_render_admin_page()
{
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
        </div>
    </div>
    <?php
}
