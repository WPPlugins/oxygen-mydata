jQuery( document ).ready( function ( $ ) {

	var $csvInput = $( '#oxygen_transport_csv' );
	var $listWrap = $( '#oxygen-transport-list-wrap' );
	var $errorDiv = $( '#oxygen-transport-error' );
	var $warningDiv = $( '#oxygen-transport-warning' );
	var $spinner  = $( '#oxygen-transport-spinner' );
	var $filename = $( '#oxygen-transport-filename' );

	// var $companySelect = $( '#oxygen_transport_company' );

	/* -------------------------------------------------------
	 * NOTICES — error / warning with dismiss button
	 * ------------------------------------------------------- */

	// Fills a notice with the message plus a WP-style dismiss (X) button and shows it.
	function showNotice( $notice, message ) {
		var dismissText = oxygen_transport_obj.dismiss_text || 'Dismiss this notice.';

		$notice
			.addClass( 'is-dismissible' )
			.html(
				'<p>' + message + '</p>' +
				'<button type="button" class="notice-dismiss"><span class="screen-reader-text">' + dismissText + '</span></button>'
			)
			.show();
	}

	$( '#oxygen-transport-error, #oxygen-transport-warning' ).on( 'click', '.notice-dismiss', function () {
		$( this ).closest( '.notice' ).fadeOut( 150, function () {
			$( this ).html( '' );
		} );
	} );

	/* -------------------------------------------------------
	 * DEFAULT — check icon on the row selected in the dropdown
	 * ------------------------------------------------------- */

	// Shows the check icon on the row whose name matches the dropdown value
	// and returns that row's entity data (or null when nothing matches).
	function markSelectedEntity() {
		var selectedName = $companySelect.val();
		var selected     = null;

		$listWrap.find( '.oxygen-transport-check' ).css( 'visibility', 'hidden' );

		if ( selectedName === '' || selectedName === null || selectedName === undefined ) {
			return null;
		}

		$listWrap.find( '.oxygen-transport-check' ).each( function () {
			if ( String( $( this ).data( 'name' ) ) === String( selectedName ) ) {
				$( this ).css( 'visibility', 'visible' );
				selected = $( this ).closest( 'tr' ).find( '.oxygen-edit-transport' ).data( 'entity' ) || null;
				return false; // stop after first match
			}
		} );

		return selected;
	}

	// Rebuilds the dropdown options from the freshly rendered list (same
	// "Name (VAT)" label as OxygenHelperFunctions::get_transport_entity_options)
	// and re-applies the check icon. Called after every list re-render.
	function refreshCompanyOptions() {
		var selectedName = $companySelect.val();
		var stillExists  = false;
		var seen         = {};

		$companySelect.find( 'option' ).not( '[value=""]' ).remove();

		$listWrap.find( '.oxygen-edit-transport' ).each( function () {
			var entity = $( this ).data( 'entity' ) || {};
			var name   = entity.name ? String( entity.name ) : '';

			if ( name === '' || seen[ name ] ) {
				return;
			}
			seen[ name ] = true;

			var label = entity.vat_number ? name + ' (' + entity.vat_number + ')' : name;
			$companySelect.append( $( '<option>' ).val( name ).text( label ) );

			if ( name === String( selectedName ) ) {
				stillExists = true;
			}
		} );

		if ( selectedName && ! stillExists ) {
			// Selected company was deleted/renamed — reset and clear the hidden fields.
			$companySelect.val( '' ).trigger( 'change' );
		} else {
			$companySelect.val( selectedName );
			// markSelectedEntity();
		}
	}

	// On page load: show the check for the saved company.
	// markSelectedEntity();

	// On dropdown change: move the check and copy the entity data into the hidden fields.
	// $companySelect.on( 'change', function () {
	// 	var entity = markSelectedEntity() || {};
	// 	var addr   = entity.address || {};
	// 	var fieldMap = {
	// 		'#oxygen_transport_type':         entity.type         || '',
	// 		'#oxygen_transport_branch_code':  entity.branch_code  || '',
	// 		'#oxygen_transport_country_code': entity.country_code || '',
	// 		'#oxygen_transport_vat_number':   entity.vat_number   || '',
	// 		'#oxygen_transport_name':         entity.name         || '',
	// 		'#oxygen_transport_street':       addr.street         || '',
	// 		'#oxygen_transport_number':       addr.number         || '',
	// 		'#oxygen_transport_postal_code':  addr.postal_code    || '',
	// 		'#oxygen_transport_city':         addr.city           || ''
	// 	};
	//
	// 	// Trigger change so WooCommerce detects the update.
	// 	$.each( fieldMap, function ( selector, value ) {
	// 		$( selector ).val( value ).trigger( 'change' );
	// 	} );
	// } );

	/* -------------------------------------------------------
	 * CSV UPLOAD
	 * ------------------------------------------------------- */

	// Reset so the same file can be re-selected after an error.
	$csvInput.on( 'click', function () {
		$( this ).val( '' );
	} );

	$csvInput.on( 'change', function () {
		var file = this.files[0];
		if ( ! file ) {
			return;
		}

		$filename.text( file.name );
		$errorDiv.hide().html( '' );
		$warningDiv.hide().html( '' );
		$spinner.addClass( 'is-active' );

		var formData = new FormData();
		formData.append( 'action', 'oxygen_upload_transport_csv' );
		formData.append( 'nonce', oxygen_transport_obj.nonce );
		formData.append( 'csv_file', file );

		$.ajax( {
			url:         oxygen_transport_obj.ajax_url,
			type:        'POST',
			data:        formData,
			processData: false,
			contentType: false,
			success: function ( response ) {
				if ( response.success ) {
					$listWrap.html( response.data.html );
					//refreshCompanyOptions();
					$filename.text( '' );
					// Some rows were skipped because they already exist.
					if ( response.data.duplicates ) {
						showNotice( $warningDiv, response.data.duplicates );
					}
				} else {
					showNotice( $errorDiv, response.data.message );
				}
			},
			error: function () {
				showNotice( $errorDiv, oxygen_transport_obj.error_text );
			},
			complete: function () {
				$spinner.removeClass( 'is-active' );
			}
		} );
	} );

	/* -------------------------------------------------------
	 * ADD / EDIT COMPANY — modal open / close / submit
	 * ------------------------------------------------------- */

	var $modal        = $( '#oxygen-transport-modal' );
	var $modalTitle   = $modal.find( 'h2' );
	var $modalError   = $( '#oxygen-modal-error' );
	var $modalSpinner = $( '#oxygen-modal-spinner' );
	var editIndex     = null; // null = add mode, integer = edit mode

	function openModal( entity, index ) {
		$modalError.hide().html( '' );

		if ( entity !== undefined && index !== undefined ) {
			// Edit mode — pre-fill fields.
			editIndex = index;
			$modalTitle.text( oxygen_transport_obj.edit_title || 'Edit Transport Company' );
			var addr = entity.address || {};
			$( '#otm_type' ).val( entity.type         || '' );
			$( '#otm_branch_code' ).val( entity.branch_code  || '' );
			$( '#otm_country_code' ).val( entity.country_code || '' );
			$( '#otm_vat_number' ).val( entity.vat_number   || '' );
			$( '#otm_name' ).val( entity.name         || '' );
			$( '#otm_street' ).val( addr.street       || '' );
			$( '#otm_number' ).val( addr.number       || '' );
			$( '#otm_postal_code' ).val( addr.postal_code || '' );
			$( '#otm_city' ).val( addr.city           || '' );
		} else {
			// Add mode — clear fields.
			editIndex = null;
			$modalTitle.text( oxygen_transport_obj.add_title || 'Add Transport Company' );
			$modal.find( 'input[type="text"]' ).val( '' );
		}

		$modal.show();
	}

	function closeModal() {
		$modal.hide();
		editIndex = null;
	}

	$( '#oxygen-add-transport-btn' ).on( 'click', function () {
		openModal();
	} );

	$listWrap.on( 'click', '.oxygen-edit-transport', function () {
		var entity = $( this ).data( 'entity' );
		var index  = $( this ).data( 'index' );
		if ( entity !== undefined ) {
			openModal( entity, index );
		}
	} );

	$( '#oxygen-modal-cancel' ).on( 'click', closeModal );

	// Close on backdrop click.
	$modal.on( 'click', function ( e ) {
		if ( $( e.target ).is( $modal ) ) {
			closeModal();
		}
	} );

	$( '#oxygen-modal-save' ).on( 'click', function () {
		var name = $.trim( $( '#otm_name' ).val() );
		if ( ! name ) {
			$modalError.html( '<p>' + ( oxygen_transport_obj.name_required || 'Name is required.' ) + '</p>' ).show();
			return;
		}

		$modalError.hide().html( '' );
		$modalSpinner.show();

		var postData = {
			nonce:        oxygen_transport_obj.nonce,
			type:         $( '#otm_type' ).val(),
			branch_code:  $( '#otm_branch_code' ).val(),
			country_code: $( '#otm_country_code' ).val(),
			vat_number:   $( '#otm_vat_number' ).val(),
			name:         name,
			street:       $( '#otm_street' ).val(),
			number:       $( '#otm_number' ).val(),
			postal_code:  $( '#otm_postal_code' ).val(),
			city:         $( '#otm_city' ).val()
		};

		if ( editIndex !== null ) {
			postData.action = 'oxygen_edit_transport_entity';
			postData.index  = editIndex;
		} else {
			postData.action = 'oxygen_add_transport_entity';
		}

		$.ajax( {
			url:  oxygen_transport_obj.ajax_url,
			type: 'POST',
			data: postData,
			success: function ( response ) {
				$modalSpinner.hide();
				if ( response.success ) {
					$listWrap.html( response.data.html );
					//refreshCompanyOptions();
					closeModal();
				} else {
					$modalError.html( '<p>' + response.data.message + '</p>' ).show();
				}
			},
			error: function () {
				$modalSpinner.hide();
				$modalError.html( '<p>' + oxygen_transport_obj.error_text + '</p>' ).show();
			}
		} );
	} );

	/* -------------------------------------------------------
	 * DELETE entity — event-delegated on the list wrapper
	 * ------------------------------------------------------- */

	var deleteIndex = null;

	// Move the modal to <body> so no parent styling can hide or clip it.
	$( '#oxygen-transport-delete-modal' ).appendTo( 'body' );

	function closeDeleteModal() {
		$( '#oxygen-transport-delete-modal' ).hide();
		deleteIndex = null;
	}

	// Ask for confirmation before deleting.
	$( document ).on( 'click', '.oxygen-delete-transport', function ( e ) {
		e.preventDefault();
		e.stopImmediatePropagation();

		var entity = $( this ).closest( 'tr' ).find( '.oxygen-edit-transport' ).data( 'entity' ) || {};
		deleteIndex = $( this ).data( 'index' );
		$( '#oxygen-delete-modal-name' ).text( entity.name || '' );
		$( '#oxygen-transport-delete-modal' ).show();
	} );

	$( document ).on( 'click', '#oxygen-delete-modal-cancel', closeDeleteModal );

	// Close on backdrop click.
	$( document ).on( 'click', '#oxygen-transport-delete-modal', function ( e ) {
		if ( e.target === this ) {
			closeDeleteModal();
		}
	} );

	// Close on Escape.
	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && $( '#oxygen-transport-delete-modal' ).is( ':visible' ) ) {
			closeDeleteModal();
		}
	} );

	$( document ).on( 'click', '#oxygen-delete-modal-yes', function () {
		if ( deleteIndex === null ) {
			return;
		}
		var index = deleteIndex;
		closeDeleteModal();
		$errorDiv.hide().html( '' );
		$spinner.addClass( 'is-active' );

		$.ajax( {
			url:  oxygen_transport_obj.ajax_url,
			type: 'POST',
			data: {
				action: 'oxygen_delete_transport_entity',
				nonce:  oxygen_transport_obj.nonce,
				index:  index
			},
			success: function ( response ) {
				if ( response.success ) {
					$listWrap.html( response.data.html );
					//refreshCompanyOptions();
				} else {
					showNotice( $errorDiv, response.data.message );
				}
			},
			error: function () {
				showNotice( $errorDiv, oxygen_transport_obj.error_text );
			},
			complete: function () {
				$spinner.removeClass( 'is-active' );
			}
		} );
	} );

} );
