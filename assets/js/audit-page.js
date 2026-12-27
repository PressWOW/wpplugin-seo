/**
 * SEO Audit page — progressive AJAX audit runner.
 *
 * @package
 */

/* global jQuery, pwseoAudit */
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

	const GAUGE_CIRCUMFERENCE = 2 * Math.PI * 85; // ~534.07

	/* ── Init ──────────────────────────────────────────────────── */

	$( document ).ready( function () {
		bindEvents();

		// Auto-start audit if URL is provided via query parameter.
		if ( pwseoAudit.auditUrl ) {
			$( '#pwseo-audit-url' ).val( pwseoAudit.auditUrl );
			startAudit( pwseoAudit.auditUrl );
		}
	} );

	function bindEvents() {
		// Start audit from URL input.
		$( '#pwseo-audit-start' ).on( 'click', function () {
			const url = $( '#pwseo-audit-url' ).val().trim();
			if ( url ) {
				startAudit( url );
			}
		} );

		// Enter key in URL input.
		$( '#pwseo-audit-url' ).on( 'keydown', function ( e ) {
			if ( e.which === 13 ) {
				e.preventDefault();
				$( '#pwseo-audit-start' ).trigger( 'click' );
			}
		} );

		// Start audit from URL list (intercept link click for SPA behavior).
		$( document ).on( 'click', '.pwseo-audit__run-btn', function ( e ) {
			e.preventDefault();
			const url = $( this ).data( 'url' );
			$( '#pwseo-audit-url' ).val( url );
			startAudit( url );
		} );

		// Back to URL list.
		$( '#pwseo-audit-back' ).on( 'click', function ( e ) {
			e.preventDefault();
			showUrlList();
		} );

		// Filter buttons.
		$( document ).on( 'click', '.pwseo-audit__filter-btn', function () {
			const filter = $( this ).data( 'filter' );
			setFilter( filter );
		} );

		// Toggle check detail.
		$( document ).on( 'click', '.pwseo-audit__check-header', function () {
			const $check = $( this ).closest( '.pwseo-audit__check' );
			const $detail = $check.find( '.pwseo-audit__check-detail' );
			const $toggle = $( this ).find( '.pwseo-audit__check-toggle' );

			$detail.slideToggle( 200 );
			$toggle.toggleClass( 'pwseo-audit__check-toggle--open' );
		} );
	}

	/* ── Audit flow ────────────────────────────────────────────── */

	function startAudit( url ) {
		// Validate URL is a proper HTTP(S) URL.
		if ( ! /^https?:\/\/.+/i.test( url ) ) {
			const input = document.getElementById( 'pwseo-audit-url' );
			input.setCustomValidity( pwseoAudit.i18n.invalidUrl );
			input.reportValidity();
			return;
		}
		document.getElementById( 'pwseo-audit-url' ).setCustomValidity( '' );

		// Reset state.
		state.url = url;
		state.results = {};
		state.completed = 0;
		state.total = 0;
		state.checks = [];
		state.activeFilter = 'all';

		showResults();
		updateBrowserUrl( url );
		updateGauge( 0, 'pending' );
		updateStatusText( pwseoAudit.i18n.running );
		$( '#pwseo-audit-categories' ).empty();
		updateCounts();
		updateActionLinks( url, '' );

		// Init AJAX — fetch URL and get check list.
		$.post( pwseoAudit.ajaxUrl, {
			action: 'pwseo_audit_init',
			_nonce: pwseoAudit.nonce,
			url,
		} )
			.done( function ( response ) {
				if ( ! response.success ) {
					updateStatusText(
						response.data || pwseoAudit.i18n.fetchError
					);
					return;
				}

				state.sessionId = response.data.session_id;
				state.checks = response.data.checks;
				state.total = state.checks.length;

				updateActionLinks( url, response.data.edit_url || '' );
				renderCheckPlaceholders();
				runChecksStaggered();
			} )
			.fail( function () {
				updateStatusText( pwseoAudit.i18n.fetchError );
			} );
	}

	const MAX_CONCURRENT = 3;
	const STAGGER_DELAY = 300; // ms between launching each check

	function runChecksStaggered() {
		const queue = state.checks.slice();
		let running = 0;
		let launched = 0;

		function tryLaunchNext() {
			if ( launched >= queue.length ) {
				return;
			}
			if ( running >= MAX_CONCURRENT ) {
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
					onAuditComplete();
				}
			} );

			// Stagger the next launch.
			if ( launched < queue.length && running < MAX_CONCURRENT ) {
				setTimeout( tryLaunchNext, STAGGER_DELAY );
			}
		}

		// Kick off the first batch with staggered starts.
		for ( let i = 0; i < Math.min( MAX_CONCURRENT, queue.length ); i++ ) {
			setTimeout( tryLaunchNext, i * STAGGER_DELAY );
		}
	}

	function runSingleCheck( check, onComplete ) {
		$.post( pwseoAudit.ajaxUrl, {
			action: 'pwseo_audit_run',
			_nonce: pwseoAudit.nonce,
			check_id: check.id,
			session_id: state.sessionId,
			url: state.url,
		} )
			.done( function ( response ) {
				if ( response.success ) {
					state.results[ check.id ] = response.data.result;
					updateCheckCard( check.id, response.data.result );
				} else {
					const errorResult = {
						status: 'red',
						html: '<p>' + pwseoAudit.i18n.checkError + '</p>',
						score: 0,
					};
					state.results[ check.id ] = errorResult;
					updateCheckCard( check.id, errorResult );
				}
			} )
			.fail( function () {
				const errorResult = {
					status: 'red',
					html: '<p>' + pwseoAudit.i18n.checkError + '</p>',
					score: 0,
				};
				state.results[ check.id ] = errorResult;
				updateCheckCard( check.id, errorResult );
			} )
			.always( onComplete );
	}

	function onAuditComplete() {
		updateStatusText( pwseoAudit.i18n.complete );
	}

	/* ── UI rendering ──────────────────────────────────────────── */

	// Explicit category ordering — preview always first.
	const CATEGORY_ORDER = [
		'preview',
		'content-seo',
		'technical',
		'structured-data',
		'google-news',
		'eeat',
	];

	function renderCheckPlaceholders() {
		const categories = {};

		// Group checks by category.
		state.checks.forEach( function ( check ) {
			if ( ! categories[ check.category ] ) {
				categories[ check.category ] = [];
			}
			categories[ check.category ].push( check );
		} );

		const $container = $( '#pwseo-audit-categories' );
		$container.empty();

		// Sort category keys: known order first, then any unknown.
		const sortedKeys = CATEGORY_ORDER.filter( function ( k ) {
			return categories[ k ];
		} );
		Object.keys( categories ).forEach( function ( k ) {
			if ( sortedKeys.indexOf( k ) === -1 ) {
				sortedKeys.push( k );
			}
		} );

		sortedKeys.forEach( function ( category ) {
			const categoryLabel = pwseoAudit.i18n[ category ] || category;
			const $section = $(
				'<div class="pwseo-audit__category" data-category="' +
					category +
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

	function buildCheckCard( check ) {
		return $(
			'<div class="pwseo-audit__check pwseo-audit__check--running" data-check-id="' +
				check.id +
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

		// Hidden status — remove the card entirely.
		if ( result.status === 'hidden' ) {
			$card.remove();
			return;
		}

		// Update status.
		$card
			.removeClass(
				'pwseo-audit__check--running pwseo-audit__check--green pwseo-audit__check--yellow pwseo-audit__check--red'
			)
			.addClass( 'pwseo-audit__check--' + result.status )
			.attr( 'data-status', result.status );

		// Update status icon.
		const $statusEl = $card.find( '.pwseo-audit__check-status' );
		$statusEl
			.removeClass(
				'pwseo-audit__check-status--running pwseo-audit__check-status--green pwseo-audit__check-status--yellow pwseo-audit__check-status--red'
			)
			.addClass( 'pwseo-audit__check-status--' + result.status )
			.html( STATUS_ICONS[ result.status ] );

		// Update detail.
		const $detail = $card.find( '.pwseo-audit__check-detail' );
		$detail.html( result.html );

		// Auto-expand preview and eeat cards.
		const category = $card
			.closest( '.pwseo-audit__category' )
			.data( 'category' );
		if (
			category === 'preview' ||
			category === 'google-news' ||
			category === 'eeat'
		) {
			$detail.show();
			$card
				.find( '.pwseo-audit__check-toggle' )
				.addClass( 'pwseo-audit__check-toggle--open' );
		}

		// Apply current filter.
		applyFilterToCard( $card );
	}

	function updateProgress() {
		// Calculate score from completed results (hidden checks excluded).
		let totalScore = 0;
		let count = 0;

		Object.keys( state.results ).forEach( function ( id ) {
			const r = state.results[ id ];
			if ( r.status !== 'hidden' && r.score !== null ) {
				totalScore += r.score;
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
		const $circle = $( '#pwseo-audit-gauge-circle' );
		const $score = $( '#pwseo-audit-gauge-score' );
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
		$( '#pwseo-audit-status-text' ).text( text );
	}

	function updateCounts() {
		const counts = { all: 0, green: 0, yellow: 0, red: 0 };

		Object.keys( state.results ).forEach( function ( id ) {
			const s = state.results[ id ].status;
			if ( s === 'hidden' ) {
				return; // Hidden checks are not counted.
			}
			counts[ s ] = ( counts[ s ] || 0 ) + 1;
			counts.all++;
		} );

		$( '#pwseo-count-all' ).text( counts.all );
		$( '#pwseo-count-green' ).text( counts.green );
		$( '#pwseo-count-yellow' ).text( counts.yellow );
		$( '#pwseo-count-red' ).text( counts.red );
	}

	/* ── Filters ───────────────────────────────────────────────── */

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

	/* ── View switching ────────────────────────────────────────── */

	function showResults() {
		$( '#pwseo-audit-url-list' ).hide();
		$( '#pwseo-audit-results' ).show();
		$( '#pwseo-audit-back' ).show();
	}

	function showUrlList() {
		$( '#pwseo-audit-results' ).hide();
		$( '#pwseo-audit-url-list' ).show();
		$( '#pwseo-audit-back' ).hide();
		updateBrowserUrl( '' );
	}

	/* ── Helpers ────────────────────────────────────────────────── */

	/**
	 * Update the browser URL to include or remove the audit URL parameter.
	 * @param {string} url Audited URL.
	 */
	function updateBrowserUrl( url ) {
		const base = pwseoAudit.pageUrl;
		const newUrl = url ? base + '&url=' + encodeURIComponent( url ) : base;

		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( { auditUrl: url }, '', newUrl );
		}
	}

	/**
	 * Populate the action links panel.
	 * @param {string} url     Audited URL.
	 * @param {string} editUrl Edit URL, when available.
	 */
	function updateActionLinks( url, editUrl ) {
		$( '#pwseo-audit-action-open' ).attr( 'href', url );

		if ( editUrl ) {
			$( '#pwseo-audit-action-edit' ).attr( 'href', editUrl );
			$( '#pwseo-audit-action-edit-wrap' ).show();
		} else {
			$( '#pwseo-audit-action-edit-wrap' ).hide();
		}
	}

	function escHtml( text ) {
		const div = document.createElement( 'div' );
		div.appendChild( document.createTextNode( text ) );
		return div.innerHTML;
	}
} )( jQuery );
