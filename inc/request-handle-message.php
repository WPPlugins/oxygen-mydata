<?php
/**
 * Request Handle Message for Oxygen Payment
 *
 * @package Oxygen Payments
 * @version 3.0.2
 * @author Oxygen
 * @since 1.0.0
 *
 * This file handle oxygen payment response and returns a response status.
 * It is loaded by the plugin and served through admin-ajax.php
 * (action: oxygen_handle_card_payment_message), never requested directly.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX endpoint called by custom_payment.js after the card iframe reports success.
 *
 * Verifies the nonce and the order key, asks the Oxygen API whether the payment
 * is paid and, if so, completes the order.
 *
 * @return void
 */
function oxygen_handle_card_payment_message() {

	OxygenHelperFunctions::debug( array( '[card-payment] ===== request-handle-message entered =====' ), 'info' );

	$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
	$order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';

	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'oxygen_card_payment_' . $order_id ) ) {
		OxygenHelperFunctions::debug( array( '[card-payment] invalid nonce - aborting' ), 'warning' );

		wp_send_json( array( 'status' => 'invalid_nonce' ), 403 );
	}

	if ( empty( $_POST['payment_id'] ) ) {
		OxygenHelperFunctions::debug( array( '[card-payment] no payment_id in POST - aborting' ), 'warning' );

		wp_send_json( array( 'status' => 'given payment id is null' ), 400 );
	}

	$payment_id = sanitize_key( wp_unslash( $_POST['payment_id'] ) );

	OxygenHelperFunctions::debug( array( '[card-payment] payment_id from POST: ' . $payment_id ), 'info' );

	$my_order = wc_get_order( $order_id );

	if ( ! $my_order || ! hash_equals( $my_order->get_order_key(), $order_key ) ) {
		OxygenHelperFunctions::debug( array( '[card-payment] order not found or order key mismatch for order ' . $order_id ), 'error' );

		wp_send_json( array( 'status' => 'invalid_order' ), 404 );
	}

	/* The payment id must be the one created for this order, so a paid payment cannot be replayed against another order. */
	$stored_payment_id = (string) $my_order->get_meta( '_oxygen_payment_id', true );
	if ( '' !== $stored_payment_id && sanitize_key( $stored_payment_id ) !== $payment_id ) {
		OxygenHelperFunctions::debug( array( '[card-payment] payment_id does not belong to order ' . $order_id ), 'error' );

		wp_send_json( array( 'status' => 'invalid_payment' ), 403 );
	}

	/* Already completed (double click / repeated postMessage): just send the customer to the thank-you page. */
	if ( ! $my_order->needs_payment() ) {
		wp_send_json(
			array(
				'status'   => 'is_paid',
				'redirect' => $my_order->get_checkout_order_received_url(),
			)
		);
	}

	$api_key         = OxygenHelperFunctions::get_option( 'oxygen_api_key' );
	$selected_status = OxygenHelperFunctions::get_option( 'oxygen_payment_order_status', 'wc-processing' );
	$api_url         = return_api_url_by_status();

	$endpoint = $api_url . '/oxygen-payments/' . rawurlencode( $payment_id );

	$api_headers = array(
		'Authorization' => 'Bearer ' . $api_key,
		'Accept'        => 'application/json',
	);

	$options = array(
		'headers'   => $api_headers, // TLS certificate is verified (WP default) so the API key cannot be intercepted.
	);

	OxygenHelperFunctions::debug( array( '[card-payment] GET ' . $endpoint ), 'info' );

	$response_from_api = wp_remote_get( $endpoint, $options );

	if ( is_wp_error( $response_from_api ) ) {
		$error_message = $response_from_api->get_error_message();

		OxygenHelperFunctions::debug( array( '[card-payment] wp_remote_get failed: ' . $error_message ), 'error' );

		wp_send_json(
			array(
				'status'        => 'error',
				'error_message' => $error_message,
			)
		);
	}

	OxygenHelperFunctions::debug(
		array( '[card-payment] API HTTP code: ' . wp_remote_retrieve_response_code( $response_from_api ) ),
		'info'
	);

	$data = wp_remote_retrieve_body( $response_from_api );

	if ( empty( $data ) ) {
		OxygenHelperFunctions::debug( array( '[card-payment] API returned an empty body' ), 'error' );

		wp_send_json( array( 'status' => 'null_data' ) );
	}

	$array_data     = json_decode( $data, true );
	$is_paid        = ! empty( $array_data['is_paid'] );
	$has_receipt_id = ! empty( $array_data['receipt']['id'] ) ? $array_data['receipt']['id'] : ''; /* payment ref id */

	OxygenHelperFunctions::debug(
		array(
			'[card-payment] decoded API payload',
			$array_data,
			'[card-payment] is_paid: ' . var_export( $is_paid, true ),
			'[card-payment] receipt id: ' . var_export( $has_receipt_id, true ),
			'[card-payment] order_id from request: ' . var_export( $order_id, true ),
			'[card-payment] order status before payment_complete: ' . $my_order->get_status(),
		),
		'info'
	);

	if ( ! $is_paid ) {

		/*
		 * Record the failure as 0, never as false: WordPress stores a boolean
		 * false as an empty string, which oxygen_payments_details_global cannot
		 * tell apart from "no card payment was ever attempted".
		 */
		$my_order->update_meta_data( 'everypay_card_payment_status', 0 );
		$my_order->save();

		OxygenHelperFunctions::debug(
			array( '[card-payment] NOT PAID - everypay_card_payment_status set to 0 for order ' . var_export( $order_id, true ) ),
			'warning'
		);

		wp_send_json( array( 'status' => 'not_paid' ) );
	}

	$my_order->payment_complete();
	$my_order->update_status( 'wc-processing' );
	$my_order->update_meta_data( 'everypay_card_payment_status', 1 );

	if ( ! empty( $has_receipt_id ) ) {
		$my_order->update_meta_data( '_oxygen_has_receipt_id', sanitize_text_field( $has_receipt_id ) );
	}

	if ( ! empty( $selected_status ) ) {
		$my_order->update_status( $selected_status );
	}
	$my_order->save();

	$thankyou = $my_order->get_checkout_order_received_url();

	OxygenHelperFunctions::debug(
		array(
			'[card-payment] order status after status updates: ' . $my_order->get_status(),
			'[card-payment] redirect returned to JS: ' . $thankyou,
		),
		'info'
	);

	wp_send_json(
		array(
			'status'   => 'is_paid',
			'redirect' => $thankyou,
		)
	);
}

add_action( 'wp_ajax_oxygen_handle_card_payment_message', 'oxygen_handle_card_payment_message' );
add_action( 'wp_ajax_nopriv_oxygen_handle_card_payment_message', 'oxygen_handle_card_payment_message' );
