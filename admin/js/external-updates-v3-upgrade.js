/**
 * WP Easy Updates: the upgrade screen of the AyeCode v3 channel. The server draws the check and decides everything;
 * this sends the steps: start (switch the site, get the queue), then one update request per plugin, so no request can
 * time out, then a report with a retry for the plugins that failed. A failed plugin never stops the rest.
 */
( function ( $ ) {
	'use strict';

	var config = window.exupV3Upgrade || { i18n: {} },
		i18n   = config.i18n,
		$root,
		results = {}, // plugin file => { name, status, message }
		all     = []; // every plugin file of the run, in order, across retries

	function post( data ) {
		data.action   = 'exup_v3_upgrade';
		data.security = $root.data( 'nonce' );

		return $.post( $root.data( 'ajax' ), data );
	}

	function message( xhr, response ) {
		var data = xhr && xhr.responseJSON ? xhr.responseJSON.data : ( response && response.data ? response.data : null );

		return data && data.message ? data.message : '';
	}

	function showError( text ) {
		$root.find( '.exup-v3-error' ).text( text || $root.data( 'error' ) ).removeClass( 'd-none' );
	}

	function clearError() {
		$root.find( '.exup-v3-error' ).addClass( 'd-none' ).text( '' );
	}

	function rowFor( file ) {
		return $root.find( '.exup-v3-progress-list li' ).filter( function () {
			return $( this ).data( 'plugin' ) === file;
		} );
	}

	function badge( status ) {
		var label = i18n[ status ] || status,
			cls   = { waiting: 'bg-secondary badge-secondary', updating: 'bg-primary badge-primary', updated: 'bg-success badge-success', failed: 'bg-danger badge-danger' }[ status ];

		return $( '<span class="badge"></span>' ).addClass( cls ).text( label );
	}

	function setStatus( file, status, text ) {
		var $row  = rowFor( file ),
			$side = $row.find( '.exup-v3-status' ).empty();

		if ( 'updating' === status ) {
			$side.append( '<span class="spinner-border spinner-border-sm mr-2 me-2" role="status" aria-hidden="true"></span>' );
		}
		$side.append( badge( status ) );
		$row.find( '.exup-v3-row-error' ).remove();
		if ( text ) {
			$row.append( $( '<div class="w-100 small text-danger mt-1 exup-v3-row-error"></div>' ).text( text ) );
		}
	}

	function addRows( queue ) {
		var $list = $root.find( '.exup-v3-progress-list' ).empty();

		$.each( queue, function ( i, item ) {
			var $row = $( '<li class="d-flex flex-wrap justify-content-between align-items-center border-bottom py-2"></li>' );

			if ( -1 === $.inArray( item.plugin, all ) ) {
				all.push( item.plugin );
			}
			results[ item.plugin ] = { name: item.name, status: 'waiting', message: '' };
			$row.data( 'plugin', item.plugin );
			$row.append( $( '<span class="mr-auto me-auto"></span>' ).text( item.name + ( item.from ? ' (' + item.from + ' to ' + item.to + ')' : '' ) ) );
			$row.append( '<span class="exup-v3-status"></span>' );
			$list.append( $row );
			setStatus( item.plugin, 'waiting' );
		} );
	}

	// One plugin at a time. Whatever happens to one, the next one is still asked for.
	function run( queue ) {
		var index = 0;

		addRows( queue );
		$root.find( '.exup-v3-start, .exup-v3-report' ).addClass( 'd-none' );
		$root.find( '.exup-v3-progress' ).removeClass( 'd-none' );

		function next() {
			var file;

			if ( index >= queue.length ) {
				report();
				return;
			}

			file = queue[ index++ ].plugin;
			setStatus( file, 'updating' );

			post( { step: 'update', plugin: file } )
				.done( function ( response ) {
					var result = response && response.success && response.data ? response.data : null,
						ok     = result && 'done' === result.status;

					results[ file ].status  = ok ? 'updated' : 'failed';
					results[ file ].message = ok ? '' : ( result && result.message ? result.message : message( null, response ) );
				} )
				.fail( function ( xhr ) {
					results[ file ].status  = 'failed';
					results[ file ].message = message( xhr ) || i18n.noAnswer;
				} )
				.always( function () {
					setStatus( file, results[ file ].status, results[ file ].message );
					next();
				} );
		}

		next();
	}

	function report() {
		var $report = $root.find( '.exup-v3-report' ).empty(),
			updated = [],
			failed  = [],
			$list;

		$.each( all, function ( i, file ) {
			( 'updated' === results[ file ].status ? updated : failed ).push( file );
		} );

		$report.append( $( '<h2 class="h5"></h2>' ).text( i18n.doneTitle ) );
		if ( ! updated.length && ! failed.length ) {
			$report.append( $( '<p></p>' ).text( i18n.nothing ) );
		}

		function section( title, files, cls ) {
			$list = $( '<ul class="list-unstyled mb-4"></ul>' );
			$.each( files, function ( i, file ) {
				var $li = $( '<li class="border-bottom py-2"></li>' ).append( $( '<span></span>' ).text( results[ file ].name ) );

				if ( results[ file ].message ) {
					$li.append( $( '<div class="small text-danger"></div>' ).text( results[ file ].message ) );
				}
				$list.append( $li );
			} );
			$report.append( $( '<h3 class="h6"></h3>' ).text( title + ' (' + files.length + ')' ).addClass( cls ), $list );
		}

		if ( updated.length ) {
			section( i18n.okTitle, updated, 'text-success' );
		}
		if ( failed.length ) {
			section( i18n.badTitle, failed, 'text-danger' );
		}

		$report.append( $( '<p class="mb-0"></p>' ).append(
			failed.length ? $( '<button type="button" class="btn btn-primary exup-v3-retry"></button>' ).text( i18n.retry ) : '',
			' ',
			$( '<a class="btn btn-outline-primary"></a>' ).attr( 'href', $root.data( 'plugins-url' ) ).text( i18n.plugins )
		) );
		$report.removeClass( 'd-none' );
	}

	function busy( $button, on ) {
		$button.prop( 'disabled', on );
		if ( on ) {
			$button.prepend( '<span class="spinner-border spinner-border-sm mr-2 me-2 exup-v3-spin" role="status" aria-hidden="true"></span>' );
		} else {
			$button.find( '.exup-v3-spin' ).remove();
		}
	}

	$( function () {
		$root = $( '.exup-v3-upgrade' );
		if ( ! $root.length ) {
			return;
		}

		// The button needs the backup tick (and a check that allows the upgrade).
		$root.on( 'change', '.exup-v3-backup', function () {
			$root.find( '.exup-v3-go' ).prop( 'disabled', ! this.checked || '1' !== String( $root.find( '.exup-v3-go' ).data( 'can' ) ) );
		} );

		$root.on( 'click', '.exup-v3-go', function ( e ) {
			var $button = $( this );

			e.preventDefault();
			clearError();
			busy( $button, true );
			$root.find( '.exup-v3-start button, .exup-v3-start input' ).prop( 'disabled', true );

			post( { step: 'start', confirm: $root.find( '.exup-v3-backup' ).is( ':checked' ) ? 1 : 0 } )
				.done( function ( response ) {
					var result = response && response.success && response.data ? response.data : null;

					if ( result && $.isArray( result.queue ) ) {
						run( result.queue );
					} else if ( result && 'string' === typeof result.html ) {
						// A refusal: the lists are drawn again under the API's words.
						$root.find( '.exup-v3-start' ).replaceWith( result.html );
					} else {
						busy( $button, false );
						$root.find( '.exup-v3-start button, .exup-v3-start input' ).prop( 'disabled', false );
						showError( message( null, response ) );
					}
				} )
				.fail( function ( xhr ) {
					busy( $button, false );
					$root.find( '.exup-v3-start button, .exup-v3-start input' ).prop( 'disabled', false );
					showError( message( xhr ) );
				} );
		} );

		$root.on( 'click', '.exup-v3-retry', function ( e ) {
			var $button = $( this );

			e.preventDefault();
			clearError();
			busy( $button, true );

			post( { step: 'retry' } )
				.done( function ( response ) {
					var queue = response && response.success && response.data && $.isArray( response.data.queue ) ? response.data.queue : null;

					if ( queue && queue.length ) {
						run( queue );
					} else {
						busy( $button, false );
						showError( message( null, response ) );
					}
				} )
				.fail( function ( xhr ) {
					busy( $button, false );
					showError( message( xhr ) );
				} );
		} );

		// Deactivate a plugin that has no v3 version yet, then draw the page again.
		$root.on( 'click', '[data-exup-v3-step="deactivate"]', function ( e ) {
			var $button = $( this );

			e.preventDefault();
			clearError();
			busy( $button, true );

			post( { step: 'deactivate', plugin: $button.data( 'plugin' ) } )
				.done( function ( response ) {
					if ( response && response.success ) {
						window.location.reload();
					} else {
						busy( $button, false );
						showError( message( null, response ) );
					}
				} )
				.fail( function ( xhr ) {
					busy( $button, false );
					showError( message( xhr ) );
				} );
		} );
	} );
} )( jQuery );
