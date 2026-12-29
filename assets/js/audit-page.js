/**
 * Unified progressive AJAX runner for SEO Audit and Feed Audit admin pages.
 *
 * @package
 */

( function () {
	'use strict';

	const cfg = window.pwseoAudit || window.pwseoFeedAudit;
	if ( ! cfg ) {
		return;
	}

	const isFeed = Boolean(
		cfg.isFeed || ( ! window.pwseoAudit && window.pwseoFeedAudit )
	);
	const MODES = {
		seo: {
			prefix: 'pwseo-audit',
			countPrefix: 'pwseo-count-',
			initAction: 'pwseo_audit_init',
			runAction: 'pwseo_audit_run',
			order: 'preview content-seo technical structured-data google-news eeat'.split(
				' '
			),
			autoExpand: new Set( [ 'preview', 'google-news', 'eeat' ] ),
		},
		feed: {
			prefix: 'pwseo-feed-audit',
			countPrefix: 'pwseo-feed-count-',
			initAction: 'pwseo_feed_audit_init',
			runAction: 'pwseo_feed_audit_run',
			order: 'delivery feed-details feed-items linked-articles'.split(
				' '
			),
			autoExpand: new Set( [ 'linked-articles' ] ),
		},
	};
	const mode = MODES[ isFeed ? 'feed' : 'seo' ];
	const STATUS_ICONS = { green: '✓', yellow: '!', red: '✕' };
	const GAUGE_COLORS = {
		green: 'var(--wpds-color-background-indicator-success, #00a32a)',
		yellow: 'var(--wpds-color-background-indicator-warning, #dba617)',
		red: 'var(--wpds-color-background-indicator-error, #d63638)',
		pending: 'var(--wpds-color-stroke-surface-neutral, #c3c4c7)',
	};
	const HTML_ESC = {
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#39;',
	};
	const GAUGE_CIRC = 2 * Math.PI * 85;
	const MAX_CONCURRENT = 3;
	const STAGGER_DELAY = 300;

	const state = {
		runId: 0,
		sessionId: '',
		url: '',
		checks: [],
		results: {},
		cards: new Map(),
		completed: 0,
		activeFilter: 'all',
	};

	const byId = ( id ) => document.getElementById( id );
	const el = ( suffix ) => byId( `${ mode.prefix }-${ suffix }` );
	const escHtml = ( s ) =>
		String( s ?? '' ).replace( /[&<>"']/g, ( c ) => HTML_ESC[ c ] );
	const setText = ( node, text ) => {
		if ( node ) {
			node.textContent = String( text );
		}
	};
	const setShow = ( node, visible ) => {
		if ( node ) {
			node.style.display = visible ? '' : 'none';
		}
	};

	async function postAjax( params ) {
		const res = await fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams( params ),
		} );
		const data = await res.json().catch( () => null );
		if ( data && typeof data === 'object' ) {
			return data;
		}
		throw new Error( `HTTP ${ res.status }` );
	}

	const setBrowserUrl = ( url ) =>
		window.history?.replaceState?.(
			{ auditUrl: url },
			'',
			url
				? `${ cfg.pageUrl }&url=${ encodeURIComponent( url ) }`
				: cfg.pageUrl
		);

	function updateGauge( score, status ) {
		const circle = el( 'gauge-circle' );
		if ( circle ) {
			circle.style.strokeDashoffset = String(
				GAUGE_CIRC * ( 1 - score / 100 )
			);
			circle.style.stroke =
				GAUGE_COLORS[ status ] || GAUGE_COLORS.pending;
		}
		setText( el( 'gauge-score' ), score );
	}

	function updateProgress( withGauge = true ) {
		const counts = { all: 0, green: 0, yellow: 0, red: 0 };
		let totalScore = 0;
		let scored = 0;

		for ( const res of Object.values( state.results ) ) {
			if ( res.status === 'hidden' ) {
				continue;
			}
			counts[ res.status ] = ( counts[ res.status ] || 0 ) + 1;
			counts.all++;
			if ( res.score !== null ) {
				totalScore += res.score;
				scored++;
			}
		}
		for ( const [ k, v ] of Object.entries( counts ) ) {
			setText( byId( `${ mode.countPrefix }${ k }` ), v );
		}
		if ( withGauge ) {
			const score = scored ? Math.round( totalScore / scored ) : 0;
			let status = 'red';
			if ( score > 90 ) {
				status = 'green';
			} else if ( score > 50 ) {
				status = 'yellow';
			}
			updateGauge( score, status );
		}
	}

	function setActionLinks( url, editUrl ) {
		el( 'action-open' )?.setAttribute( 'href', url );
		if ( editUrl ) {
			el( 'action-edit' )?.setAttribute( 'href', editUrl );
		}
		setShow( el( 'action-edit-wrap' ), Boolean( editUrl ) );
	}

	function applyFilter( card ) {
		const status = card.dataset.status;
		card.classList.toggle(
			'pwseo-audit__hidden',
			state.activeFilter !== 'all' &&
				status !== state.activeFilter &&
				status !== 'running'
		);
	}

	function setActiveFilter( filter ) {
		state.activeFilter = filter;
		document
			.querySelectorAll( '.pwseo-audit__filter-btn' )
			.forEach( ( btn ) =>
				btn.classList.toggle(
					'pwseo-audit__filter-btn--active',
					btn.dataset.filter === filter
				)
			);
		state.cards.forEach( applyFilter );
	}

	function setView( isResults ) {
		setShow( el( 'url-list' ), ! isResults );
		setShow( el( 'results' ), isResults );
		setShow( el( 'back' ), isResults );
		if ( ! isResults ) {
			state.runId++;
			setBrowserUrl( '' );
		}
	}

	function renderCheckPlaceholders() {
		const container = el( 'categories' );
		state.cards.clear();
		if ( ! container ) {
			return;
		}
		const grouped = {};
		for ( const check of state.checks ) {
			( grouped[ check.category ] ||= [] ).push( check );
		}
		const ordered = [
			...mode.order.filter( ( k ) => grouped[ k ] ),
			...Object.keys( grouped ).filter(
				( k ) => ! mode.order.includes( k )
			),
		];

		container.innerHTML = ordered
			.map( ( cat ) => {
				const label =
					cfg.i18n[ cat ] ||
					cat
						.replace( /-/g, ' ' )
						.replace( /\b\w/g, ( c ) => c.toUpperCase() );
				const cards = grouped[ cat ]
					.map(
						( c ) =>
							`<div class="pwseo-audit__check pwseo-audit__check--running" data-check-id="${ escHtml( c.id ) }" data-status="running">` +
							'<div class="pwseo-audit__check-header">' +
							'<span class="pwseo-audit__check-status pwseo-audit__check-status--running"><span class="pwseo-audit__spinner"></span></span>' +
							`<div class="pwseo-audit__check-info"><div class="pwseo-audit__check-name">${ escHtml( c.name ) }</div><div class="pwseo-audit__check-desc">${ escHtml( c.description ) }</div></div>` +
							'<span class="pwseo-audit__check-toggle dashicons dashicons-arrow-down-alt2"></span>' +
							'</div><div class="pwseo-audit__check-detail"></div></div>'
					)
					.join( '' );
				return `<div class="pwseo-audit__category" data-category="${ escHtml( cat ) }"><h3 class="pwseo-audit__category-title">${ escHtml( label ) }</h3><div class="pwseo-audit__checks">${ cards }</div></div>`;
			} )
			.join( '' );

		container
			.querySelectorAll( '.pwseo-audit__check' )
			.forEach( ( card ) => {
				state.cards.set( card.dataset.checkId, card );
			} );
	}

	function updateCheckCard( checkId, res ) {
		const card = state.cards.get( checkId );
		if ( ! card ) {
			return;
		}
		if ( res.status === 'hidden' ) {
			card.remove();
			state.cards.delete( checkId );
			return;
		}
		card.className = `pwseo-audit__check pwseo-audit__check--${ res.status }`;
		card.dataset.status = res.status;

		const statusEl = card.querySelector( '.pwseo-audit__check-status' );
		if ( statusEl ) {
			statusEl.className = `pwseo-audit__check-status pwseo-audit__check-status--${ res.status }`;
			statusEl.textContent = STATUS_ICONS[ res.status ] || '';
		}

		const detail = card.querySelector( '.pwseo-audit__check-detail' );
		if ( detail ) {
			detail.innerHTML = res.html;
			const cat = card.closest( '.pwseo-audit__category' )?.dataset
				.category;
			if ( mode.autoExpand.has( cat ) ) {
				detail.classList.add( 'pwseo-audit__check-detail--open' );
				card.querySelector(
					'.pwseo-audit__check-toggle'
				)?.classList.add( 'pwseo-audit__check-toggle--open' );
			}
		}
		applyFilter( card );
	}

	async function runSingleCheck( check, runId ) {
		let res = null;
		try {
			const data = await postAjax( {
				action: mode.runAction,
				_nonce: cfg.nonce,
				check_id: check.id,
				session_id: state.sessionId,
				url: state.url,
			} );
			res = data.success ? data.data.result : null;
		} catch {
			res = null;
		}
		if ( runId !== state.runId ) {
			return;
		}
		res ||= {
			status: 'red',
			html: `<p>${ escHtml( cfg.i18n.checkError ) }</p>`,
			score: 0,
		};
		state.results[ check.id ] = res;
		updateCheckCard( check.id, res );
	}

	function runChecksStaggered( runId ) {
		let next = 0;
		function worker() {
			if ( runId !== state.runId || next >= state.checks.length ) {
				return;
			}
			runSingleCheck( state.checks[ next++ ], runId ).finally( () => {
				if ( runId !== state.runId ) {
					return;
				}
				state.completed++;
				updateProgress();
				if ( state.completed >= state.checks.length ) {
					setText( el( 'status-text' ), cfg.i18n.complete );
				} else {
					worker();
				}
			} );
		}
		const count = Math.min( MAX_CONCURRENT, state.checks.length );
		for ( let i = 0; i < count; i++ ) {
			window.setTimeout( worker, i * STAGGER_DELAY );
		}
	}

	async function startAudit( url ) {
		const input = el( 'url' );
		if ( ! /^https?:\/\/.+/i.test( url ) ) {
			input?.setCustomValidity( cfg.i18n.invalidUrl );
			input?.reportValidity();
			return;
		}
		input?.setCustomValidity( '' );

		const runId = ++state.runId;
		Object.assign( state, {
			url,
			results: {},
			completed: 0,
			checks: [],
		} );
		state.cards.clear();
		setActiveFilter( 'all' );
		setView( true );
		setBrowserUrl( url );
		updateGauge( 0, 'pending' );
		setText( el( 'status-text' ), cfg.i18n.running );
		const container = el( 'categories' );
		if ( container ) {
			container.innerHTML = '';
		}
		updateProgress( false );
		setActionLinks( url, '' );

		try {
			const res = await postAjax( {
				action: mode.initAction,
				_nonce: cfg.nonce,
				url,
			} );
			if ( runId !== state.runId ) {
				return;
			}
			if ( ! res.success ) {
				setText( el( 'status-text' ), res.data || cfg.i18n.fetchError );
				return;
			}
			state.sessionId = res.data.session_id;
			state.checks = res.data.checks;
			setActionLinks( url, res.data.edit_url || '' );
			renderCheckPlaceholders();
			runChecksStaggered( runId );
		} catch {
			if ( runId === state.runId ) {
				setText( el( 'status-text' ), cfg.i18n.fetchError );
			}
		}
	}

	function init() {
		const urlInput = el( 'url' );
		const startBtn = el( 'start' );
		startBtn?.addEventListener( 'click', () => {
			const url = urlInput?.value.trim();
			if ( url ) {
				startAudit( url );
			}
		} );
		urlInput?.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
				startBtn?.click();
			}
		} );
		el( 'back' )?.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			setView( false );
		} );

		document.addEventListener( 'click', ( event ) => {
			const runBtn = event.target.closest( '.pwseo-audit__run-btn' );
			if ( runBtn ) {
				event.preventDefault();
				const url = runBtn.dataset.url || '';
				if ( urlInput ) {
					urlInput.value = url;
				}
				startAudit( url );
				return;
			}
			const filterBtn = event.target.closest(
				'.pwseo-audit__filter-btn'
			);
			if ( filterBtn ) {
				setActiveFilter( filterBtn.dataset.filter || 'all' );
				return;
			}
			const header = event.target.closest( '.pwseo-audit__check-header' );
			if ( header ) {
				header
					.closest( '.pwseo-audit__check' )
					?.querySelector( '.pwseo-audit__check-detail' )
					?.classList.toggle( 'pwseo-audit__check-detail--open' );
				header
					.querySelector( '.pwseo-audit__check-toggle' )
					?.classList.toggle( 'pwseo-audit__check-toggle--open' );
			}
		} );

		if ( cfg.auditUrl && urlInput ) {
			urlInput.value = cfg.auditUrl;
			if ( ! isFeed || cfg.hasAuditUrl ) {
				startAudit( cfg.auditUrl );
			}
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
