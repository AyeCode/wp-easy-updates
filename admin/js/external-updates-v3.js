/**
 * WP Easy Updates: the AyeCode v3 beta card. The server draws every state; this only sends the steps and swaps the
 * markup it gets back. The same card sits on AyeCode Connect 2's settings screen (printed with the page) and on
 * Connect 3's (a section the AyeCode Settings Framework draws, and may draw again, after the page has loaded).
 */
( function ( $ ) {
	'use strict';

	// The body the card last showed, put back when the framework draws its section again from the page's config.
	var lastBody = null,
		refreshed = false;

	function showError( $card, message ) {
		$card.find( '.exup-v3-error' ).text( message || $card.data( 'error' ) ).removeClass( 'd-none' );
	}

	function send( $card, data, $button ) {
		var label    = $button ? $button.html() : '',
			$enabled = $card.find( 'button:enabled' ),
			restore  = function ( message ) {
				if ( ! $button ) {
					return;
				}
				$button.html( label );
				$enabled.prop( 'disabled', false );
				showError( $card, message );
			};

		data.action   = 'exup_v3';
		data.security = $card.data( 'nonce' );

		$card.find( '.exup-v3-error' ).addClass( 'd-none' ).text( '' );
		if ( $button ) {
			$card.data( 'exupTouched', true );
			$enabled.prop( 'disabled', true );
			$button.prepend( '<span class="spinner-border spinner-border-sm mr-2 me-2" role="status" aria-hidden="true"></span>' );
		}

		return $.post( $card.data( 'ajax' ), data )
			.done( function ( response ) {
				var result = response && response.success && response.data ? response.data : null;

				if ( result && typeof result.card === 'string' ) {
					// A background refresh never replaces a card the user has started to use.
					if ( $button || ! $card.data( 'exupTouched' ) ) {
						$card.replaceWith( result.card );
					}
				} else if ( result && typeof result.html === 'string' ) {
					lastBody = result.html;
					$card.find( '.exup-v3-body' ).html( result.html );
				} else {
					restore( response && response.data ? response.data.message : '' );
				}
			} )
			.fail( function ( xhr ) {
				restore( xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : '' );
			} );
	}

	$( document ).on( 'click', '.exup-v3 [data-exup-v3-step]', function ( e ) {
		var $button = $( this ),
			$card   = $button.closest( '.exup-v3' ),
			data    = { step: $button.data( 'exup-v3-step' ) };

		e.preventDefault();

		if ( $button.data( 'plugin' ) ) {
			data.plugin = $button.data( 'plugin' );
		}
		if ( 'switch' === data.step ) {
			data.confirm = $card.find( '.exup-v3-confirm-box' ).is( ':checked' ) ? 1 : 0;
		}

		send( $card, data, $button );
	} );

	// Between the check result and the confirmation, both already on the page.
	$( document ).on( 'click', '.exup-v3 [data-exup-v3-show]', function ( e ) {
		var $card   = $( this ).closest( '.exup-v3' ),
			confirm = 'confirm' === $( this ).data( 'exup-v3-show' );

		e.preventDefault();
		$card.find( '.exup-v3-step-check' ).toggleClass( 'd-none', confirm );
		$card.find( '.exup-v3-step-confirm' ).toggleClass( 'd-none', ! confirm );
	} );

	// The switch button needs the backup checkbox.
	$( document ).on( 'change', '.exup-v3 .exup-v3-confirm-box', function () {
		$( this ).closest( '.exup-v3' ).find( '.exup-v3-switch' ).prop( 'disabled', ! this.checked );
	} );

	// A card that has just appeared on the page. A mirror older than ten minutes is confirmed with the API in the
	// background (once per page load), so a card the site has just been allowed, or a channel that has changed,
	// shows without waiting for the next update check.
	function adopt( card ) {
		var $card = $( card );

		if ( $card.data( 'exupAdopted' ) ) {
			return;
		}
		$card.data( 'exupAdopted', true );

		if ( null !== lastBody ) {
			$card.find( '.exup-v3-body' ).html( lastBody );
		} else if ( '1' === String( $card.data( 'refresh' ) ) && ! refreshed ) {
			refreshed = true;
			send( $card, { step: 'state', screen: $card.data( 'screen' ) }, null );
		}
	}

	$( function () {
		var config = window.exupV3 || null;

		$( '.exup-v3' ).each( function () {
			adopt( this );
		} );

		// A framework screen draws its sections after the page has loaded, and again when one is opened.
		if ( window.MutationObserver ) {
			new MutationObserver( function () {
				$( '.exup-v3' ).each( function () {
					adopt( this );
				} );
			} ).observe( document.body, { childList: true, subtree: true } );
		}

		// Connect 3, no card on the page and an old mirror: ask, and load the page again if there is a card now.
		if ( config && config.refresh ) {
			$.post( config.ajax, { action: 'exup_v3', security: config.nonce, step: 'state', screen: 'framework' } ).done( function ( response ) {
				if ( response && response.success && response.data && response.data.card ) {
					window.location.reload();
				}
			} );
		}
	} );
} )( jQuery );
