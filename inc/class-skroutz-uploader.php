<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// WP-Cron event that runs the upload queue worker.
if ( ! defined( 'SKROUTZ_CRON_HOOK' ) ) {
    define( 'SKROUTZ_CRON_HOOK', 'oxygen_skroutz_cron_hook' );
}

// ─────────────────────────────────────────────
//  Admin menu
// ─────────────────────────────────────────────
add_action( 'admin_menu', 'oxygen_add_new_feature_menu' );

function oxygen_add_new_feature_menu() {
    if ( 'yes' !== get_option( 'oxygen_skroutz_uploader_enabled' ) ) {
        return;
    }
    add_menu_page(
            'Skroutz Invoice Uploader',
            'Skroutz Invoice Uploader',
            'manage_options',
            'oxygen-skroutz-uploader',
            'oxygen_skroutz_uploader_page',
            'dashicons-admin-generic',
            56
    );
}

// ─────────────────────────────────────────────
//  Helpers
// ─────────────────────────────────────────────
function skroutz_page_url( $tab = 'dashboard' ) {
    return admin_url( 'admin.php?page=oxygen-skroutz-uploader&tab=' . $tab );
}

function skroutz_get_option( $key, $default = '' ) {
    return get_option( 'skroutz_' . $key, $default );
}

function skroutz_get_api_base_url() {
    $env = skroutz_get_option( 'environment', 'sandbox' );
    return 'live' === $env ? 'https://api.skroutz.gr' : 'https://api.sandbox.skroutz.dev';
}

/**
 * The order meta key that holds the Skroutz order code.
 * No default — the admin must pick one in Settings.
 */
function skroutz_get_order_code_meta_key() {
    return (string) skroutz_get_option( 'order_code_meta_key', '' );
}

/**
 * Read the Skroutz order code from an order using the configured meta key.
 * Returns '' when no meta key is selected or the meta is empty.
 */
function skroutz_get_order_code( $order ) {
    $meta_key = skroutz_get_order_code_meta_key();
    if ( ! $meta_key || ! $order ) {
        return '';
    }
    return (string) $order->get_meta( $meta_key, true );
}

/**
 * All distinct WooCommerce order meta keys, for the Settings dropdown.
 * Meta written by Oxygen itself is excluded — the code comes from a third-party plugin.
 * Cached for 1 day.
 */
function skroutz_get_order_meta_keys() {
    $cached = get_transient( 'skroutz_order_meta_keys_v2' );
    if ( is_array( $cached ) ) {
        return $cached;
    }

    $excluded_prefixes = array( '_oxygen_', 'oxygen_', '_oxy_' );

    global $wpdb;
    $hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

    if ( $hpos ) {
        $keys = $wpdb->get_col( "SELECT DISTINCT meta_key FROM {$wpdb->prefix}wc_orders_meta ORDER BY meta_key" ); // phpcs:ignore WordPress.DB
    } else {
        $keys = $wpdb->get_col(
                "SELECT DISTINCT pm.meta_key
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type IN ( 'shop_order', 'shop_order_placehold' )
             ORDER BY pm.meta_key"
        ); // phpcs:ignore WordPress.DB
    }

    $keys = array_values( array_filter(
            (array) $keys,
            function ( $key ) use ( $excluded_prefixes ) {
                if ( '' === $key ) {
                    return false;
                }
                foreach ( $excluded_prefixes as $prefix ) {
                    if ( 0 === strpos( $key, $prefix ) ) {
                        return false;
                    }
                }
                return true;
            }
    ) );

    set_transient( 'skroutz_order_meta_keys_v2', $keys, DAY_IN_SECONDS );
    return $keys;
}

// ─────────────────────────────────────────────
//  Quick-action handlers (admin-post)
// ─────────────────────────────────────────────
add_action( 'admin_notices', 'skroutz_show_order_upload_notice' );

function skroutz_show_order_upload_notice() {
    $notice = get_transient( 'skroutz_admin_notice' );
    if ( ! $notice ) {
        return;
    }
    // Only consume the transient on order edit and skroutz pages.
    $screen = get_current_screen();
    if ( ! $screen ) {
        return;
    }
    $is_order_screen = in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true );
    if ( ! $is_order_screen ) {
        return;
    }
    delete_transient( 'skroutz_admin_notice' );
    printf(
            '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
            esc_attr( $notice['type'] ),
            esc_html( $notice['msg'] )
    );
}

add_action( 'admin_post_skroutz_process_queue',   'skroutz_handle_process_queue' );
add_action( 'admin_post_skroutz_reschedule_cron', 'skroutz_handle_reschedule_cron' );
add_action( 'admin_post_skroutz_test_api',        'skroutz_handle_test_api' );
add_action( 'admin_post_skroutz_clear_completed',  'skroutz_handle_clear_completed' );
add_action( 'admin_post_skroutz_clear_all_queue',  'skroutz_handle_clear_all_queue' );
add_action( 'admin_post_skroutz_reset_failed',    'skroutz_handle_reset_failed' );
add_action( 'admin_post_skroutz_save_settings',   'skroutz_handle_save_settings' );
add_action( 'admin_post_skroutz_upload_invoice',  'skroutz_handle_upload_invoice' );
add_action( 'admin_post_skroutz_download_log',    'skroutz_handle_download_log' );

// Auto-enqueue after invoice is created by the Oxygen plugin.
add_action( 'oxygen_invoice_created', 'skroutz_auto_enqueue_after_invoice_created', 10, 2 );

function skroutz_auto_enqueue_after_invoice_created( int $order_id, array $invoice_data ): void {
    if ( 'yes' !== get_option( 'oxygen_skroutz_uploader_enabled' ) ) {
        return;
    }
    if ( '1' !== skroutz_get_option( 'auto_upload', '1' ) ) {
        return;
    }
    // Only Skroutz orders (those carrying a Skroutz order code) belong in the queue.
    if ( '' === skroutz_get_order_code( wc_get_order( $order_id ) ) ) {
        skroutz_uploader_log( 'debug', "Order #{$order_id} has no Skroutz order code — not a Skroutz order, skipping queue." );
        return;
    }
    $queued = skroutz_queue_enqueue( $order_id );
    if ( $queued ) {
        skroutz_uploader_log( 'info', "Order #{$order_id} enqueued for Skroutz upload after invoice creation." );
    } else {
        skroutz_uploader_log( 'warning', "Order #{$order_id} could not be enqueued (already in queue or DB error)." );
    }
}

// ─────────────────────────────────────────────
//  Order edit page – Upload Invoice meta box
// ─────────────────────────────────────────────
add_action( 'add_meta_boxes', 'skroutz_add_order_meta_box' );

function skroutz_add_order_meta_box() {
    if ( 'yes' !== get_option( 'oxygen_skroutz_uploader_enabled' ) ) {
        return;
    }
    // Supports both classic CPT orders (shop_order) and HPOS orders.
    $screens = array( 'shop_order', 'woocommerce_page_wc-orders' );
    foreach ( $screens as $screen ) {
        add_meta_box(
                'skroutz-invoice-upload',
                __( 'Skroutz Invoice Uploader', 'oxygen' ),
                'skroutz_order_meta_box_html',
                $screen,
                'side',
                'default'
        );
    }
}

function skroutz_order_meta_box_html( $post_or_order ) {
    // Works with both WP_Post (classic) and WC_Order (HPOS).
    if ( $post_or_order instanceof WP_Post ) {
        $order = wc_get_order( $post_or_order->ID );
    } else {
        $order = $post_or_order;
    }

    if ( ! $order ) {
        echo '<p>' . esc_html__( 'Order not found.', 'oxygen' ) . '</p>';
        return;
    }

    $order_id       = $order->get_id();
    $invoice_data   = $order->get_meta( '_oxygen_invoice', true );
    $uploaded_at    = $order->get_meta( '_skroutz_invoice_uploaded', true );
    $has_invoice    = ! empty( $invoice_data ) && ! empty( $invoice_data['iview_url'] );

    if ( $uploaded_at ) {
        echo '<p style="color:green;">&#10003; ' . esc_html__( 'Invoice uploaded to Skroutz', 'oxygen' ) . '</p>';
        echo '<p><small>' . esc_html( $uploaded_at ) . '</small></p>';
    }

    if ( ! $has_invoice ) {
        echo '<p>' . esc_html__( 'No invoice found for this order.', 'oxygen' ) . '</p>';
        return;
    }

    if ( 'yes' === get_option( 'oxygen_skroutz_uploader_enabled' ) && ! empty( $invoice_data ) ) :
        $action_url = wp_nonce_url(
                admin_url( 'admin-post.php?action=skroutz_upload_invoice&order_id=' . $order_id ),
                'skroutz_upload_invoice_' . $order_id
        );

        echo '<a href="' . esc_url( $action_url ) . '" class="button button-primary" style="width:100%;text-align:center;">'
             . esc_html__( 'Upload Invoice to Skroutz', 'oxygen' )
             . '</a>';
    endif;
}

function skroutz_handle_process_queue() {
    check_admin_referer( 'skroutz_process_queue' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }
    $result = skroutz_queue_run_worker( 20 );
    /* translators: 1: uploaded count 2: error count */
    $msg = sprintf(
            __( 'Queue processing complete. Uploaded: %1$d, Errors: %2$d.', 'oxygen' ),
            $result['processed'],
            $result['errors']
    );
    set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => $msg ), 30 );
    wp_safe_redirect( skroutz_page_url( 'dashboard' ) );
    exit;
}

function skroutz_handle_reschedule_cron() {
    check_admin_referer( 'skroutz_reschedule_cron' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }
    $next = skroutz_cron_schedule( true );

    if ( $next ) {
        /* translators: %s: next run date/time */
        $msg    = sprintf( __( 'Cron job rescheduled successfully. Next run: %s.', 'oxygen' ), get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) );
        $type   = 'success';
    } else {
        $msg  = __( 'Could not reschedule the cron job. Check the log file for details.', 'oxygen' );
        $type = 'error';
    }

    set_transient( 'skroutz_admin_notice', array( 'type' => $type, 'msg' => $msg ), 30 );
    wp_safe_redirect( skroutz_page_url( 'dashboard' ) );
    exit;
}

function skroutz_handle_test_api() {
    check_admin_referer( 'skroutz_test_api' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }
    $api_token = skroutz_get_option( 'api_token' );
    if ( empty( $api_token ) ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'API token is not configured. Please add your Skroutz API token in Settings.', 'oxygen' ) ), 30 );
        wp_safe_redirect( skroutz_page_url( 'settings' ) );
        exit;
    }

    $response = wp_remote_get(
            skroutz_get_api_base_url() . '/oauth2/token',
            array(
                    'timeout' => 10,
                    'headers' => array( 'Authorization' => 'Bearer ' . $api_token ),
            )
    );
    if ( is_wp_error( $response ) ) {
        $msg = sprintf( __( 'API connection failed: %s', 'oxygen' ), $response->get_error_message() );
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => $msg ), 30 );
    } else {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => __( 'API connection successful!', 'oxygen' ) ), 30 );
    }
    wp_safe_redirect( skroutz_page_url( 'settings' ) );
    exit;
}

function skroutz_handle_clear_completed() {
    check_admin_referer( 'skroutz_clear_completed' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }
    $deleted = skroutz_queue_clear_completed();
    /* translators: %d: number of deleted rows */
    $msg = sprintf( __( 'Cleared %d completed queue items.', 'oxygen' ), $deleted );
    set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => $msg ), 30 );
    wp_safe_redirect( skroutz_page_url( 'dashboard' ) );
    exit;
}

function skroutz_handle_clear_all_queue() {
    check_admin_referer( 'skroutz_clear_all_queue' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }
    skroutz_queue_clear_all();
    skroutz_uploader_log( 'info', 'Entire upload queue cleared via manual action.' );
    set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => __( 'Queue cleared — all items removed.', 'oxygen' ) ), 30 );
    wp_safe_redirect( skroutz_page_url( 'dashboard' ) );
    exit;
}

function skroutz_handle_reset_failed() {
    check_admin_referer( 'skroutz_reset_failed' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }
    $reset = skroutz_queue_reset_failed();
    /* translators: %d: number of reset rows */
    $msg = sprintf( __( 'Reset %d failed queue items back to pending.', 'oxygen' ), $reset );
    skroutz_uploader_log( 'info', "Reset {$reset} failed queue item(s) back to pending via manual action." );
    set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => $msg ), 30 );
    wp_safe_redirect( skroutz_page_url( 'dashboard' ) );
    exit;
}

function skroutz_handle_download_log() {
    check_admin_referer( 'skroutz_download_log' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }

    $log_dir   = WP_CONTENT_DIR . '/uploads/wc-logs/';
    $pattern   = $log_dir . 'skroutz-uploader-*.log';
    $log_files = glob( $pattern );

    if ( empty( $log_files ) ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'No log file found for Skroutz Uploader.', 'oxygen' ) ), 30 );
        wp_safe_redirect( skroutz_page_url( 'settings' ) );
        exit;
    }

    // Use the most recently modified log file.
    usort( $log_files, function ( $a, $b ) {
        return filemtime( $b ) - filemtime( $a );
    } );
    $log_file = $log_files[0];
    $filename = basename( $log_file );

    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
    header( 'Content-Length: ' . filesize( $log_file ) );
    header( 'Cache-Control: no-cache, no-store, must-revalidate' );
    readfile( $log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_readfile
    exit;
}

function skroutz_handle_upload_invoice() {
    $order_id = isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0;
    check_admin_referer( 'skroutz_upload_invoice_' . $order_id );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }

    $order_edit_url = admin_url( 'post.php?post=' . $order_id . '&action=edit' );

    if ( ! $order_id ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'Invalid order ID.', 'oxygen' ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    $order = wc_get_order( $order_id );
    if ( ! $order ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'Order not found.', 'oxygen' ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    $invoice_data = $order->get_meta( '_oxygen_invoice', true );
    if ( empty( $invoice_data ) || empty( $invoice_data['iview_url'] ) ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'No invoice found for this order.', 'oxygen' ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    $api_token = skroutz_get_option( 'api_token' );

    if ( empty( $api_token ) ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'Skroutz API token is not configured. Please add it in Skroutz Invoice Uploader → Settings.', 'oxygen' ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    // Download the invoice PDF via the Oxygen API (returns actual PDF bytes).
    $invoice_id  = $invoice_data['id'];
    OxygenApi::init();
    $pdf_response = OxygenApi::get_invoice_pdf( $invoice_id, '' );

    if ( is_wp_error( $pdf_response ) ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => sprintf( __( 'Failed to download invoice PDF: %s', 'oxygen' ), $pdf_response->get_error_message() ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    $pdf_body = wp_remote_retrieve_body( $pdf_response );
    if ( empty( $pdf_body ) || strncmp( $pdf_body, '%PDF-', 5 ) !== 0 ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'Could not retrieve a valid PDF from the Oxygen API. Check your API credentials.', 'oxygen' ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    // Upload PDF to Skroutz.
    $meta_key = skroutz_get_order_code_meta_key();
    if ( empty( $meta_key ) ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => __( 'No Skroutz order code meta key selected. Choose one in Skroutz Invoice Uploader → Settings.', 'oxygen' ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    $skroutz_order_code = skroutz_get_order_code( $order );
    if ( empty( $skroutz_order_code ) ) {
        /* translators: %s: order meta key */
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => sprintf( __( 'This order has no Skroutz order code in meta key "%s".', 'oxygen' ), $meta_key ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    //$skroutz_order_code=''; //TODO TEST

    // Save PDF to a temp file so CURLFile can attach it (equivalent to curl -F "invoice_file=@/path/to/invoice.pdf").
    $tmp_file = wp_tempnam( 'skroutz_invoice_' . $order_id . '.pdf' );
    file_put_contents( $tmp_file, $pdf_body );

    $ch = curl_init( skroutz_get_api_base_url() . '/merchants/ecommerce/orders/' . rawurlencode( $skroutz_order_code ) . '/invoices' );
    curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => array(
                    'invoice_file' => new CURLFile( $tmp_file, 'application/pdf', 'invoice.pdf' ),
            ),
            CURLOPT_HTTPHEADER     => array(
                    'Authorization: Bearer ' . $api_token,
                    'Accept: application/vnd.skroutz+json; version=3.0',
            ),
    ) );

    $response_body = curl_exec( $ch );
    $http_code     = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    $curl_error    = curl_error( $ch );
    curl_close( $ch );
    @unlink( $tmp_file );

    if ( $curl_error ) {
        set_transient( 'skroutz_admin_notice', array( 'type' => 'error', 'msg' => sprintf( __( 'Failed to upload invoice to Skroutz: %s', 'oxygen' ), $curl_error ) ), 30 );
        wp_safe_redirect( $order_edit_url );
        exit;
    }

    if ( $http_code >= 200 && $http_code < 300 ) {
        $now = current_time( 'mysql' );
        $order->update_meta_data( '_skroutz_invoice_uploaded', $now );
        $order->save();
        $order->add_order_note( __( 'Invoice uploaded manually to Skroutz.', 'oxygen' ) );
        skroutz_uploader_log( 'info', "WC#{$order_id}: invoice uploaded manually to Skroutz (Skroutz#{$skroutz_order_code})." );

        // Mark or insert the queue row as manually_uploaded so the cron worker skips it.
        global $wpdb;
        $table    = skroutz_queue_table();
        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $existing ) {
            $wpdb->update(
                    $table,
                    array( 'status' => 'manually_uploaded', 'message' => 'Uploaded manually.', 'updated_at' => $now ),
                    array( 'order_id' => $order_id ),
                    array( '%s', '%s', '%s' ),
                    array( '%d' )
            );
        } else {
            $wpdb->insert(
                    $table,
                    array(
                            'order_id'           => $order_id,
                            'skroutz_order_code' => $skroutz_order_code,
                            'status'             => 'manually_uploaded',
                            'attempts'           => 1,
                            'message'            => 'Uploaded manually.',
                            'created_at'         => $now,
                            'updated_at'         => $now,
                    ),
                    array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
            );
        }

        set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => __( 'Invoice uploaded to Skroutz successfully.', 'oxygen' ) ), 30 );
    } else {
        set_transient(
                'skroutz_admin_notice',
                array(
                        'type' => 'error',
                        'msg'  => sprintf(
                        /* translators: 1: HTTP status code, 2: API response body */
                                __( 'Skroutz API returned an error (HTTP %1$s): %2$s', 'oxygen' ),
                                $http_code,
                                wp_strip_all_tags( $response_body )
                        ),
                ),
                30
        );
    }

    wp_safe_redirect( $order_edit_url );
    exit;
}

function skroutz_handle_save_settings() {
    check_admin_referer( 'skroutz_save_settings' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Unauthorized', 'oxygen' ) );
    }

    // API Configuration
    $api_token   = isset( $_POST['skroutz_api_token'] ) ? sanitize_text_field( wp_unslash( $_POST['skroutz_api_token'] ) ) : '';
    $environment = ( isset( $_POST['skroutz_environment'] ) && 'live' === $_POST['skroutz_environment'] ) ? 'live' : 'sandbox';

    // Upload Settings
    $auto_upload  = isset( $_POST['skroutz_auto_upload'] ) ? '1' : '0';
    $max_retries  = isset( $_POST['skroutz_max_retries'] ) ? absint( $_POST['skroutz_max_retries'] ) : 3;
    $order_code_meta_key = isset( $_POST['skroutz_order_code_meta_key'] ) ? sanitize_text_field( wp_unslash( $_POST['skroutz_order_code_meta_key'] ) ) : '';

    // Maintenance
    $cleanup_days = isset( $_POST['skroutz_cleanup_days'] ) ? absint( $_POST['skroutz_cleanup_days'] ) : 365;

    // Clamp values
    $max_retries  = max( 1, min( 10, $max_retries ) );
    $cleanup_days = max( 1, min( 365, $cleanup_days ) );

    update_option( 'skroutz_api_token',    $api_token );
    update_option( 'skroutz_environment',  $environment );
    update_option( 'skroutz_auto_upload',  $auto_upload );
    update_option( 'skroutz_max_retries',  $max_retries );
    update_option( 'skroutz_cleanup_days', $cleanup_days );
    update_option( 'skroutz_order_code_meta_key', $order_code_meta_key );

    set_transient( 'skroutz_admin_notice', array( 'type' => 'success', 'msg' => __( 'Settings saved.', 'oxygen' ) ), 30 );
    wp_safe_redirect( skroutz_page_url( 'settings' ) );
    exit;
}

// ─────────────────────────────────────────────
//  Page router
// ─────────────────────────────────────────────
function oxygen_skroutz_uploader_page() {
    $active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'dashboard';

    // Fetch & clear any pending admin notice.
    $notice = get_transient( 'skroutz_admin_notice' );
    if ( $notice ) {
        delete_transient( 'skroutz_admin_notice' );
    }
    ?>
    <div class="wrap skroutz-wrap">

        <?php skroutz_print_styles(); ?>

        <h1 class="skroutz-page-title">
            <span class="dashicons dashicons-admin-generic"></span>
            <?php esc_html_e( 'Skroutz Invoice Uploader', 'oxygen' ); ?>
        </h1>

        <!-- Tab nav -->
        <nav class="nav-tab-wrapper skroutz-tabs">
            <a href="<?php echo esc_url( skroutz_page_url( 'dashboard' ) ); ?>"
               class="nav-tab <?php echo 'dashboard' === $active_tab ? 'nav-tab-active' : ''; ?>">
                <span class="dashicons dashicons-dashboard"></span>
                <?php esc_html_e( 'Dashboard', 'oxygen' ); ?>
            </a>
            <a href="<?php echo esc_url( skroutz_page_url( 'settings' ) ); ?>"
               class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>">
                <span class="dashicons dashicons-admin-settings"></span>
                <?php esc_html_e( 'Settings', 'oxygen' ); ?>
            </a>
        </nav>

        <?php if ( $notice ) : ?>
            <div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible skroutz-notice">
                <p><?php echo esc_html( $notice['msg'] ); ?></p>
            </div>
        <?php endif; ?>

        <?php
        if ( 'settings' === $active_tab ) {
            skroutz_render_settings_tab();
        } else {
            skroutz_render_dashboard_tab();
        }
        ?>

        <p class="skroutz-footer">
            <?php esc_html_e( 'Provided by Oxygen with love', 'oxygen' ); ?> &hearts;
        </p>

    </div>
    <?php
}

// ─────────────────────────────────────────────
//  Dashboard tab
// ─────────────────────────────────────────────
function skroutz_render_dashboard_tab() {
    $stats             = skroutz_queue_get_stats();
    $total_items       = $stats['total'];
    $pending           = $stats['pending'];
    $processing        = $stats['processing'];
    $completed         = $stats['completed'];
    $failed            = $stats['failed'];
    $retry             = $stats['retry'];
    $manually_uploaded = $stats['manually_uploaded'];

    ?>

    <!-- Stat cards -->
    <div class="skroutz-stats">
        <?php
        $cards = array(
                array( 'number' => $total_items,       'label' => __( 'Total Items', 'oxygen' ),       'class' => 'stat-blue' ),
                array( 'number' => $pending,            'label' => __( 'Pending', 'oxygen' ),           'class' => 'stat-orange' ),
                array( 'number' => $processing,         'label' => __( 'Processing', 'oxygen' ),        'class' => 'stat-cyan' ),
                array( 'number' => $completed,          'label' => __( 'Completed', 'oxygen' ),         'class' => 'stat-green' ),
                array( 'number' => $manually_uploaded,  'label' => __( 'Manual Upload', 'oxygen' ),     'class' => 'stat-purple' ),
                array( 'number' => $failed,             'label' => __( 'Failed', 'oxygen' ),            'class' => 'stat-red' ),
                array( 'number' => $retry,              'label' => __( 'Retry', 'oxygen' ),             'class' => 'stat-yellow' ),
        );
        foreach ( $cards as $card ) : ?>
            <div class="skroutz-stat-card">
                <div class="stat-number <?php echo esc_attr( $card['class'] ); ?>">
                    <?php echo esc_html( number_format_i18n( $card['number'] ) ); ?>
                </div>
                <div class="stat-label"><?php echo esc_html( $card['label'] ); ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Main row: Quick Actions (left) + Recent Queue Activity (right) -->
    <div class="skroutz-mid-row">

        <!-- Quick Actions -->
        <div class="skroutz-panel skroutz-panel-left">
            <h2><?php esc_html_e( 'Quick Actions', 'oxygen' ); ?></h2>
            <div class="quick-actions-list">
                <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_process_queue' ), 'skroutz_process_queue' ) ); ?>"
                   class="quick-action-btn">
                    <span class="dashicons dashicons-update"></span>
                    <?php esc_html_e( 'Process Queue Now', 'oxygen' ); ?>
                </a>
                <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_reschedule_cron' ), 'skroutz_reschedule_cron' ) ); ?>"
                   class="quick-action-btn">
                    <span class="dashicons dashicons-clock"></span>
                    <?php esc_html_e( 'Reschedule Cron', 'oxygen' ); ?>
                </a>
                <?php
                $next_run = wp_next_scheduled( SKROUTZ_CRON_HOOK );
                if ( $next_run ) :
                    ?>
                    <p class="description" style="margin:-4px 0 0;text-align:center;color:#646970;">
                        <?php
                        /* translators: 1: next run date/time, 2: recurrence name */
                        printf(
                                esc_html__( 'Next run: %1$s (%2$s)', 'oxygen' ),
                                esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_run ), 'Y-m-d H:i' ) ),
                                esc_html( skroutz_cron_recurrence() )
                        );
                        ?>
                    </p>
                <?php else : ?>
                    <p class="description" style="margin:-4px 0 0;text-align:center;color:#c62828;">
                        <?php esc_html_e( 'Cron event is not scheduled.', 'oxygen' ); ?>
                    </p>
                <?php endif; ?>
                <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_test_api' ), 'skroutz_test_api' ) ); ?>"
                   class="quick-action-btn">
                    <span class="dashicons dashicons-edit-large"></span>
                    <?php esc_html_e( 'Test API Connection', 'oxygen' ); ?>
                </a>
                <?php if ( $failed > 0 ) : ?>
                    <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_reset_failed' ), 'skroutz_reset_failed' ) ); ?>"
                       class="quick-action-btn"
                       style="border-color:#c62828;color:#c62828;"
                       onclick="return confirm('<?php esc_attr_e( 'Reset all failed items back to pending and retry?', 'oxygen' ); ?>');">
                        <span class="dashicons dashicons-redo"></span>
                        <?php /* translators: %d: number of failed items */ ?>
                        <?php printf( esc_html__( 'Reset Failed (%d)', 'oxygen' ), $failed ); ?>
                    </a>
                <?php endif; ?>
                <?php if ( $total_items > 0 ) : ?>
                    <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_clear_all_queue' ), 'skroutz_clear_all_queue' ) ); ?>"
                       class="quick-action-btn"
                       style="border-color:#b71c1c;color:#b71c1c;"
                       onclick="return confirm('<?php esc_attr_e( 'This will permanently delete ALL items from the queue. Continue?', 'oxygen' ); ?>');">
                        <span class="dashicons dashicons-trash"></span>
                        <?php /* translators: %d: total queue items */ ?>
                        <?php printf( esc_html__( 'Clear Queue (%d)', 'oxygen' ), $total_items ); ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Recent Queue Activity -->
        <div class="skroutz-panel skroutz-panel-right">
            <h2><?php esc_html_e( 'Recent Queue Activity', 'oxygen' ); ?></h2>
            <?php
            $recent_items = skroutz_queue_get_recent( 20 );
            $status_colors = array(
                    'pending'           => '#e65100',
                    'processing'        => '#0097a7',
                    'completed'         => '#2e7d32',
                    'manually_uploaded' => '#6a1b9a',
                    'failed'            => '#c62828',
                    'retry'             => '#f57f17',
            );
            ?>
            <table class="widefat striped">
                <thead>
                <tr>
                    <th><?php esc_html_e( 'WC Order', 'oxygen' ); ?></th>
                    <th><?php esc_html_e( 'Skroutz Order', 'oxygen' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'oxygen' ); ?></th>
                    <th><?php esc_html_e( 'Date', 'oxygen' ); ?></th>
                    <th><?php esc_html_e( 'Message', 'oxygen' ); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php if ( empty( $recent_items ) ) : ?>
                    <tr>
                        <td colspan="5" style="color:#999;text-align:center;padding:20px 0;">
                            <?php esc_html_e( 'No recent activity.', 'oxygen' ); ?>
                        </td>
                    </tr>
                <?php else : ?>
                    <?php foreach ( $recent_items as $qi ) :
                        $status = $qi['status'];
                        $color  = isset( $status_colors[ $status ] ) ? $status_colors[ $status ] : '#333';
                        $order_link = admin_url( 'post.php?post=' . (int) $qi['order_id'] . '&action=edit' );
                        ?>
                        <tr>
                            <td>
                                <a href="<?php echo esc_url( $order_link ); ?>">
                                    #<?php echo esc_html( $qi['order_id'] ); ?>
                                </a>
                                <small style="color:#888;">(<?php echo esc_html( $qi['attempts'] ); ?> att.)</small>
                            </td>
                            <td style="white-space:nowrap;">
                                <?php echo esc_html( $qi['skroutz_order_code'] ?? '' ); ?>
                            </td>
                            <td>
                                    <span style="color:<?php echo esc_attr( $color ); ?>;font-weight:600;text-transform:capitalize;">
                                        <?php echo esc_html( $status ); ?>
                                    </span>
                            </td>
                            <td style="white-space:nowrap;">
                                <?php echo esc_html( $qi['updated_at'] ); ?>
                            </td>
                            <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                title="<?php echo esc_attr( $qi['message'] ); ?>">
                                <?php echo esc_html( $qi['message'] ); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

    </div>

    <?php
}

// ─────────────────────────────────────────────
//  Settings tab
// ─────────────────────────────────────────────
function skroutz_render_settings_tab() {
    // Load saved values.
    $api_token    = skroutz_get_option( 'api_token' );
    $environment  = skroutz_get_option( 'environment', 'sandbox' );
    $auto_upload  = skroutz_get_option( 'auto_upload', '1' );
    $max_retries  = skroutz_get_option( 'max_retries', 3 );
    $order_code_meta_key = skroutz_get_order_code_meta_key();
    $cleanup_days = skroutz_get_option( 'cleanup_days', 365 );
    // Oxygen API key is managed by the Oxygen plugin — read-only here.
    // Masked: the full key must never be printed in the page HTML (the field is display-only).
    $oxygen_api_key = OxygenHelperFunctions::mask_secret( get_option( 'oxygen_api_key', '' ) );
    ?>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="skroutz-settings-form">
        <?php wp_nonce_field( 'skroutz_save_settings' ); ?>
        <input type="hidden" name="action" value="skroutz_save_settings">

        <!-- ── API Configuration ── -->
        <div class="skroutz-settings-section">
            <h2 class="skroutz-section-title"><?php esc_html_e( 'API Configuration', 'oxygen' ); ?></h2>

            <table class="form-table skroutz-form-table">
                <tr>
                    <th scope="row">
                        <label for="skroutz_api_token">
                            <?php esc_html_e( 'Skroutz API Token', 'oxygen' ); ?>
                            <span class="required">*</span>
                        </label>
                    </th>
                    <td>
                        <input type="password"
                               id="skroutz_api_token"
                               name="skroutz_api_token"
                               class="skroutz-input"
                               value="<?php echo esc_attr( $api_token ); ?>"
                               autocomplete="new-password">
                        <p class="description">
                            <?php esc_html_e( 'Your Skroutz API access token for uploading invoices. You can find this in your Skroutz merchant dashboard.', 'oxygen' ); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="skroutz_environment">
                            <?php esc_html_e( 'Environment', 'oxygen' ); ?>
                            <span class="required">*</span>
                        </label>
                    </th>
                    <td>
                        <select id="skroutz_environment" name="skroutz_environment" class="skroutz-input">
                            <option value="sandbox" <?php selected( $environment, 'sandbox' ); ?>>
                                <?php esc_html_e( 'Sandbox (https://api.sandbox.skroutz.dev)', 'oxygen' ); ?>
                            </option>
                            <option value="live" <?php selected( $environment, 'live' ); ?>>
                                <?php esc_html_e( 'Live (https://api.skroutz.gr)', 'oxygen' ); ?>
                            </option>
                        </select>
                        <p class="description">
                            <?php esc_html_e( 'Select Sandbox for testing or Live for production invoice uploads.', 'oxygen' ); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Oxygen API Key', 'oxygen' ); ?></th>
                    <td>
                        <input type="password"
                               class="skroutz-input"
                               value="<?php echo esc_attr( $oxygen_api_key ); ?>"
                               disabled>
                        <p class="description">
                            <?php esc_html_e( 'Read from the Oxygen plugin settings. To change it go to WooCommerce → Settings → Oxygen.', 'oxygen' ); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>

        <!-- ── Upload Settings ── -->
        <div class="skroutz-settings-section">
            <h2 class="skroutz-section-title"><?php esc_html_e( 'Upload Settings', 'oxygen' ); ?></h2>

            <table class="form-table skroutz-form-table">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Enable Automatic Upload', 'oxygen' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox"
                                   name="skroutz_auto_upload"
                                   value="1"
                                    <?php checked( '1', $auto_upload ); ?>>
                            <?php esc_html_e( 'Enable Automatic Upload', 'oxygen' ); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e( 'Automatically upload invoices when orders reach the configured status.', 'oxygen' ); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="skroutz_order_code_meta_key">
                            <?php esc_html_e( 'Skroutz Order Code Meta Key', 'oxygen' ); ?>
                            <span class="required">*</span>
                        </label>
                    </th>
                    <td>
                        <select id="skroutz_order_code_meta_key" name="skroutz_order_code_meta_key" class="skroutz-input">
                            <option value=""><?php esc_html_e( '— Select a meta key —', 'oxygen' ); ?></option>
                            <?php
                            $meta_keys = skroutz_get_order_meta_keys();
                            if ( $order_code_meta_key && ! in_array( $order_code_meta_key, $meta_keys, true ) ) {
                                array_unshift( $meta_keys, $order_code_meta_key );
                            }
                            foreach ( $meta_keys as $meta_key ) : ?>
                                <option value="<?php echo esc_attr( $meta_key ); ?>" <?php selected( $order_code_meta_key, $meta_key ); ?>>
                                    <?php echo esc_html( $meta_key ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">
                            <?php esc_html_e( 'Select the order meta key — from your own or a third-party plugin — that stores the Skroutz order code. Uploads are skipped until this is set.', 'oxygen' ); ?>
                        </p>
                        <?php if ( ! $order_code_meta_key ) : ?>
                            <p class="description" style="color:#c62828;font-style:normal;">
                                <?php esc_html_e( 'Not configured — no invoices will be uploaded to Skroutz.', 'oxygen' ); ?>
                            </p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="skroutz_max_retries">
                            <?php esc_html_e( 'Maximum Retries', 'oxygen' ); ?>
                        </label>
                    </th>
                    <td>
                        <input type="number"
                               id="skroutz_max_retries"
                               name="skroutz_max_retries"
                               class="skroutz-input-short"
                               value="<?php echo esc_attr( $max_retries ); ?>"
                               min="1" max="10">
                        <p class="description">
                            <?php esc_html_e( 'How many times to retry failed uploads before marking them as permanently failed (1-10).', 'oxygen' ); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>

        <!-- ── Maintenance ── -->
        <div class="skroutz-settings-section">
            <h2 class="skroutz-section-title"><?php esc_html_e( 'Maintenance', 'oxygen' ); ?></h2>

            <table class="form-table skroutz-form-table">
                <tr>
                    <th scope="row">
                        <label for="skroutz_cleanup_days">
                            <?php esc_html_e( 'Cleanup After Days', 'oxygen' ); ?>
                        </label>
                    </th>
                    <td>
                        <input type="number"
                               id="skroutz_cleanup_days"
                               name="skroutz_cleanup_days"
                               class="skroutz-input-short"
                               value="<?php echo esc_attr( $cleanup_days ); ?>"
                               min="1" max="365">
                        <p class="description">
                            <?php esc_html_e( 'Delete completed queue items and local PDF files after this many days (1-365).', 'oxygen' ); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Actions -->
        <div class="skroutz-settings-actions">
            <?php submit_button( __( 'Save Settings', 'oxygen' ), 'primary', 'submit', false ); ?>
            <!--            <a href="--><?php //echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_test_api' ), 'skroutz_test_api' ) ); ?><!--"-->
            <!--               class="button button-secondary skroutz-test-api-btn">-->
            <!--                <span class="dashicons dashicons-edit-large"></span>-->
            <!--                --><?php //esc_html_e( 'Test API Connection', 'oxygen' ); ?>
            <!--            </a>-->
            <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=skroutz_download_log' ), 'skroutz_download_log' ) ); ?>"
               class="button button-secondary">
                <span class="dashicons dashicons-download"></span>
                <?php esc_html_e( 'Download Log File', 'oxygen' ); ?>
            </a>
            <a href="<?php echo esc_url( plugins_url( 'docs/skroutz-uploader-manual.html', dirname( __FILE__ ) ) ); ?>"
               class="button button-secondary"
               target="_blank">
                <span class="dashicons dashicons-book"></span>
                <?php esc_html_e( 'User Manual', 'oxygen' ); ?>
            </a>
        </div>

    </form>

    <?php
}

// ─────────────────────────────────────────────
//  Shared styles
// ─────────────────────────────────────────────
function skroutz_print_styles() {
    ?>
    <style>
        /* ── Wrap & title ── */
        .skroutz-wrap { color: #333; }
        .skroutz-page-title {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
        }
        .skroutz-page-title .dashicons { font-size: 26px; width: 26px; height: 26px; }

        /* ── Tabs ── */
        .skroutz-tabs { margin-bottom: 20px; }
        .skroutz-tabs .nav-tab {
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .skroutz-tabs .nav-tab .dashicons { font-size: 15px; width: 15px; height: 15px; }

        /* ── Notice ── */
        .skroutz-notice { margin: 0 0 16px; }

        /* ── Stat cards ── */
        .skroutz-stats {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 24px;
        }
        .skroutz-stat-card {
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
            padding: 20px 28px;
            flex: 1 1 120px;
            box-shadow: 0 1px 3px rgba(0,0,0,.06);
        }
        .skroutz-stat-card .stat-number {
            font-size: 2.4em;
            font-weight: 700;
            line-height: 1;
            margin-bottom: 6px;
        }
        .skroutz-stat-card .stat-label {
            font-size: .72em;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #888;
        }
        .stat-blue   { color: #1565c0; }
        .stat-orange { color: #e65100; }
        .stat-cyan   { color: #0097a7; }
        .stat-green  { color: #2e7d32; }
        .stat-purple { color: #6a1b9a; }
        .stat-red    { color: #c62828; }
        .stat-yellow { color: #f57f17; }

        /* ── Mid row ── */
        .skroutz-mid-row {
            display: flex;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 24px;
        }
        .skroutz-panel {
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
            padding: 24px;
            box-shadow: 0 1px 3px rgba(0,0,0,.06);
        }
        .skroutz-panel-left  { flex: 1 1 320px; }
        .skroutz-panel-right { flex: 1 1 320px; }
        .skroutz-panel h2 {
            margin: 0 0 18px;
            font-size: 1.1em;
            font-weight: 600;
            color: #111;
            padding: 0;
            border: 0;
        }

        /* ── Config status items ── */
        .config-status-item {
            display: flex;
            align-items: center;
            gap: 10px;
            background: #e8f5e9;
            border-left: 4px solid #43a047;
            border-radius: 3px;
            padding: 10px 14px;
            margin-bottom: 10px;
            font-size: .9em;
            color: #1b5e20;
        }
        .config-status-item .dashicons { color: #43a047; font-size: 18px; width: 18px; height: 18px; }
        .config-status-item.error { background: #ffebee; border-color: #e53935; color: #b71c1c; }
        .config-status-item.error .dashicons { color: #e53935; }

        /* ── Quick actions ── */
        .quick-actions-list { display: flex; flex-direction: column; gap: 10px; }
        .quick-action-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px;
            background: #fff;
            border: 1px solid #c8d8e8;
            border-radius: 4px;
            color: #1565c0;
            font-size: .9em;
            cursor: pointer;
            text-decoration: none;
            transition: background .15s;
        }
        .quick-action-btn:hover { background: #f0f6ff; color: #0d47a1; border-color: #90bce8; }
        .quick-action-btn .dashicons { font-size: 16px; width: 16px; height: 16px; }

        /* ── Activity table ── */
        .skroutz-activity {
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
            padding: 24px;
            box-shadow: 0 1px 3px rgba(0,0,0,.06);
        }
        .skroutz-activity h2 {
            margin: 0 0 16px;
            font-size: 1.1em;
            font-weight: 600;
            color: #111;
            padding: 0;
            border: 0;
        }

        /* ── Settings ── */
        .skroutz-settings-section {
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
            padding: 0 24px 24px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,.06);
        }
        .skroutz-section-title {
            font-size: 1em;
            font-weight: 600;
            color: #111;
            margin: 0 -24px 20px;
            padding: 16px 24px;
            border-bottom: 1px solid #e8e8e8;
        }
        .skroutz-form-table th {
            width: 220px;
            padding: 18px 10px 18px 0;
            font-weight: 600;
            vertical-align: top;
        }
        .skroutz-form-table td { padding: 14px 10px; }
        .skroutz-input {
            width: 100%;
            max-width: 500px;
            padding: 8px 10px;
            border: 1px solid #c3c4c7;
            border-radius: 3px;
            font-size: .9em;
        }
        .skroutz-input-short {
            width: 160px;
            padding: 8px 10px;
            border: 1px solid #c3c4c7;
            border-radius: 3px;
            font-size: .9em;
        }
        .skroutz-select {
            min-width: 220px;
            padding: 7px 10px;
            border: 1px solid #c3c4c7;
            border-radius: 3px;
            font-size: .9em;
        }
        .skroutz-form-table .description {
            color: #646970;
            font-style: italic;
            margin-top: 6px;
        }
        .skroutz-form-table input[type="checkbox"] { width: 16px; height: 16px; }
        .required { color: #c62828; margin-left: 2px; }

        .skroutz-settings-actions {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-top: 4px;
        }
        .skroutz-test-api-btn {
            display: inline-flex !important;
            align-items: center;
            gap: 6px;
        }
        .skroutz-test-api-btn .dashicons { font-size: 15px; width: 15px; height: 15px; }

        /* ── Footer ── */
        .skroutz-footer {
            margin-top: 28px;
            text-align: center;
            color: #aaa;
            font-size: 14px;
        }
        .skroutz-footer { color: #aaa; }
    </style>
    <?php
}

/**
 * Write a debug message to the WooCommerce log file wc-logs/skroutz-uploader-*.log.
 *
 * @param string $level   WC_Logger level: debug | info | notice | warning | error | critical
 * @param string $message Message to log.
 */
function skroutz_uploader_log( string $level, string $message ): void {
    if ( ! function_exists( 'wc_get_logger' ) ) {
        return;
    }
    wc_get_logger()->log( $level, $message, array( 'source' => 'skroutz-uploader' ) );
}

// ─────────────────────────────────────────────
//  Queue database table
// ─────────────────────────────────────────────

function skroutz_queue_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'skroutz_upload_queue';
}

/**
 * Create (or upgrade) the queue table via dbDelta.
 * Runs only once or when the version changes to avoid unnecessary queries.
 */
function skroutz_queue_maybe_create_table(): void {
    $current_version = '1.0.0';
    if ( get_option( 'skroutz_queue_table_version' ) === $current_version ) {
        return;
    }

    global $wpdb;
    $table           = skroutz_queue_table();
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id                  bigint(20)   NOT NULL AUTO_INCREMENT,
        order_id            bigint(20)   NOT NULL,
        skroutz_order_code  varchar(100) NOT NULL DEFAULT '',
        status              varchar(20)  NOT NULL DEFAULT 'pending',
        attempts            int(11)      NOT NULL DEFAULT 0,
        message             text,
        created_at          datetime     NOT NULL,
        updated_at          datetime     NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY order_id (order_id),
        KEY status (status)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    update_option( 'skroutz_queue_table_version', $current_version );
}
add_action( 'init', 'skroutz_queue_maybe_create_table' );

// ─────────────────────────────────────────────
//  Queue CRUD helpers
// ─────────────────────────────────────────────

/**
 * Add an order to the upload queue (idempotent — skips if already queued).
 */
function skroutz_queue_enqueue( int $order_id ): bool {
    global $wpdb;

    $skroutz_order_code = skroutz_get_order_code( wc_get_order( $order_id ) );
    if ( '' === $skroutz_order_code ) {
        return false;
    }

    $now = current_time( 'mysql' );
    $rows = $wpdb->insert(
            skroutz_queue_table(),
            array(
                    'order_id'           => $order_id,
                    'skroutz_order_code' => (string) $skroutz_order_code,
                    'status'             => 'pending',
                    'attempts'           => 0,
                    'message'            => '',
                    'created_at'         => $now,
                    'updated_at'         => $now,
            ),
            array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
    );
    return (bool) $rows;
}

/**
 * Return counts per status plus a grand total.
 *
 * @return array{ total: int, pending: int, processing: int, completed: int, failed: int, retry: int }
 */
function skroutz_queue_get_stats(): array {
    global $wpdb;
    $table = skroutz_queue_table();
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );

    $stats = array(
            'total'             => 0,
            'pending'           => 0,
            'processing'        => 0,
            'completed'         => 0,
            'failed'            => 0,
            'retry'             => 0,
            'manually_uploaded' => 0,
    );
    foreach ( (array) $rows as $row ) {
        $key = $row['status'];
        if ( isset( $stats[ $key ] ) ) {
            $stats[ $key ] = (int) $row['cnt'];
        }
        $stats['total'] += (int) $row['cnt'];
    }
    return $stats;
}

/**
 * Return the most recent queue rows (newest first) for the dashboard activity table.
 */
function skroutz_queue_get_recent( int $limit = 20 ): array {
    global $wpdb;
    $table = skroutz_queue_table();
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    return (array) $wpdb->get_results(
            $wpdb->prepare(
                    "SELECT * FROM {$table} ORDER BY updated_at DESC LIMIT %d",
                    $limit
            ),
            ARRAY_A
    );
}

/** Delete ALL rows from the queue regardless of status. Returns the number of rows removed. */
function skroutz_queue_clear_all(): int {
    global $wpdb;
    $table  = skroutz_queue_table();
    $result = $wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    return ( false === $result ) ? 0 : (int) $wpdb->rows_affected;
}

/** Delete all rows with status = 'completed'. Returns the number of rows removed. */
function skroutz_queue_clear_completed(): int {
    global $wpdb;
    $result = $wpdb->delete( skroutz_queue_table(), array( 'status' => 'completed' ), array( '%s' ) );
    return (int) $result;
}

/** Reset all failed rows back to pending (attempts = 0) so the worker retries them. Returns the number of rows reset. */
function skroutz_queue_reset_failed(): int {
    global $wpdb;
    $now    = current_time( 'mysql' );
    $result = $wpdb->update(
            skroutz_queue_table(),
            array( 'status' => 'pending', 'attempts' => 0, 'message' => '', 'updated_at' => $now ),
            array( 'status' => 'failed' ),
            array( '%s', '%d', '%s', '%s' ),
            array( '%s' )
    );
    return (int) $result;
}

/** Update a queue row's status, message, and optionally attempt count. */
function skroutz_queue_update_row( int $id, string $status, string $message = '', int $attempts = -1 ): void {
    global $wpdb;
    $data   = array(
            'status'     => $status,
            'message'    => $message,
            'updated_at' => current_time( 'mysql' ),
    );
    $format = array( '%s', '%s', '%s' );
    if ( $attempts >= 0 ) {
        $data['attempts'] = $attempts;
        $format[]         = '%d';
    }
    $wpdb->update( skroutz_queue_table(), $data, array( 'id' => $id ), $format, array( '%d' ) );
}

// ─────────────────────────────────────────────
//  Core upload logic (shared by worker & meta-box handler)
// ─────────────────────────────────────────────

/**
 * Download the Oxygen invoice PDF and upload it to the Skroutz API.
 *
 * @param int    $order_id
 * @param string $api_token
 * @return true|string  true on success, error message string on failure.
 */
function skroutz_do_upload_invoice( int $order_id, string $api_token, $order = null ) {
    skroutz_uploader_log( 'debug', "WC#{$order_id}: starting upload." );

    if ( ! $order ) {
        $order = wc_get_order( $order_id );
    }
    if ( ! $order ) {
        $msg = "WC#{$order_id}: order not found.";
        skroutz_uploader_log( 'error', $msg );
        return $msg;
    }

    $invoice_data = $order->get_meta( '_oxygen_invoice', true );
    if ( empty( $invoice_data ) || empty( $invoice_data['iview_url'] ) ) {
        $msg = "WC#{$order_id}: no invoice data found (_oxygen_invoice meta missing or incomplete).";
        skroutz_uploader_log( 'warning', $msg );
        return "No invoice data for WC#{$order_id}.";
    }

    // Resolve the Skroutz order code stored on the order.
    $meta_key = skroutz_get_order_code_meta_key();
    if ( empty( $meta_key ) ) {
        $msg = "WC#{$order_id}: no Skroutz order code meta key selected in Settings — upload skipped.";
        skroutz_uploader_log( 'error', $msg );
        return $msg;
    }

    $skroutz_order_code = skroutz_get_order_code( $order );
    if ( empty( $skroutz_order_code ) ) {
        $msg = "WC#{$order_id}: meta key '{$meta_key}' is empty — no Skroutz order code.";
        skroutz_uploader_log( 'warning', $msg );
        return $msg;
    }


    $order_ref = "WC#{$order_id} / Skroutz#{$skroutz_order_code}";

    skroutz_uploader_log( 'debug', "{$order_ref}: downloading PDF from Oxygen API (invoice_id={$invoice_data['id']})." );

    // Download PDF from Oxygen API.
    OxygenApi::init();
    $pdf_response = OxygenApi::get_invoice_pdf( $invoice_data['id'], '' );

    if ( is_wp_error( $pdf_response ) ) {
        $msg = 'PDF download failed: ' . $pdf_response->get_error_message();
        skroutz_uploader_log( 'error', "{$order_ref}: {$msg}" );
        return $msg;
    }

    $pdf_body = wp_remote_retrieve_body( $pdf_response );
    if ( empty( $pdf_body ) || strncmp( $pdf_body, '%PDF-', 5 ) !== 0 ) {
        $msg = 'Invalid PDF received from Oxygen API.';
        skroutz_uploader_log( 'error', "{$order_ref}: {$msg}" );
        return $msg;
    }

    skroutz_uploader_log( 'debug', "{$order_ref}: PDF downloaded OK (" . strlen( $pdf_body ) . " bytes)." );
    skroutz_uploader_log( 'debug', "{$order_ref}: uploading to Skroutz." );

    // Save to a temp file so CURLFile can attach it.
    $tmp_file = wp_tempnam( 'skroutz_invoice_' . $order_id . '.pdf' );
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    file_put_contents( $tmp_file, $pdf_body );

    $ch = curl_init( skroutz_get_api_base_url() . '/merchants/ecommerce/orders/' . rawurlencode( $skroutz_order_code ) . '/invoices' );
    curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => array(
                    'invoice_file' => new CURLFile( $tmp_file, 'application/pdf', 'invoice.pdf' ),
            ),
            CURLOPT_HTTPHEADER     => array(
                    'Authorization: Bearer ' . $api_token,
                    'Accept: application/vnd.skroutz+json; version=3.0',
            ),
    ) );

    $response_body = curl_exec( $ch );
    $http_code     = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    $curl_error    = curl_error( $ch );
    curl_close( $ch );
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
    @unlink( $tmp_file );

    skroutz_uploader_log( 'debug', "{$order_ref}: Skroutz API responded HTTP {$http_code}." );

    if ( $curl_error ) {
        $msg = 'cURL error: ' . $curl_error;
        skroutz_uploader_log( 'error', "{$order_ref}: {$msg}" );
        return $msg;
    }

    if ( $http_code >= 200 && $http_code < 300 ) {
        $order->update_meta_data( '_skroutz_invoice_uploaded', current_time( 'mysql' ) );
        $order->save();
        skroutz_uploader_log( 'info', "{$order_ref}: invoice uploaded successfully to Skroutz." );
        return true;
    }

    $decoded  = json_decode( $response_body, true );
    $messages = array();
    if ( isset( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
        foreach ( $decoded['errors'] as $err ) {
            if ( ! empty( $err['messages'] ) && is_array( $err['messages'] ) ) {
                foreach ( $err['messages'] as $msg ) {
                    $messages[] = $msg;
                }
            }
        }
    }
    $error_text = ! empty( $messages ) ? implode( ', ', $messages ) : wp_strip_all_tags( $response_body );
    $final_msg  = sprintf( 'HTTP %d: %s', $http_code, $error_text );

    skroutz_uploader_log( 'error', "{$order_ref}: upload failed — {$final_msg}" );

    return $final_msg;
}

// ─────────────────────────────────────────────
//  Queue worker
// ─────────────────────────────────────────────

/**
 * Process up to $batch_size pending/retry queue items.
 * Called by the WP-Cron hook and by the "Process Queue Now" quick action.
 *
 * Flow per item:
 *   pending/retry → processing → completed | retry | failed
 *
 * @param int $batch_size Maximum number of items to process in one run.
 * @return array{ processed: int, errors: int, total: int }
 */
function skroutz_queue_run_worker( int $batch_size = 10 ): array {
    global $wpdb;
    $table = skroutz_queue_table();

    $max_retries = (int) skroutz_get_option( 'max_retries', 3 );
    $api_token   = skroutz_get_option( 'api_token' );

    if ( empty( $api_token ) ) {
        skroutz_uploader_log( 'info', 'Queue worker: API token not configured — aborting.' );
        skroutz_uploader_log( 'error', 'Queue worker: API token not configured — aborting.' );
        return array( 'processed' => 0, 'errors' => 0, 'total' => 0 );
    }

    // Fetch the next batch ordered by creation date (oldest first).
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $items = $wpdb->get_results(
            $wpdb->prepare(
                    "SELECT * FROM {$table}
             WHERE status IN ('pending','retry')
             ORDER BY created_at ASC
             LIMIT %d",
                    $batch_size
            ),
            ARRAY_A
    );

    // Pre-fetch orders to avoid N+1 queries.
    $order_ids = wp_list_pluck( (array) $items, 'order_id' );
    $orders_map = array();
    if ( ! empty( $order_ids ) ) {
        // 'post__in' is honoured by both the CPT and HPOS order stores; 'include' is silently ignored
        // and would load every order in the shop.
        $fetched_orders = wc_get_orders( array( 'post__in' => array_map( 'intval', $order_ids ), 'limit' => count( $order_ids ) ) );
        foreach ( $fetched_orders as $o ) {
            $orders_map[ $o->get_id() ] = $o;
        }
    }

    $total = count( (array) $items );
    skroutz_uploader_log( 'info', "Queue worker started — found {$total} item(s) to process (batch_size={$batch_size}, max_retries={$max_retries})." );

    if ( 0 === $total ) {
        skroutz_uploader_log( 'debug', 'Queue worker: nothing to do, exiting.' );
        return array( 'processed' => 0, 'errors' => 0, 'total' => 0 );
    }

    $processed = 0;
    $errors    = 0;

    foreach ( (array) $items as $item ) {
        $id                 = (int) $item['id'];
        $order_id           = (int) $item['order_id'];
        $skroutz_order_code = ! empty( $item['skroutz_order_code'] ) ? $item['skroutz_order_code'] : 'n/a';
        $attempts           = (int) $item['attempts'] + 1;
        $order_ref          = "WC#{$order_id} / Skroutz#{$skroutz_order_code}";

        skroutz_uploader_log( 'debug', "Queue item #{$id} — {$order_ref}, attempt {$attempts}/{$max_retries}: starting." );

        // Mark as in-progress so concurrent workers skip this row.
        skroutz_queue_update_row( $id, 'processing', 'Processing…', $attempts );

        $order = isset( $orders_map[ $order_id ] ) ? $orders_map[ $order_id ] : null;
        $result = skroutz_do_upload_invoice( $order_id, $api_token, $order );

        if ( true === $result ) {
            skroutz_queue_update_row( $id, 'completed', 'Uploaded successfully.', $attempts );
            skroutz_uploader_log( 'info', "Queue worker: {$order_ref} → completed (attempt {$attempts})" );
            skroutz_uploader_log( 'info', "Queue item #{$id} — {$order_ref}: completed on attempt {$attempts}." );
            $processed++;
        } else {
            $error_msg = is_string( $result ) ? $result : 'Upload failed.';
            if ( $attempts >= $max_retries ) {
                skroutz_queue_update_row( $id, 'failed', $error_msg, $attempts );
                skroutz_uploader_log( 'info', "Queue worker: {$order_ref} → failed after {$attempts} attempts: {$error_msg}" );
                skroutz_uploader_log( 'error', "Queue item #{$id} — {$order_ref}: permanently failed after {$attempts} attempt(s) — {$error_msg}" );
            } else {
                skroutz_queue_update_row( $id, 'retry', $error_msg, $attempts );
                skroutz_uploader_log( 'info', "Queue worker: {$order_ref} → retry (attempt {$attempts}): {$error_msg}" );
                skroutz_uploader_log( 'warning', "Queue item #{$id} — {$order_ref}: will retry (attempt {$attempts}/{$max_retries}) — {$error_msg}" );
            }
            $errors++;
        }
    }

    skroutz_uploader_log( 'info', "Queue worker finished — processed: {$processed}, errors: {$errors}, total: {$total}." );

    return array( 'processed' => $processed, 'errors' => $errors, 'total' => $total );
}

// Attach worker to the existing WP-Cron event.
add_action( SKROUTZ_CRON_HOOK, function () {
    skroutz_uploader_log( 'info', 'Cron event fired (oxygen_skroutz_cron_hook) — launching queue worker.' );
    $result = skroutz_queue_run_worker( 20 );
    skroutz_uploader_log( 'info', sprintf(
            'Cron event complete — processed: %d, errors: %d, total: %d.',
            $result['processed'],
            $result['errors'],
            $result['total']
    ) );
} );

// ─────────────────────────────────────────────
//  Cron scheduling
// ─────────────────────────────────────────────

/**
 * Recurrence used for the queue-worker event.
 * Filterable so a site can switch to a custom interval registered via `cron_schedules`.
 *
 * @return string
 */
function skroutz_cron_recurrence() {
    return (string) apply_filters( 'skroutz_cron_recurrence', 'hourly' );
}

/**
 * Whether the Skroutz uploader feature is switched on.
 *
 * @return bool
 */
function skroutz_cron_is_enabled() {
    return 'yes' === get_option( 'oxygen_skroutz_uploader_enabled' );
}

/**
 * Schedule the queue-worker event.
 *
 * @param bool $force Clear any existing event and schedule a fresh one.
 * @return int Timestamp of the next run, or 0 if scheduling failed.
 */
function skroutz_cron_schedule( $force = false ) {
    $existing = wp_next_scheduled( SKROUTZ_CRON_HOOK );

    if ( $existing && ! $force ) {
        return $existing;
    }

    if ( $force ) {
        wp_clear_scheduled_hook( SKROUTZ_CRON_HOOK );
    }

    $recurrence = skroutz_cron_recurrence();

    if ( false === wp_schedule_event( time(), $recurrence, SKROUTZ_CRON_HOOK ) ) {
        skroutz_uploader_log( 'error', "Failed to schedule cron event (oxygen_skroutz_cron_hook, recurrence={$recurrence})." );
        return 0;
    }

    $next = (int) wp_next_scheduled( SKROUTZ_CRON_HOOK );
    skroutz_uploader_log( 'info', sprintf(
            'Cron event scheduled (oxygen_skroutz_cron_hook, recurrence=%s, next run %s).',
            $recurrence,
            $next ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i:s' ) : 'unknown'
    ) );

    return $next;
}

/**
 * Remove the queue-worker event, including any duplicate entries.
 *
 * @return void
 */
function skroutz_cron_unschedule() {
    if ( ! wp_next_scheduled( SKROUTZ_CRON_HOOK ) ) {
        return;
    }
    wp_clear_scheduled_hook( SKROUTZ_CRON_HOOK );
    skroutz_uploader_log( 'info', 'Cron event unscheduled (oxygen_skroutz_cron_hook).' );
}

/**
 * Keep the scheduled event in sync with the feature toggle.
 *
 * @param bool $enabled Whether the feature is enabled.
 * @return void
 */
function skroutz_cron_sync( $enabled ) {
    if ( $enabled ) {
        skroutz_cron_schedule();
    } else {
        skroutz_cron_unschedule();
    }
}

/**
 * Initializer — runs on every request and schedules the event if it is missing.
 * This is what bootstraps the cron on a fresh install and self-heals it if the
 * event is lost (cron table wiped, event manually deleted, feature re-enabled…).
 *
 * @return void
 */
function skroutz_cron_init() {
    skroutz_cron_sync( skroutz_cron_is_enabled() );
}
add_action( 'init', 'skroutz_cron_init', 20 );

/**
 * React immediately when the feature toggle is saved.
 * `add_option_{$option}` and `update_option_{$option}` pass different arguments,
 * hence the two callbacks.
 */
function skroutz_cron_on_option_added( $option, $value ) {
    skroutz_cron_sync( 'yes' === $value );
}
add_action( 'add_option_oxygen_skroutz_uploader_enabled', 'skroutz_cron_on_option_added', 10, 2 );

function skroutz_cron_on_option_updated( $old_value, $value ) {
    skroutz_cron_sync( 'yes' === $value );
}
add_action( 'update_option_oxygen_skroutz_uploader_enabled', 'skroutz_cron_on_option_updated', 10, 2 );

/**
 * Schedule on plugin activation and clean up on deactivation, so we never leave
 * an orphan event behind in the WP-Cron table.
 */
if ( defined( 'OXYGEN_PLUGIN_FILE' ) ) {
    register_activation_hook( OXYGEN_PLUGIN_FILE, 'skroutz_cron_init' );
    register_deactivation_hook( OXYGEN_PLUGIN_FILE, 'skroutz_cron_unschedule' );
}