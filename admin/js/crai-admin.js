/**
 * Chat Radar — AI Crawler Tracking: settings page script.
 *
 * Handles the "Send test event" button. Data (AJAX URL, nonce, strings) comes
 * from wp_localize_script as window.craiAdmin.
 */
( function () {
	'use strict';

	var config = window.craiAdmin;
	if ( ! config ) {
		return;
	}

	var button = document.getElementById( 'crai-send-test' );
	var result = document.getElementById( 'crai-test-result' );
	var pill = document.getElementById( 'crai-pill' );
	var tbody = document.getElementById( 'crai-hits-body' );

	if ( ! button || ! result ) {
		return;
	}

	function setResult( message, ok ) {
		result.textContent = message;
		result.className = 'crai-test-result' + ( ok === true ? ' is-ok' : '' ) + ( ok === false ? ' is-error' : '' );
	}

	function cell( text, className ) {
		var td = document.createElement( 'td' );
		if ( className ) {
			td.className = className;
			var code = document.createElement( 'code' );
			code.textContent = text;
			td.appendChild( code );
		} else {
			td.textContent = text;
		}
		return td;
	}

	function renderRows( rows ) {
		if ( ! tbody || ! Array.isArray( rows ) ) {
			return;
		}
		while ( tbody.firstChild ) {
			tbody.removeChild( tbody.firstChild );
		}
		if ( rows.length === 0 ) {
			var empty = document.createElement( 'tr' );
			var td = cell( config.i18n.empty );
			td.colSpan = 5;
			empty.className = 'crai-empty';
			empty.appendChild( td );
			tbody.appendChild( empty );
			return;
		}
		rows.forEach( function ( row ) {
			var tr = document.createElement( 'tr' );
			tr.appendChild( cell( String( row.time || '' ) ) );
			tr.appendChild( cell( String( row.bot || '' ) ) );
			tr.appendChild( cell( String( row.path || '' ), 'crai-path' ) );
			tr.appendChild( cell( String( row.status || '' ) ) );
			tr.appendChild( cell( row.sent ? config.i18n.yes : config.i18n.no ) );
			tbody.appendChild( tr );
		} );
	}

	function updatePill( label, className ) {
		if ( ! pill || ! label ) {
			return;
		}
		pill.textContent = label;
		pill.className = 'crai-pill ' + ( className || '' );
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		setResult( config.i18n.sending, null );

		var body = new window.FormData();
		body.append( 'action', config.action );
		body.append( 'nonce', config.nonce );

		window.fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				var data = json && json.data ? json.data : {};
				setResult( data.message || config.i18n.failed, !! ( json && json.success ) );
				updatePill( data.pillLabel, data.pillClass );
				renderRows( data.rows );
			} )
			.catch( function () {
				setResult( config.i18n.failed, false );
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );
}() );
