/* Tessara Site Link Audit - Admin JS */
/* global tslaAdmin */
(function () {
	"use strict";

	function all( selector ) {
		return Array.prototype.slice.call( document.querySelectorAll( selector ) );
	}

	function onDelegatedClick( selector, handler ) {
		document.addEventListener(
			"click",
			function ( e ) {
				var node = e.target;
				if ( node && node.nodeType !== 1 ) {
					node = node.parentElement; }
				while ( node && node !== document ) {
					if ( node.nodeType === 1 && node.matches( selector ) ) {
						handler.call( node, e );
						return;
					}
					node = node.parentNode;
				}
			}
		);
	}

	// V2-FIX1: activate a tab by href target (#tsla-links or #tsla-settings)
	function tslaActivateTab( target ) {
		all( ".tsla-tab-link" ).forEach(
			function ( el ) {
				el.classList.remove( "active" ); }
		);
		all( ".tsla-tab-content" ).forEach(
			function ( el ) {
				el.style.display = "none"; }
		);
		if ( typeof target !== "string" || target === "" ) {
			return; }
		all( ".tsla-tab-link" ).forEach(
			function ( el ) {
				if ( el.getAttribute( "href" ) === target ) {
					el.classList.add( "active" ); }
			}
		);
		all( target ).forEach(
			function ( el ) {
				if ( window.getComputedStyle( el ).display === "none" ) {
						el.style.display = "";
					if ( window.getComputedStyle( el ).display === "none" ) {
						el.style.display = "block"; }
				}
			}
		);
		if ( target === "#tsla-settings" ) {
			var email = document.querySelector( "#tsla-settings input[name='tsla_site_key'], #tsla-settings input[type='email']" );
			if ( email ) {
				email.focus(); }
		}
	}

	// V2-FIX1: check URL hash or ?tab=settings query param on page load
	function tslaCheckLocationForSettingsTab() {
		if ( "#tsla-settings" === window.location.hash ) {
			tslaActivateTab( "#tsla-settings" );
			return;
		}
		try {
			var params = new URLSearchParams( window.location.search );
			if ( "settings" === params.get( "tab" ) ) {
				tslaActivateTab( "#tsla-settings" );
			}
		} catch (e) {
		}
	}

	function ready( callback ) {
		if ( document.readyState === "loading" ) {
			document.addEventListener(
				"DOMContentLoaded",
				function () {
					window.setTimeout( callback, 0 );
				},
				{ once: true }
			);
		} else {
			window.setTimeout( callback, 0 );
		}
	}

	ready(
		function () {

			// Tab switching
			all( ".tsla-tab-link" ).forEach(
				function ( link ) {
					link.addEventListener(
						"click",
						function ( e ) {
							e.preventDefault();
							var target = link.getAttribute( "href" );
							tslaActivateTab( target );
						}
					);
				}
			);

			// V2-FIX1: .tsla-open-settings click (CTA button in Broken Links tab)
			onDelegatedClick(
				".tsla-open-settings, a[href='#tsla-settings']",
				function ( e ) {
					e.preventDefault();
					tslaActivateTab( "#tsla-settings" );
				}
			);

			// V2-FIX1: hashchange listener
			window.addEventListener(
				"hashchange",
				function () {
					if ( "#tsla-settings" === window.location.hash ) {
						tslaActivateTab( "#tsla-settings" );
					}
				}
			);

			// V2-FIX1: check on page load
			tslaCheckLocationForSettingsTab();

			// Dismiss status notices
			onDelegatedClick(
				".tsla-notice .notice-dismiss",
				function () {
					var notice = this.closest( ".tsla-notice" );
					if ( ! notice ) {
						return; }
					if ( typeof notice.animate === "function" ) {
						var animation      = notice.animate( [ { opacity: 1 }, { opacity: 0 } ], { duration: 200 } );
						animation.onfinish = function () {
							notice.style.display = "none"; };
					} else {
						window.setTimeout(
							function () {
								notice.style.display = "none"; },
							200
						);
					}
				}
			);

			// Review card: either button stores the choice and closes the card.
			onDelegatedClick(
				"[data-tsla-review]",
				function () {
					var card = this.closest( "#tsla-review-prompt" );
					var body = new URLSearchParams(
						{
							action: "tsla_review_prompt",
							nonce: card.getAttribute( "data-nonce" ),
							choice: this.getAttribute( "data-tsla-review" )
						}
					);
					function close( saved ) {
						card.hidden = saved;
					}
					close( true );
					window.fetch( tslaAdmin.ajaxUrl, { method: "POST", credentials: "same-origin", keepalive: true, body: body } ).then(
						function ( response ) {
							close( response.ok );
						},
						function () {
							close( false );
						}
					);
				}
			);

		}
	);

}());

/* W61A-TABLE-SEARCH-FILTER-SORT: client-side search, status filter and column
 * sort over the rendered rows. Vanilla JS, no network, scales to hundreds of
 * rows (single pass per keystroke over already-rendered <tr> elements). */
(function () {
	"use strict";

	function tslaText(cell) {
		return (cell ? cell.textContent : "").trim().toLowerCase();
	}

	function tslaInitLinksTable() {
		var table  = document.querySelector( ".tsla-links-table" );
		var search = document.getElementById( "tsla-link-search" );
		var filter = document.getElementById( "tsla-link-filter" );
		var count  = document.getElementById( "tsla-link-count" );
		if ( ! table || ! search || ! filter) {
			return;
		}
		var tbody = table.querySelector( "tbody" );
		var rows  = Array.prototype.slice.call( tbody.querySelectorAll( "tr" ) );

		function applyFilters() {
			var q      = search.value.trim().toLowerCase();
			var status = filter.value;
			var shown  = 0;
			for (var i = 0; i < rows.length; i++) {
				var row           = rows[i];
				var urlTxt        = tslaText( row.cells[0] );
				var postTxt       = tslaText( row.cells[1] );
				var statusTxt     = tslaText( row.cells[2] );
				var ok            = ( ! q || urlTxt.indexOf( q ) !== -1 || postTxt.indexOf( q ) !== -1) &&
						( ! status || statusTxt === status);
				row.style.display = ok ? "" : "none";
				if (ok) {
					shown++; }
			}
			if (count) {
				count.textContent = shown + " of " + rows.length + " links shown";
			}
		}

		search.addEventListener( "input", applyFilters );
		filter.addEventListener( "change", applyFilters );
		applyFilters();

		// Column sort: click a sortable header to sort, click again to reverse.
		var headers = table.querySelectorAll( "th.tsla-sortable" );
		Array.prototype.forEach.call(
			headers,
			function (th, idx) {
				th.addEventListener(
					"click",
					function () {
						var dir = th.getAttribute( "data-dir" ) === "asc" ? "desc" : "asc";
						Array.prototype.forEach.call(
							headers,
							function (h) {
								h.removeAttribute( "data-dir" );
								var arrow = h.querySelector( ".tsla-sort-arrow" );
								if (arrow) {
									arrow.textContent = ""; }
							}
						);
						th.setAttribute( "data-dir", dir );
						var myArrow = th.querySelector( ".tsla-sort-arrow" );
						if (myArrow) {
							myArrow.textContent = dir === "asc" ? "▲" : "▼"; }
						var col     = idx;
						var numeric = th.getAttribute( "data-sort" ) === "number";
						rows.sort(
							function (a, b) {
								var av = tslaText( a.cells[col] );
								var bv = tslaText( b.cells[col] );
								if (numeric) {
									av = parseFloat( av ) || 0;
									bv = parseFloat( bv ) || 0;
									return dir === "asc" ? av - bv : bv - av;
								}
								if (av === bv) {
									return 0; }
								return (av < bv ? -1 : 1) * (dir === "asc" ? 1 : -1);
							}
						);
						for (var i = 0; i < rows.length; i++) {
							tbody.appendChild( rows[i] );
						}
					}
				);
			}
		);
	}

	if (document.readyState === "loading") {
		document.addEventListener( "DOMContentLoaded", tslaInitLinksTable );
	} else {
		tslaInitLinksTable();
	}
}());
