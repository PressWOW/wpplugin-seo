/**
 * Feed Audit page — progressive AJAX audit runner.
 *
 * @package
 */

/* global jQuery, pwseoFeedAudit */
( function ( $ ) {
	'use strict';

	const state = {
		sessionId: '',
		url: '',
		checks: [],
		results: {},
		completed: 0,
		total: 0,
		activeFilter: 'all',
	};

	const STATUS_ICONS = {
		green: '✓',
		yellow: '!',
		red: '✕',
		running: '',
		hidden: '',
	};

	const GAUGE_CIRCUMFERENCE = 2 * Math.PI * 85;
	const MAX_CONCURRENT = 3;
	const STAGGER_DELAY = 300;
	const CATEGORY_ORDER = [
		'delivery',
		'feed-details',
		'feed-items',
		'linked-articles',
	];
	const CATEGORY_LABELS = {
		delivery: 'Delivery',
		'feed-details': 'Feed Information',
		'feed-items': 'Feed Item Checks',
		'linked-articles': 'Linked Articles',
	};

	$( document ).ready( function () {
		bindEvents();

		if ( pwseoFeedAudit.auditUrl ) {
			$( '#pwseo-feed-audit-url' ).val( pwseoFeedAudit.auditUrl );
			if ( pwseoFeedAudit.hasAuditUrl ) {
				startAudit( pwseoFeedAudit.auditUrl );
			}
		}
	} );

	function bindEvents() {
		$( '#pwseo-feed-audit-start' ).on( 'click', function () {
			const url = $( '#pwseo-feed-audit-url' ).val().trim();
			if ( url ) {
				startAudit( url );
			}
		} );

		$( '#pwseo-feed-audit-url' ).on( 'keydown', function ( e ) {
			if ( e.which === 13 ) {
				e.preventDefault();
				$( '#pwseo-feed-audit-start' ).trigger( 'click' );
			}
		} );

		$( document ).on( 'click', '.pwseo-audit__filter-btn', function () {
			setFilter( $( this ).data( 'filter' ) );
		} );

		$( document ).on( 'click', '.pwseo-audit__check-header', function () {
			const $check = $( this ).closest( '.pwseo-audit__check' );
			const $detail = $check.find( '.pwseo-audit__check-detail' );
			const $toggle = $( this ).find( '.pwseo-audit__check-toggle' );

			$detail.slideToggle( 200 );
			$toggle.toggleClass( 'pwseo-audit__check-toggle--open' );
		} );
	}

	function startAudit( url ) {
		if ( ! /^https?:\/\/.+/i.test( url ) ) {
			const input = document.getElementById( 'pwseo-feed-audit-url' );
			input.setCustomValidity( pwseoFeedAudit.i18n.invalidUrl );
			input.reportValidity();
			return;
		}
		document
			.getElementById( 'pwseo-feed-audit-url' )
			.setCustomValidity( '' );

		state.url = url;
		state.results = {};
		state.completed = 0;
		state.total = 0;
		state.checks = [];
		state.activeFilter = 'all';

		showResults();
		updateBrowserUrl( url );
		updateGauge( 0, 'pending' );
		updateStatusText( pwseoFeedAudit.i18n.running );
		$( '#pwseo-feed-audit-categories' ).empty();
		updateCounts();
		updateActionLinks( url );

		$.post( pwseoFeedAudit.ajaxUrl, {
			action: 'pwseo_feed_audit_init',
			_nonce: pwseoFeedAudit.nonce,
			url,
		} )
			.done( function ( response ) {
				if ( ! response.success ) {
					updateStatusText(
						response.data || pwseoFeedAudit.i18n.fetchError
					);
					return;
				}

				state.sessionId = response.data.session_id;
				state.checks = response.data.checks;
				state.total = state.checks.length;

				renderCheckPlaceholders();
				runChecksStaggered();
			} )
			.fail( function () {
				updateStatusText( pwseoFeedAudit.i18n.fetchError );
			} );
	}

	function runChecksStaggered() {
		const queue = state.checks.slice();
		let running = 0;
		let launched = 0;

		function tryLaunchNext() {
			if ( launched >= queue.length || running >= MAX_CONCURRENT ) {
				return;
			}

			const check = queue[ launched ];
			launched++;
			running++;
			runSingleCheck( check, function () {
				running--;
				state.completed++;
				updateProgress();
				tryLaunchNext();
				if ( state.completed >= state.total ) {
					updateStatusText( pwseoFeedAudit.i18n.complete );
				}
			} );

			if ( launched < queue.length && running < MAX_CONCURRENT ) {
				setTimeout( tryLaunchNext, STAGGER_DELAY );
			}
		}

		for ( let i = 0; i < Math.min( MAX_CONCURRENT, queue.length ); i++ ) {
			setTimeout( tryLaunchNext, i * STAGGER_DELAY );
		}
	}

	function runSingleCheck( check, onComplete ) {
		$.post( pwseoFeedAudit.ajaxUrl, {
			action: 'pwseo_feed_audit_run',
			_nonce: pwseoFeedAudit.nonce,
			check_id: check.id,
			session_id: state.sessionId,
			url: state.url,
		} )
			.done( function ( response ) {
				if ( response.success ) {
					state.results[ check.id ] = response.data.result;
					updateCheckCard( check.id, response.data.result );
				} else {
					markCheckError( check.id );
				}
			} )
			.fail( function () {
				markCheckError( check.id );
			} )
			.always( onComplete );
	}

	function markCheckError( checkId ) {
		const errorResult = {
			status: 'red',
			html: '<p>' + escHtml( pwseoFeedAudit.i18n.checkError ) + '</p>',
			score: 0,
		};
		state.results[ checkId ] = errorResult;
		updateCheckCard( checkId, errorResult );
	}

	function renderCheckPlaceholders() {
		const categories = {};
		state.checks.forEach( function ( check ) {
			if ( ! categories[ check.category ] ) {
				categories[ check.category ] = [];
			}
			categories[ check.category ].push( check );
		} );

		const $container = $( '#pwseo-feed-audit-categories' );
		$container.empty();

		const sortedKeys = CATEGORY_ORDER.filter( function ( key ) {
			return categories[ key ];
		} );
		Object.keys( categories ).forEach( function ( key ) {
			if ( sortedKeys.indexOf( key ) === -1 ) {
				sortedKeys.push( key );
			}
		} );

		sortedKeys.forEach( function ( category ) {
			const categoryLabel =
				CATEGORY_LABELS[ category ] ||
				pwseoFeedAudit.i18n[ category ] ||
				humanizeCategory( category );
			const $section = $(
				'<div class="pwseo-audit__category" data-category="' +
					escHtml( category ) +
					'">' +
					'<h3 class="pwseo-audit__category-title">' +
					escHtml( categoryLabel ) +
					'</h3>' +
					'<div class="pwseo-audit__checks"></div>' +
					'</div>'
			);
			const $checks = $section.find( '.pwseo-audit__checks' );

			categories[ category ].forEach( function ( check ) {
				$checks.append( buildCheckCard( check ) );
			} );

			$container.append( $section );
		} );
	}

	function humanizeCategory( category ) {
		return String( category )
			.replace( /-/g, ' ' )
			.replace( /\b\w/g, function ( letter ) {
				return letter.toUpperCase();
			} );
	}

	function buildCheckCard( check ) {
		return $(
			'<div class="pwseo-audit__check pwseo-audit__check--running" data-check-id="' +
				escHtml( check.id ) +
				'" data-status="running">' +
				'<div class="pwseo-audit__check-header">' +
				'<span class="pwseo-audit__check-status pwseo-audit__check-status--running">' +
				'<span class="pwseo-audit__spinner"></span>' +
				'</span>' +
				'<div class="pwseo-audit__check-info">' +
				'<div class="pwseo-audit__check-name">' +
				escHtml( check.name ) +
				'</div>' +
				'<div class="pwseo-audit__check-desc">' +
				escHtml( check.description ) +
				'</div>' +
				'</div>' +
				'<span class="pwseo-audit__check-toggle dashicons dashicons-arrow-down-alt2"></span>' +
				'</div>' +
				'<div class="pwseo-audit__check-detail"></div>' +
				'</div>'
		);
	}

	function updateCheckCard( checkId, result ) {
		const $card = $( '[data-check-id="' + checkId + '"]' );
		if ( result.status === 'hidden' ) {
			$card.remove();
			return;
		}

		$card
			.removeClass(
				'pwseo-audit__check--running pwseo-audit__check--green pwseo-audit__check--yellow pwseo-audit__check--red'
			)
			.addClass( 'pwseo-audit__check--' + result.status )
			.attr( 'data-status', result.status );

		$card
			.find( '.pwseo-audit__check-status' )
			.removeClass(
				'pwseo-audit__check-status--running pwseo-audit__check-status--green pwseo-audit__check-status--yellow pwseo-audit__check-status--red'
			)
			.addClass( 'pwseo-audit__check-status--' + result.status )
			.html( STATUS_ICONS[ result.status ] );

		const $detail = $card.find( '.pwseo-audit__check-detail' );
		$detail.html( result.html );

		const category = $card
			.closest( '.pwseo-audit__category' )
			.data( 'category' );
		if ( category === 'linked-articles' ) {
			$detail.show();
			$card
				.find( '.pwseo-audit__check-toggle' )
				.addClass( 'pwseo-audit__check-toggle--open' );
		}

		applyFilterToCard( $card );
	}

	function updateProgress() {
		let totalScore = 0;
		let count = 0;

		Object.keys( state.results ).forEach( function ( id ) {
			const result = state.results[ id ];
			if ( result.status !== 'hidden' && result.score !== null ) {
				totalScore += result.score;
				count++;
			}
		} );

		const score = count > 0 ? Math.round( totalScore / count ) : 0;
		let gaugeStatus = 'red';
		if ( score > 90 ) {
			gaugeStatus = 'green';
		} else if ( score > 50 ) {
			gaugeStatus = 'yellow';
		}

		updateGauge( score, gaugeStatus );
		updateCounts();
	}

	function updateGauge( score, status ) {
		const $circle = $( '#pwseo-feed-audit-gauge-circle' );
		const $score = $( '#pwseo-feed-audit-gauge-score' );
		const offset =
			GAUGE_CIRCUMFERENCE - ( score / 100 ) * GAUGE_CIRCUMFERENCE;
		const colors = {
			green: '#00a32a',
			yellow: '#dba617',
			red: '#d63638',
			pending: '#c3c4c7',
		};

		$circle
			.css( 'stroke-dashoffset', String( offset ) )
			.css( 'stroke', colors[ status ] || colors.pending );

		$score.text( score );
	}

	function updateStatusText( text ) {
		$( '#pwseo-feed-audit-status-text' ).text( text );
	}

	function updateCounts() {
		const counts = { all: 0, green: 0, yellow: 0, red: 0 };

		Object.keys( state.results ).forEach( function ( id ) {
			const status = state.results[ id ].status;
			if ( status === 'hidden' ) {
				return;
			}
			counts[ status ] = ( counts[ status ] || 0 ) + 1;
			counts.all++;
		} );

		$( '#pwseo-feed-count-all' ).text( counts.all );
		$( '#pwseo-feed-count-green' ).text( counts.green );
		$( '#pwseo-feed-count-yellow' ).text( counts.yellow );
		$( '#pwseo-feed-count-red' ).text( counts.red );
	}

	function setFilter( filter ) {
		state.activeFilter = filter;

		$( '.pwseo-audit__filter-btn' ).removeClass(
			'pwseo-audit__filter-btn--active'
		);
		$( '.pwseo-audit__filter-btn[data-filter="' + filter + '"]' ).addClass(
			'pwseo-audit__filter-btn--active'
		);

		$( '.pwseo-audit__check' ).each( function () {
			applyFilterToCard( $( this ) );
		} );
	}

	function applyFilterToCard( $card ) {
		const cardStatus = $card.attr( 'data-status' );
		if (
			state.activeFilter === 'all' ||
			cardStatus === state.activeFilter ||
			cardStatus === 'running'
		) {
			$card.removeClass( 'pwseo-audit__hidden' );
		} else {
			$card.addClass( 'pwseo-audit__hidden' );
		}
	}

	function showResults() {
		$( '#pwseo-feed-audit-results' ).show();
	}

	function updateBrowserUrl( url ) {
		const newUrl = url
			? pwseoFeedAudit.pageUrl + '&url=' + encodeURIComponent( url )
			: pwseoFeedAudit.pageUrl;
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( { auditUrl: url }, '', newUrl );
		}
	}

	function updateActionLinks( url ) {
		$( '#pwseo-feed-audit-action-open' ).attr( 'href', url );
	}

	function escHtml( text ) {
		const div = document.createElement( 'div' );
		div.appendChild( document.createTextNode( text ) );
		return div.innerHTML;
	}
} )( jQuery );
