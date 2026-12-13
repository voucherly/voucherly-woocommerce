const walletsOf = ( entry ) => {
	const code = entry.includes( ':' ) ? entry.split( ':' )[ 1 ] : entry;
	if ( code === 'GPAY' || code === 'googlepay' ) {
		return [ 'googlePay' ];
	}
	if ( code === 'APLPAY' || code === 'applepay' ) {
		return [ 'applePay' ];
	}

	// A PSP's express button, or a whole gateway, shows whichever wallet the browser has.
	return [ 'applePay', 'googlePay' ];
};

// Voucherly.js checks once per page, in a hidden frame of its own, which wallets this browser can pay with, before any Payment exists.
export const canPayWithRow = ( config, row ) => {
	if ( ! window.Voucherly ) {
		return Promise.resolve( false );
	}

	// An older Voucherly.js cannot tell, so the row stays and the wallet's own component says what is possible.
	if ( typeof window.Voucherly.canMakePayment !== 'function' ) {
		return Promise.resolve( true );
	}

	return window.Voucherly.canMakePayment( { publicKey: config.publicKey, baseUrl: config.baseUrl || undefined } )
		.then( ( wallets ) => row.allowed.some( ( entry ) => walletsOf( entry ).some( ( wallet ) => wallets && wallets[ wallet ] ) ) )
		.catch( () => false );
};
