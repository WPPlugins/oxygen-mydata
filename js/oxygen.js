/* OXYGEN JS */

jQuery( document ).ready( function( $ ) {
	
	if ( $( 'input#billing_invoice' ).length > 0 ) {
		
		var required_html = $( 'abbr.required' ).first();
		var optional_html = $( 'span.optional' ).first();
		
		// console.log( required_html );
		
		if ( $( '#billing_vat_field' ).length > 0 ) {
			$( '#billing_vat_field label span' ).remove();
			$( '#billing_vat_field label' ).append( required_html.clone() );
		}
		if ( $( '#billing_job_field' ).length > 0 ) {
			$( '#billing_job_field label span' ).remove();
			$( '#billing_job_field label' ).append( required_html.clone() );
		}
		if ( $( '#billing_tax_office_field' ).length > 0 ) {
			$( '#billing_tax_office_field label span' ).remove();
			$( '#billing_tax_office_field label' ).append( required_html.clone() );
		}		
	}
	
	if ( $( 'input#billing_invoice' ).length > 0 ) {
		
		check_invoice_checkbox();
		
		$( 'input#billing_invoice' ).on( 'change', function() {
			
			check_invoice_checkbox();
			
		});
	}
	
	function check_invoice_checkbox() {
		
		if ( $( 'input#billing_invoice' ).is(':checked') ) {
			
			maybe_display_vat_fields( true );
			
		} else {
			
			maybe_display_vat_fields( false );
		}
		
	}
	
	function maybe_display_vat_fields( $show ) {
		
		if ( $show == true ) {
		
			if ( $( '#billing_vat_field' ).length > 0 ) {
			
				$( '#billing_vat_field' ).show();
			}
			if ( $( '#billing_job_field' ).length > 0 ) {
			
				$( '#billing_job_field' ).show();
			}	
			if ( $( '#billing_tax_office_field' ).length > 0 ) {
			
				$( '#billing_tax_office_field' ).show();
			}
			if ( $( '#billing_company_field' ).length > 0 ) {
				$( '#billing_company_field label span' ).remove();
				$( '#billing_company_field label' ).append( required_html.clone() );
			}
			
			setTimeout( function() {
				$( '#billing_company_field' ).fadeIn();
			}, 200 );
			
		} else {
			
			if ( $( '#billing_vat_field' ).length > 0 ) {
			
				$( '#billing_vat_field' ).hide();
			}
			if ( $( '#billing_job_field' ).length > 0 ) {
			
				$( '#billing_job_field' ).hide();
			}	
			if ( $( '#billing_tax_office_field' ).length > 0 ) {
			
				$( '#billing_tax_office_field' ).hide();
			}
			if ( $( '#billing_company_field' ).length > 0 ) {
				$( '#billing_company_field label abbr' ).remove();
				$( '#billing_company_field label' ).append( optional_html.clone() );
			}
			setTimeout( function() {
				$( '#billing_company_field' ).fadeOut();
			}, 200 );
		}
	}
	
});