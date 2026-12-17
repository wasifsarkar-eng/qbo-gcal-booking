/* global QGB */
( function () {
	'use strict';

	const root = document.querySelector( '[data-qgb-booking]' );
	if ( ! root || typeof QGB === 'undefined' ) {
		return;
	}

	const state = { services: [], service: null, month: null, date: null, slot: null, details: null, option: null, timezone: '' };
	const $ = ( sel ) => root.querySelector( sel );
	const alertBox = $( '.qgb-alert' );
	const esc = ( s ) => String( s ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ] ) );
	const money = ( n ) => new Intl.NumberFormat( QGB.locale, { style: 'currency', currency: state.currency || 'USD' } ).format( n );

	function showError( msg ) {
		alertBox.textContent = msg || QGB.i18n.error;
		alertBox.hidden = false;
		alertBox.scrollIntoView( { block: 'nearest' } );
	}
	function clearError() {
		alertBox.hidden = true;
	}

	async function api( path, opts = {} ) {
		const res = await fetch( QGB.api + path, Object.assign( { headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin' }, opts ) );
		const data = await res.json().catch( () => ( {} ) );
		if ( ! res.ok ) {
			const err = new Error( data.message || QGB.i18n.error );
			err.code = data.code;
			throw err;
		}
		return data;
	}

	function go( step ) {
		clearError();
		root.querySelectorAll( '[data-step]' ).forEach( ( el ) => {
			el.hidden = Number( el.dataset.step ) !== step;
		} );
		root.querySelectorAll( '[data-step-label]' ).forEach( ( el ) => {
			el.classList.toggle( 'is-active', Number( el.dataset.stepLabel ) === step );
			el.classList.toggle( 'is-done', Number( el.dataset.stepLabel ) < step );
		} );
		state.step = step;
	}

	root.querySelectorAll( '[data-back]' ).forEach( ( b ) => b.addEventListener( 'click', () => go( state.step - 1 ) ) );

	/* Step 1: services */
	async function loadServices() {
		try {
			const data = await api( '/services' );
			state.services = data.services;
			state.timezone = data.timezone;
			state.currency = data.currency;
			const box = $( '[data-services]' );
			if ( ! data.services.length ) {
				box.innerHTML = '<p class="qgb-muted">' + esc( QGB.i18n.noSlots ) + '</p>';
				return;
			}
			box.innerHTML = data.services.map( ( s ) => `
				<button type="button" class="qgb-card" data-service="${ s.id }">
					<strong>${ esc( s.name ) }</strong>
					<span>${ s.duration_min } min · ${ money( s.price ) }</span>
					${ s.description ? `<small>${ esc( s.description ) }</small>` : '' }
				</button>` ).join( '' );
			box.querySelectorAll( '[data-service]' ).forEach( ( b ) => b.addEventListener( 'click', () => {
				state.service = state.services.find( ( s ) => String( s.id ) === b.dataset.service );
				state.slot = null;
				const now = new Date();
				state.month = new Date( now.getFullYear(), now.getMonth(), 1 );
				$( '[data-tz-note]' ).textContent = 'Times shown in ' + state.timezone;
				go( 2 );
				renderCalendar();
			} ) );
		} catch ( e ) {
			showError( e.message );
		}
	}

	/* Step 2: calendar + slots */
	const ym = ( d ) => d.getFullYear() + '-' + String( d.getMonth() + 1 ).padStart( 2, '0' );

	async function renderCalendar() {
		const grid = $( '[data-cal-grid]' );
		const m = state.month;
		$( '[data-cal-title]' ).textContent = m.toLocaleDateString( QGB.locale, { month: 'long', year: 'numeric' } );
		grid.innerHTML = '<p class="qgb-muted">' + esc( QGB.i18n.loading ) + '</p>';
		$( '[data-slots]' ).innerHTML = '';
		let days = [];
		try {
			days = ( await api( `/days?service_id=${ state.service.id }&month=${ ym( m ) }` ) ).days;
		} catch ( e ) {
			showError( e.message );
		}
		const first = new Date( m.getFullYear(), m.getMonth(), 1 ).getDay();
		const count = new Date( m.getFullYear(), m.getMonth() + 1, 0 ).getDate();
		let html = [ 'S', 'M', 'T', 'W', 'T', 'F', 'S' ].map( ( d ) => `<span class="qgb-dow">${ d }</span>` ).join( '' );
		for ( let i = 0; i < first; i++ ) {
			html += '<span></span>';
		}
		for ( let d = 1; d <= count; d++ ) {
			const iso = ym( m ) + '-' + String( d ).padStart( 2, '0' );
			const open = days.includes( iso );
			html += `<button type="button" class="qgb-day${ state.date === iso ? ' is-selected' : '' }" data-date="${ iso }" ${ open ? '' : 'disabled' }>${ d }</button>`;
		}
		grid.innerHTML = html;
		grid.querySelectorAll( '[data-date]' ).forEach( ( b ) => b.addEventListener( 'click', () => {
			state.date = b.dataset.date;
			grid.querySelectorAll( '.qgb-day' ).forEach( ( x ) => x.classList.toggle( 'is-selected', x === b ) );
			loadSlots();
		} ) );
	}

	$( '[data-cal-prev]' ).addEventListener( 'click', () => {
		const now = new Date();
		const prev = new Date( state.month.getFullYear(), state.month.getMonth() - 1, 1 );
		if ( prev >= new Date( now.getFullYear(), now.getMonth(), 1 ) ) {
			state.month = prev;
			renderCalendar();
		}
	} );
	$( '[data-cal-next]' ).addEventListener( 'click', () => {
		state.month = new Date( state.month.getFullYear(), state.month.getMonth() + 1, 1 );
		renderCalendar();
	} );

	async function loadSlots() {
		const box = $( '[data-slots]' );
		box.innerHTML = '<p class="qgb-muted">' + esc( QGB.i18n.loading ) + '</p>';
		try {
			const data = await api( `/slots?service_id=${ state.service.id }&date=${ state.date }` );
			if ( ! data.slots.length ) {
				box.innerHTML = '<p class="qgb-muted">' + esc( QGB.i18n.noSlots ) + '</p>';
				return;
			}
			box.innerHTML = data.slots.map( ( s ) => `<button type="button" class="qgb-slot" data-start="${ esc( s.start ) }">${ esc( s.label ) }</button>` ).join( '' );
			box.querySelectorAll( '[data-start]' ).forEach( ( b ) => b.addEventListener( 'click', () => {
				state.slot = { start: b.dataset.start, label: b.textContent };
				go( 3 );
			} ) );
		} catch ( e ) {
			showError( e.message );
		}
	}

	/* Step 3: details */
	$( '[data-details]' ).addEventListener( 'submit', ( ev ) => {
		ev.preventDefault();
		const f = ev.target;
		if ( ! f.reportValidity() ) {
			return;
		}
		state.details = Object.fromEntries( new FormData( f ).entries() );
		renderOptions();
		go( 4 );
	} );

	/* Step 4: payment options with server-computed amounts */
	function renderOptions() {
		const s = state.service;
		$( '[data-summary]' ).innerHTML = `<p><strong>${ esc( s.name ) }</strong> — ${ esc( state.date ) } ${ esc( state.slot.label ) } (${ esc( state.timezone ) })</p>`;
		const opts = Object.keys( s.options );
		$( '[data-options]' ).innerHTML = opts.map( ( key ) => {
			const q = s.options[ key ];
			return `<label class="qgb-option"><input type="radio" name="payment_option" value="${ key }">
				<span><strong>${ esc( QGB.labels[ key ] || key ) }</strong>
				<small>${ esc( QGB.i18n.dueNow ) }: ${ money( q.due_now ) } · ${ esc( q.due_later_on === 'onsite' ? QGB.i18n.dueOnsite : QGB.i18n.dueLater ) }: ${ money( q.due_later ) }</small></span></label>`;
		} ).join( '' );
		$( '[data-quote]' ).innerHTML = '';
		$( '[data-submit]' ).disabled = true;
		root.querySelectorAll( 'input[name="payment_option"]' ).forEach( ( r ) => r.addEventListener( 'change', () => selectOption( r.value ) ) );
	}

	async function selectOption( option ) {
		state.option = option;
		$( '[data-submit]' ).disabled = true;
		try {
			const q = await api( '/quote', { method: 'POST', body: JSON.stringify( { service_id: state.service.id, payment_option: option } ) } );
			const later = q.due_later_on === 'onsite' ? QGB.i18n.dueOnsite : QGB.i18n.dueLater;
			$( '[data-quote]' ).innerHTML = `<table class="qgb-table">
				<tr><th>${ esc( QGB.i18n.total ) }</th><td>${ money( q.total ) }${ q.tax_total > 0 ? ` <small>(${ esc( QGB.i18n.tax ) } ${ money( q.tax_total ) })</small>` : '' }</td></tr>
				<tr><th>${ esc( QGB.i18n.dueNow ) }</th><td><strong>${ money( q.due_now ) }</strong></td></tr>
				<tr><th>${ esc( later ) }</th><td>${ money( q.due_later ) }</td></tr></table>`;
			$( '[data-submit]' ).disabled = false;
		} catch ( e ) {
			showError( e.message );
		}
	}

	$( '[data-submit]' ).addEventListener( 'click', async ( ev ) => {
		const btn = ev.currentTarget;
		btn.disabled = true;
		clearError();
		try {
			const res = await api( '/bookings', {
				method: 'POST',
				body: JSON.stringify( Object.assign( {}, state.details, { service_id: state.service.id, start: state.slot.start, payment_option: state.option } ) ),
			} );
			if ( res.status === 'pending_payment' ) {
				window.location.assign( res.status_url );
				return;
			}
			$( '[data-done]' ).innerHTML = `<div class="qgb-notice qgb-success"><strong>${ esc( 'Booking ' + res.reference ) }</strong>
				<p>${ res.status === 'confirmed' ? 'Your booking is confirmed. Payment is due on-site.' : 'Your request was received and is awaiting confirmation.' }</p>
				<p><a href="${ esc( res.status_url ) }">View booking</a></p></div>`;
			go( 5 );
		} catch ( e ) {
			btn.disabled = false;
			showError( e.message );
			if ( e.code === 'slot_unavailable' ) {
				go( 2 );
				loadSlots();
				showError( e.message );
			}
		}
	} );

	loadServices();
}() );
