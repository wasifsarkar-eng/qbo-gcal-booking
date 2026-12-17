/* global QGBPay, QGBStatus */
( function () {
	'use strict';

	/* Booking status polling: state changes only when the server has verified payment with QuickBooks. */
	const statusRoot = document.querySelector( '[data-qgb-status]' );
	if ( statusRoot && typeof QGBStatus !== 'undefined' ) {
		const pending = () => [ 'pending_payment', 'pending_approval' ].includes( statusRoot.dataset.state );
		let delay = 4000;
		const poll = async () => {
			try {
				const res = await fetch( QGBStatus.url, { credentials: 'same-origin' } );
				if ( res.ok ) {
					const s = await res.json();
					statusRoot.dataset.state = s.status;
					statusRoot.querySelector( '[data-msg]' ).textContent = s.message;
					statusRoot.querySelector( '[data-paid]' ).textContent = s.paid;
					statusRoot.querySelector( '[data-balance]' ).textContent = s.balance;
					const co = statusRoot.querySelector( '[data-checkout]' );
					const prep = statusRoot.querySelector( '[data-preparing]' );
					if ( s.checkout_url ) {
						statusRoot.querySelector( '[data-checkout-link]' ).href = s.checkout_url;
					}
					co.hidden = ! s.checkout_url;
					prep.hidden = ! ( s.status === 'pending_payment' && ! s.checkout_url );
				}
			} catch ( e ) {
				/* keep polling */
			}
			delay = Math.min( delay * 1.3, 30000 );
			if ( pending() ) {
				setTimeout( poll, delay );
			}
		};
		if ( pending() ) {
			setTimeout( poll, delay );
		}
	}

	/* Strict balance mode: tokenize the card directly with Intuit, then send only the token. */
	const form = document.querySelector( '[data-card-form]' );
	if ( ! form || typeof QGBPay === 'undefined' ) {
		return;
	}
	const alertBox = form.querySelector( '.qgb-alert' );
	form.addEventListener( 'submit', async ( ev ) => {
		ev.preventDefault();
		const btn = form.querySelector( 'button[type="submit"]' );
		btn.disabled = true;
		alertBox.hidden = true;
		const v = ( k ) => form.querySelector( `[data-card="${ k }"]` ).value.trim();
		try {
			const tokenRes = await fetch( QGBPay.tokensUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { card: { name: v( 'name' ), number: v( 'number' ).replace( /\s+/g, '' ), expMonth: v( 'expMonth' ), expYear: v( 'expYear' ), cvc: v( 'cvc' ), address: { postalCode: v( 'postalCode' ) } } } ),
			} );
			const tokenData = await tokenRes.json();
			if ( ! tokenRes.ok || ! tokenData.value ) {
				throw new Error( QGBPay.error );
			}
			form.querySelectorAll( '[data-card]' ).forEach( ( i ) => ( i.value = '' ) );
			const res = await fetch( QGBPay.chargeUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify( { link: QGBPay.link, card_token: tokenData.value } ),
			} );
			const data = await res.json();
			if ( ! res.ok ) {
				throw new Error( data.message || QGBPay.error );
			}
			form.outerHTML = '<div class="qgb-notice qgb-success"><strong>' + ( data.message || 'Paid' ) + '</strong></div>';
		} catch ( e ) {
			alertBox.textContent = e.message;
			alertBox.hidden = false;
			btn.disabled = false;
		}
	} );
}() );
