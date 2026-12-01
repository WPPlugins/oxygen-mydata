/**
 * Oxygen Payment Js code for handling modal windows of payment
 *
 * @package Oxygen Payments
 * @version 3.0.2
 * @author Oxygen
 * @since 1.0.0
 *
 * This file handle oxygen payment window
 */

/* global oxygen_payment_request, MyLocalizedText */

jQuery( document ).ready(
	function ( $ ) {

		$.blockUI(
			{
				message: '',
				css: {
					border: 'none',
					padding: '15px',
					backgroundColor: '#000',
					opacity: 0.5,
					color: '#fff'
				}
			}
		);

		const $modal = $('#openOxyPayment');

		// Move modal outside WooCommerce checkout
		if (!$modal.parent().is('body')) {
			$modal.appendTo('body');
		}

		// Desktop and mobile views both live inside #openOxyPayment; CSS hides .full_cover_desktop on mobile.
		$( "#openOxyPayment" ).show();
		if (window.matchMedia( '(max-width: 800px)' ).matches) {
			$( '.full_cover_mobile' ).show();
			$.unblockUI();
		}

		$( ".close_payment" ).click(
			function () {
				$( "#openOxyPayment" ).hide();
				$( ".full_cover_mobile" ).hide();

				$.unblockUI();
			}
		);

		// Order details toggle functionality
		$( ".order-details-toggle" ).click(
			function () {
				const content = $( ".order-details-content" );
				const icon = $( ".toggle-icon" );

				if ( content.is( ":visible" ) ) {
					content.slideUp( 300 );
					icon.text( "▼" );
				} else {
					content.slideDown( 300 );
					icon.text( "▲" );
				}
			}
		);

		function makeRequest(code,payment_id) {

			$.ajax(
				{
					url: oxygen_payment_request.url,
					data: {
						action: oxygen_payment_request.action,
						_wpnonce: oxygen_payment_request.nonce,
						order_id: oxygen_payment_request.order_id,
						order_key: oxygen_payment_request.order_key,
						code: code,
						payment_id: payment_id
					},
					type: 'POST',
					dataType: 'json',
					beforeSend: function () {
						$( 'body' ).css( {"pointer-events":"none"},{"overflow":"hidden"} );
						$( '.overlay_loader' ).show();
						$( '.response_payment' ).empty().append( MyLocalizedText.do_not_refresh_page );
					},
					success: function (parsed) {
						if (parsed !== '' && parsed !== null) {
							if (parsed['status'] === 'is_paid' && parsed['redirect'] !== '') {
								let redirection_link = parsed['redirect'];
								var value            = redirection_link.substring( redirection_link.lastIndexOf( '&' ) + 1 );
								redirection_link     = redirection_link.replace( '&' + value, "" );
								window.location.replace( redirection_link );

							} else {
								$( '.response_payment' ).empty().append( MyLocalizedText.failed_oxygen_payment );
								window.location.replace( window.location.origin );
							}
						}
					},
					error: function () {
						$( '.response_payment' ).empty().append( MyLocalizedText.failed_oxygen_payment );
						window.location.replace( window.location.origin );
					}
				}
			);

		}

		function handleMessage(event) {

			let data = event.data;
			if (typeof data === 'string') {
				try { data = JSON.parse(data); } catch (e) {
					return;
				}
			}
			if (!data || typeof data !== 'object') return;

			// 4) If your child posts a typed message like { type: 'customPayClicked', payload: {...} }
			if (data.type === 'customPayClicked') {
				// console.log('Custom pay button clicked in iframe');
				$('.payment-container').hide();
				$('.pay_title').css('padding-top', '24px');
			}

			if (data.type === 'validation_error') {
				$('.payment-container').show();
			}
			// 5) Backward-compatible path if you also receive payment results with { code, id }
			const code = data.code;
			const payment_id = data.id;

			if (code === 200) {
				makeRequest(code, payment_id);
			}
		}

		window.addEventListener( 'message', handleMessage, false );

	}
);
