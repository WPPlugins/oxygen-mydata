<?php
// EveryPay IRIS callback handler for WooCommerce (no external dependencies)
// Logs only via WooCommerce logger and updates order status/notes.

// Bootstrap WordPress if needed (when called directly)
if ( ! defined( 'ABSPATH' ) ) {
    // This file sits at: wp-content/plugins/oxygen-mydata/inc/everypay-iris-callback.php
    $wp_load = dirname( __FILE__, 5 ) . '/wp-load.php';
    if ( file_exists( $wp_load ) ) {
        require_once $wp_load;
    } else {
        http_response_code( 500 );
        echo 'WP bootstrap not found';
        exit;
    }
}

header( 'Content-Type: text/plain; charset=utf-8' );

// Get all arguments
$post_data = array();

if ( ! empty( $_POST ) ) {
    $post_data = $_POST;
} else {
    http_response_code( 400 );
    $logger = wc_get_logger();
    $logger->info( 'Iris post data are empty', array( 'source' => 'oxygen-iris' ) );
    exit;
}

$order_id   = isset( $_GET['order_id'] ) ? sanitize_text_field( wp_unslash( $_GET['order_id'] ) ) : '';
$payment_id = isset( $_GET['payment_id'] ) ? sanitize_text_field( wp_unslash( $_GET['payment_id'] ) ) : '';

$md    = $post_data['md'] ?? '';
$token = $post_data['token'] ?? '';
$hash  = $post_data['hash'] ?? '';

// If order_id is null, return to thank you page and exit
if ( empty( $order_id ) ) {
    $thankyou_url = wc_get_page_permalink( 'checkout' );
    wp_safe_redirect( $thankyou_url, 303 );
    exit;
}

$order = wc_get_order( absint( $order_id ) );

if ( ! $order ) {
    $thankyou_url = wc_get_page_permalink( 'checkout' );
    wp_safe_redirect( $thankyou_url, 303 );
    exit;
}

$callback_url = rest_url( 'oxygen-payments/v1/everypay-status' );

// Call send_iris_callback with all arguments
$iris_response = OxygenApi::send_iris_callback( $payment_id, $token, $hash, $md, $order_id, $callback_url );

if ( function_exists( 'wc_get_logger' ) ) {
    $logger = wc_get_logger();
    $logger->info( 'IRIS callback response: ' . print_r( $iris_response, true ), array( 'source' => 'oxygen-iris' ) );
}

OxygenHelperFunctions::debug( array( 'send_iris_callback response', $iris_response ?? '' ), 'info' );

// Reload the order: the everypay-status REST callback may have updated it while send_iris_callback was running
$order = wc_get_order( absint( $order_id ) );

// Check if response indicates success
$is_success = false;
if ( is_array( $iris_response ) ) {
    if ( isset( $iris_response['status'] ) && $iris_response['status'] === 'success_payment' ) {
        $is_success = true;
    }
    if ( isset( $iris_response['error'] ) && $iris_response['error'] === true ) {
        $is_success = false;
    }
}

// Get selected order status
$selected_status = OxygenHelperFunctions::get_option( 'oxygen_payment_order_status', 'wc-processing' );

// Check if everypay_payment exists, oxygen_payment exists, and status is success_payment
if ( is_array( $iris_response ) &&
     ! empty( $iris_response['everypay_payment'] ) &&
     ! empty( $iris_response['oxygen_payment'] ) &&
     isset( $iris_response['status'] ) &&
     $iris_response['status'] === 'success_payment' ) {

    $order->add_order_note( 'IRIS payment verified successfully.' );
    OxygenHelperFunctions::debug( array( 'Payment successful, processing order' ), 'info' );

    // Set meta field for successful IRIS payment
    $order->update_meta_data('everypay_iris_payment_status', true);

    $logger = wc_get_logger();

    // Set meta field for transfer status if EveryPay payment already contains a transfer
    if ($order->get_payment_method() !== 'oxygen_payment') {
        $logger->info('Error: Order not paid with Oxygen Payments', ['source' => 'oxygen-transfer']);
        return new WP_REST_Response(['error' => 'Order not eligible'], 403);
    }

    $oxygen_payment = $iris_response['oxygen_payment'];

    if ( ! empty( $iris_response['everypay_payment']['transfers'][0] ) ) {

        $order->update_meta_data('everypay_transfer_status', 1);

        // Log only the needed fields, sanitized (no raw body: avoids personal data & log injection)
        $log_entry = sprintf(
            "Successful transfer for order:  %s and oxygen payment id: %s",
            $order_id,
            is_array($oxygen_payment) ? sanitize_text_field((string) ($oxygen_payment['id'] ?? '-')) : '-'
        );
        $order->add_order_note('Successful transfer iris payment.');

    }else{

        $order->update_meta_data('everypay_transfer_status', 0);

        $log_entry = sprintf(
            "Failed transfer for order:  %s and oxygen payment id: %s",
            $order_id,
            is_array($oxygen_payment) ? sanitize_text_field((string) ($oxygen_payment['id'] ?? '-')) : '-'
        );

        $order->add_order_note('Transfer failed iris payment.');
    }
    $logger->info($log_entry, ['source' => 'oxygen-transfer']);
    $order->save();

	$iris_payment_status = $order->get_meta(
		'everypay_iris_payment_status',
		true
	);

    if ( function_exists( 'wc_get_logger' ) ) {
        $logger = wc_get_logger();
        $logger->debug('everypay_iris_payment_status is ' . $iris_payment_status, ['source' => 'oxygen-transfer']);
        $logger->debug('everypay_transfer_status is (callback) - ' . wc_get_order( $order->get_id() )->get_meta( 'everypay_transfer_status', true ), ['source' => 'oxygen-transfer']);
        $logger->debug('everypay_transfer_status is (callback0) -' . $order->get_meta( 'everypay_transfer_status', true ), ['source' => 'oxygen-transfer']);
    }

    // Mark order as completed
    if ( ! $order->is_paid() ) {
        $order->payment_complete();
    }

    // Update order status to selected status
    if ( ! empty( $selected_status ) ) {
        $order->update_status( $selected_status );
    }

    // Reload the order: the invoice is created on status change (OxygenOrder::create_invoice) on a separate
    // order instance, so this $order still holds the meta loaded before the invoice was saved.
    $order = wc_get_order( $order->get_id() );

    // Get invoice from order metadata
    $invoice_data = $order->get_meta( '_oxygen_invoice', true );

    OxygenHelperFunctions::debug( array( 'Invoice data after payment', $invoice_data ?? '' ), 'info' );

    // Extract receipt ID from invoice (receipt is an array with index 0)
    $receipt_id = '';
    if ( is_array( $invoice_data ) && isset( $invoice_data['receipt'][0]['id'] ) ) {
        $receipt_id = $invoice_data['receipt'][0]['id'];
    }

    // Store receipt ID in order meta
    if ( ! empty( $receipt_id ) ) {
		$order->update_meta_data(
			'_oxygen_has_receipt_id',
			sanitize_text_field($receipt_id)
		);

		$order->save();
        $order->add_order_note( 'Receipt ID stored: ' . $receipt_id );
    }

    // Send payment update notification with payment_id and invoice_id
    if ( is_array( $invoice_data ) && isset( $invoice_data['id'] ) ) {
        $payment_update_data = array(
            'payment_id' => $payment_id,
            'invoice_id' => $invoice_data['id'],
        );

        $payment_update_response = OxygenApi::payment_update( $payment_id, $payment_update_data );

        if ( function_exists( 'wc_get_logger' ) ) {
            $logger = wc_get_logger();
            $logger->info( 'Payment update response: ' . print_r( $payment_update_response, true ), array( 'source' => 'oxygen-iris' ) );
        }

        OxygenHelperFunctions::debug( array( 'payment_update response', $payment_update_response ?? '' ), 'info' );

        // Check if payment update failed
        if ( is_array( $payment_update_response ) && ( isset( $payment_update_response['error'] ) || isset( $payment_update_response['status'] ) && $payment_update_response['status'] === 'error' ) ) {
            // Extract error message
            $error_message = '';
            if ( isset( $payment_update_response['message'] ) ) {
                $error_message = $payment_update_response['message'];
            } elseif ( isset( $payment_update_response['body'] ) ) {
                $error_message = $payment_update_response['body'];
            } else {
                $error_message = 'Payment update failed';
            }

            // Mark order as failed
            $order->update_status( 'failed', 'Payment update failed: ' . $error_message );
            $order->add_order_note( 'Payment update error: ' . $error_message );

            // Add error notice for customer
            wc_add_notice( __( 'Payment failed: ', 'oxygen-woocommerce' ) . $error_message, 'error' );

            if ( function_exists( 'wc_get_logger' ) ) {
                $logger = wc_get_logger();
                $logger->error( 'Payment update failed: ' . $error_message, array( 'source' => 'oxygen-iris' ) );
            }

            // Redirect to checkout page with error
            $checkout_url = wc_get_checkout_url();
            wp_safe_redirect( $checkout_url, 303 );
            exit;
        }
    }

    $thankyou_url = $order->get_checkout_order_received_url();
    wp_safe_redirect( $thankyou_url, 303 );
    exit;
}

// Return to thank you page and exit
$thankyou_url = $order->get_checkout_order_received_url();
wp_safe_redirect( $thankyou_url, 303 );
exit;


