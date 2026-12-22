import { createPortal, useEffect, useRef, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { dispatch, select, subscribe, useSelect } from '@wordpress/data';
import { getSetting } from '@woocommerce/settings';
import { canPayWithRow } from '../express';

// One Payment per checkout session, shared by every row: concurrent requests would each create one.
let pending = null;
let mounted = null;
let expressMounted = null;

// Voucherly no longer writes what meal vouchers can pay inside the component: the meal-voucher row's label shows it, as the component reports it when ready.
let mealVoucherSummary = null;
const summaryListeners = new Set();

const setMealVoucherSummary = ( summary ) => {
	mealVoucherSummary = summary || null;
	summaryListeners.forEach( ( listener ) => listener( mealVoucherSummary ) );
};

// A cart changed after a partial payment blocks every row until the customer puts it back or cancels the Payment, which then starts a new generation.
let paymentState = { blocked: null, paid: null, generation: 0 };
const paymentStateListeners = new Set();

const setPaymentState = ( patch ) => {
	paymentState = { ...paymentState, ...patch };
	paymentStateListeners.forEach( ( listener ) => listener( paymentState ) );
};

const usePaymentState = () => {
	const [ state, setState ] = useState( paymentState );

	useEffect( () => {
		paymentStateListeners.add( setState );
		setState( paymentState );

		return () => paymentStateListeners.delete( setState );
	}, [] );

	return state;
};

let pendingKey = null;

const requestPayment = ( config, details, cart ) => {
	const key = details + cart;
	if ( pending ) {
		// Concurrent requests would each create a Payment, so a newer cart or newer billing and shipping details wait for the request in flight.
		return pendingKey === key ? pending : pending.catch( () => {} ).then( () => requestPayment( config, details, cart ) );
	}

	const body = new FormData();
	body.append( 'security', config.nonce );
	Object.entries( JSON.parse( details ) ).forEach( ( [ type, address ] ) =>
		Object.entries( address ).forEach( ( [ field, value ] ) => body.append( type + '[' + field + ']', value ) )
	);
	pendingKey = key;

	pending = fetch( config.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } )
		.then( ( response ) => response.json() )
		.then( ( json ) => {
			if ( ! json.success ) {
				const error = new Error( ( json.data && json.data.message ) || config.unavailableMessage );
				error.cancellable = !! ( json.data && json.data.cancellable );
				if ( error.cancellable ) {
					setPaymentState( { blocked: error.message, paid: null } );
				}

				throw error;
			}

			const paid = json.data.paidMessage || null;
			if ( paymentState.blocked || paymentState.paid !== paid ) {
				setPaymentState( { blocked: null, paid } );
			}

			return json.data.paymentId;
		} )
		.finally( () => {
			pending = null;
		} );

	return pending;
};

const addressFields = [ 'first_name', 'last_name', 'company', 'email', 'phone', 'address_1', 'address_2', 'postcode', 'city', 'state', 'country' ];

const pickAddress = ( address ) => {
	const picked = {};
	addressFields.forEach( ( field ) => {
		if ( address && address[ field ] ) {
			picked[ field ] = address[ field ];
		}
	} );

	return picked;
};

// Kept as a string, so React sees a change only when a detail changes, and sent a second after the customer stops typing.
// The cart store is read rather than the billing prop, which does not change when only the shipping address does.
const useCheckoutDetails = () => {
	const details = useSelect( ( storeSelect ) => {
		const data = storeSelect( 'wc/store/cart' ).getCustomerData();

		return JSON.stringify( { billing: pickAddress( data.billingAddress ), shipping: pickAddress( data.shippingAddress ) } );
	}, [] );
	const [ settled, setSettled ] = useState( details );

	useEffect( () => {
		const timer = setTimeout( () => setSettled( details ), 1000 );

		return () => clearTimeout( timer );
	}, [ details ] );

	return settled;
};

// Blocks gives payment methods the new total while the Store API is still changing the cart, so the session Payment is asked for only once the cart has settled.
const useSettledCart = () => {
	const cart = useSelect( ( storeSelect ) => {
		const store = storeSelect( 'wc/store/cart' );
		if ( store.hasPendingItemsOperations() || store.isApplyingCoupon() || store.isRemovingCoupon() || store.isShippingRateBeingSelected() || store.isCustomerDataUpdating() ) {
			return null;
		}

		const data = store.getCartData();

		return JSON.stringify( [ data.totals.total_price, data.items.map( ( item ) => [ item.key, item.quantity ] ) ] );
	}, [] );
	const [ settled, setSettled ] = useState( cart );

	useEffect( () => {
		if ( null !== cart ) {
			setSettled( cart );
		}
	}, [ cart ] );

	return settled;
};

// Hands the checkout back when the page already tells the customer what to do, such as after a partial payment or when the component asks for a payment method.
// Blocks shows a generic error when a failed checkout leaves no error notice, so the response carries one, removed once the checkout is idle.
const handBackResponse = ( message, type, context ) => {
	const unsubscribe = subscribe( () => {
		if ( ! select( 'wc/store/checkout' ).isIdle() ) {
			return;
		}

		unsubscribe();
		select( 'core/notices' )
			.getNotices( context )
			.filter( ( notice ) => notice.content === message )
			.forEach( ( notice ) => dispatch( 'core/notices' ).removeNotice( notice.id, context ) );
	} );

	return { type, message, messageContext: context };
};

// Read again after a partial payment, so the rows show what is paid and the way to cancel it.
const refreshPayment = () => setPaymentState( { generation: paymentState.generation + 1 } );

const CancelPaymentNotice = ( { config, message, status, context } ) => {
	const [ busy, setBusy ] = useState( false );

	const cancel = ( event ) => {
		event.preventDefault();
		if ( busy || ! window.confirm( config.cancelConfirm ) ) {
			return;
		}

		setBusy( true );
		const body = new FormData();
		body.append( 'security', config.nonce );

		fetch( config.cancelUrl, { method: 'POST', body, credentials: 'same-origin' } )
			.then( ( response ) => response.json() )
			.then( ( json ) => {
				if ( ! json.success ) {
					throw new Error( json.data && json.data.message );
				}

				dispatch( 'core/notices' ).createNotice( 'info', json.data.message, { context } );
				setPaymentState( { blocked: null, paid: null, generation: paymentState.generation + 1 } );
				// The meal-voucher row, hidden after the partial payment, comes back with the new Payment.
				dispatch( 'wc/store/cart' ).invalidateResolutionForStore();
			} )
			.catch( ( e ) => dispatch( 'core/notices' ).createNotice( 'error', ( e && e.message ) || config.unavailableMessage, { context } ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className={ 'wc-block-components-notice-banner is-' + status + ' voucherly-cancel-notice' } role={ 'error' === status ? 'alert' : 'status' }>
			<div className="wc-block-components-notice-banner__content">
				{ message }{ ' ' }
				<a href="#" role="button" aria-disabled={ busy } onClick={ cancel }>
					{ config.cancelLabel }
				</a>
			</div>
		</div>
	);
};

// One notice above the payment methods, as in the classic checkout, instead of one inside each row.
const paymentNoticeHost = () => {
	const step = document.querySelector( '.wc-block-checkout__payment-method .wc-block-components-checkout-step__content' );
	if ( ! step ) {
		return null;
	}

	let host = step.querySelector( ':scope > .voucherly-payment-notice' );
	if ( ! host ) {
		host = document.createElement( 'div' );
		host.className = 'voucherly-payment-notice';
		step.prepend( host );
	}

	return host;
};

const PaymentNotice = ( { config, context } ) => {
	const { blocked, paid } = usePaymentState();
	const [ host, setHost ] = useState( null );

	useEffect( () => setHost( paymentNoticeHost() ), [] );

	if ( ! ( blocked || paid ) ) {
		return null;
	}

	const notice = <CancelPaymentNotice config={ config } message={ blocked || paid } status={ blocked ? 'error' : 'info' } context={ context } />;

	return host ? createPortal( notice, host ) : notice;
};

const savedCards = () => Object.values( getSetting( 'customerPaymentMethods', {} ) || {} ).flat();

const savedCardId = ( token ) => {
	const card = savedCards().find( ( method ) => String( method.tokenId ) === String( token ) );

	return card && card.method ? card.method.voucherlyMethodId : undefined;
};

// With a saved card chosen in WooCommerce's own list, the component stays hidden and pays that card on the same Payment.
const RowContent = ( { config, row, eventRegistration, emitResponse, onSubmit, saved = false, token } ) => {
	const containerId = 'voucherly-component-voucherly_' + row.id;
	const tokenRef = useRef( token );
	tokenRef.current = token;
	const ready = useRef( null );
	const attempt = useRef( null );
	const submitRef = useRef( onSubmit );
	submitRef.current = onSubmit;

	const details = useCheckoutDetails();
	const cart = useSettledCart();
	const { blocked, generation } = usePaymentState();

	const settle = ( response ) => {
		if ( attempt.current ) {
			attempt.current( response );
			attempt.current = null;
		}
	};

	useEffect( () => {
		let cancelled = false;
		if ( null === cart ) {
			return;
		}

		requestPayment( config, details, cart )
			.then( ( paymentId ) => {
				// A changed cart updates the same Payment, and the component reloads it by itself.
				if ( cancelled || ( mounted && mounted.containerId === containerId && mounted.paymentId === paymentId ) ) {
					return;
				}

				let resolveReady;
				ready.current = new Promise( ( resolve ) => {
					resolveReady = resolve;
				} );

				window.Voucherly.init(
					{
						publicKey: config.publicKey,
						paymentId,
						containerId,
						baseUrl: config.baseUrl || undefined,
						redirect: 'always',
						returnUrl: config.returnUrl,
						onReady: ( e ) => {
							resolveReady();
							setMealVoucherSummary( e && e.mealVoucherSummary );
						},
						// A payment started inside the component before the order exists would close the Payment with no order for the callback to find.
						onLockedAttempt: () => submitRef.current(),
						onPaymentPartialComplete: () => {
							settle( handBackResponse( config.partialMessage, emitResponse.responseTypes.ERROR, emitResponse.noticeContexts.PAYMENTS ) );
							// The cart lists the rows still available, so the meal-voucher row leaves once vouchers cannot pay the rest.
							dispatch( 'wc/store/cart' ).invalidateResolutionForStore();
							refreshPayment();
						},
						onPaymentError: ( e ) =>
							settle( {
								type: emitResponse.responseTypes.ERROR,
								message: ( e && e.message ) || config.unavailableMessage,
								messageContext: emitResponse.noticeContexts.PAYMENTS,
							} ),
					},
					{
						showSubmitButton: false,
						locked: true,
						paymentGateways: {
							allowed: row.allowed,
							// The row's saved cards are already listed on top by WooCommerce.
							savedPaymentMethods: {
								save: config.saveOffer,
								show: savedCards().some( ( card ) => card.method && card.method.gateway === 'voucherly_' + row.id ) ? 'never' : 'auto',
							},
						},
					}
				);
				mounted = { containerId, paymentId };
			} )
			.catch( ( e ) => {
				// The component of a Payment that no longer matches the cart must not stay payable.
				if ( e.cancellable && mounted && mounted.containerId === containerId ) {
					window.Voucherly.destroyComponent( 'element' );
					mounted = null;
				}

				// A failed request is reported again by process_payment when the order is placed; Voucherly.js missing is not, so it is reported here.
				if ( ! window.Voucherly ) {
					dispatch( 'core/notices' ).createNotice( 'error', config.unavailableMessage, { context: emitResponse.noticeContexts.PAYMENTS } );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ cart, generation, details ] );

	useEffect(
		() => () => {
			if ( mounted && mounted.containerId === containerId ) {
				window.Voucherly.destroyComponent( 'element' );
				mounted = null;
			}
		},
		[]
	);

	// process_payment has joined the order to the Payment: the component is unlocked and pays it.
	useEffect(
		() =>
			eventRegistration.onCheckoutSuccess( () =>
				new Promise( ( resolve ) => {
					attempt.current = resolve;

					Promise.resolve( pending )
						.then( () => ready.current )
						.then( () => {
							window.Voucherly.configure( 'element', { locked: false } );

							if ( ! saved ) {
								return window.Voucherly.submit();
							}

							const customerPaymentMethodId = savedCardId( tokenRef.current );

							return customerPaymentMethodId ? window.Voucherly.submit( { customerPaymentMethodId } ) : { status: 'no_method' };
						} )
						.then( ( result ) => {
							const status = result && result.status;
							if ( status !== 'done' ) {
								// Locked again, the component pays only through Place order, which checks the cart against the Payment first.
								window.Voucherly.configure( 'element', { locked: true } );
								if ( saved ) {
									settle( { type: emitResponse.responseTypes.ERROR, message: config.savedCardUnavailableMessage, messageContext: emitResponse.noticeContexts.PAYMENTS } );
								} else if ( status === 'no_method' ) {
									// The component already shows what is missing, for example with the top-up panel open.
									settle( handBackResponse( config.choosePaymentMessage, emitResponse.responseTypes.ERROR, emitResponse.noticeContexts.PAYMENTS ) );
								} else {
									settle( { type: emitResponse.responseTypes.ERROR, message: config.unavailableMessage, messageContext: emitResponse.noticeContexts.PAYMENTS } );
								}

								return;
							}

							// Done means the attempt is over: its outcome comes from the callbacks, or the page leaves for the return URL or the method's own page.
							// Settling now would show Blocks' generic error until that redirect starts, so the checkout is handed back only if nothing else happens.
							setTimeout( () => settle( handBackResponse( config.choosePaymentMessage, emitResponse.responseTypes.ERROR, emitResponse.noticeContexts.PAYMENTS ) ), 5000 );
						} )
						.catch( () =>
							settle( { type: emitResponse.responseTypes.ERROR, message: config.unavailableMessage, messageContext: emitResponse.noticeContexts.PAYMENTS } )
						);
				} )
			),
		[ eventRegistration.onCheckoutSuccess ]
	);

	// The container stays in the page while blocked, so the component can mount in it as soon as the cart matches again.
	return (
		<>
			<PaymentNotice config={ config } context={ emitResponse.noticeContexts.PAYMENTS } />
			<div className="voucherly-component" id={ containerId } hidden={ !! blocked || saved } />
		</>
	);
};

const lastCheckoutError = () => {
	const notices = [ 'wc/checkout', 'wc/payment-area' ].flatMap( ( context ) => select( 'core/notices' ).getNotices( context ) );
	const error = notices.filter( ( notice ) => notice.status === 'error' ).pop();
	if ( ! error ) {
		return '';
	}

	const text = document.createElement( 'div' );
	text.innerHTML = error.content;

	return text.textContent.trim();
};

// Takes the place of Place order on a wallet row: the sheet opens on the customer's click, and the order is placed once the customer approves in it.
const WalletButton = ( { config, row, eventRegistration, emitResponse, onSubmit, validate, disabled } ) => {
	const containerId = 'voucherly-wallet-voucherly_' + row.id;
	const submitRef = useRef( onSubmit );
	submitRef.current = onSubmit;
	const validateRef = useRef( validate );
	validateRef.current = validate;
	const order = useRef( null );
	const attempt = useRef( null );
	// From the approval in the sheet to the outcome, the button stays live while WooCommerce marks itself busy: a 3D Secure challenge opens inside it.
	const [ paying, setPaying ] = useState( false );
	// The row's canMakePayment cannot be taken back once Blocks has listed it, so a wallet that draws no button on this device says so in its place.
	const [ noButton, setNoButton ] = useState( false );

	const details = useCheckoutDetails();
	const cart = useSettledCart();
	const context = emitResponse.noticeContexts.PAYMENTS;
	const { blocked, generation } = usePaymentState();

	const settleOrder = ( error ) => {
		const pendingOrder = order.current;
		if ( ! pendingOrder ) {
			return;
		}

		order.current = null;
		clearTimeout( pendingOrder.timer );
		pendingOrder.unsubscribe();
		if ( error ) {
			setPaying( false );
			pendingOrder.reject( error );
		} else {
			pendingOrder.resolve();
		}
	};

	const settleAttempt = ( response ) => {
		setPaying( false );
		if ( attempt.current ) {
			attempt.current( response );
			attempt.current = null;

			return true;
		}

		return false;
	};

	// Runs in the click that opens the sheet, which Voucherly opens only within a second: the server checks the rest when the order is placed.
	// WooCommerce's validate() also runs other extensions' checks and scrolls to the first error, which is far above the button.
	const formIsComplete = () => {
		if ( validateRef.current ) {
			return validateRef.current().then( ( result ) => ! result.hasError );
		}

		if ( select( 'wc/store/validation' ).hasValidationErrors() ) {
			dispatch( 'wc/store/validation' ).showAllValidationErrors();

			return false;
		}

		return true;
	};

	const submitOrder = () =>
		new Promise( ( resolve, reject ) => {
			let started = false;
			const unsubscribe = subscribe( () => {
				if ( ! select( 'wc/store/checkout' ).isIdle() ) {
					started = true;
				} else if ( started ) {
					settleOrder( new Error( lastCheckoutError() || config.orderFailedMessage ) );
				}
			}, 'wc/store/checkout' );

			// Voucherly waits 20 seconds for the order.
			const timer = setTimeout( () => settleOrder( new Error( config.orderFailedMessage ) ), 18000 );
			order.current = { resolve, reject, unsubscribe, timer };
			submitRef.current();
		} );

	// Called after the customer approves in the sheet and before Voucherly charges: a refusal closes the sheet with nothing charged.
	const placeOrder = () => {
		settleOrder( new Error( config.orderFailedMessage ) );

		return Promise.resolve( formIsComplete() ).then( ( complete ) => {
			if ( ! complete ) {
				throw new Error( config.orderFailedMessage );
			}

			setPaying( true );

			return submitOrder();
		} );
	};

	useEffect( () => {
		let cancelled = false;
		if ( null === cart ) {
			return;
		}

		requestPayment( config, details, cart )
			.then( ( paymentId ) => {
				if ( cancelled || ( expressMounted && expressMounted.containerId === containerId && expressMounted.paymentId === paymentId ) ) {
					return;
				}

				window.Voucherly.destroyComponent( 'express' );
				setNoButton( false );
				window.Voucherly.initExpress(
					{
						publicKey: config.publicKey,
						paymentId,
						containerId,
						baseUrl: config.baseUrl || undefined,
						redirect: 'always',
						returnUrl: config.returnUrl,
						onWalletClick: formIsComplete,
						onWalletConfirm: placeOrder,
						// Voucherly.js reports 0 when the provider shows no button on this device, and leaves its frame's space empty.
						onResize: ( height ) => setNoButton( 0 === height ),
						onPaymentPartialComplete: () => {
							settleAttempt( handBackResponse( config.partialMessage, emitResponse.responseTypes.ERROR, context ) );
							dispatch( 'wc/store/cart' ).invalidateResolutionForStore();
							refreshPayment();
						},
						onPaymentError: ( e ) => {
							const message = ( e && e.message ) || config.unavailableMessage;
							if ( ! settleAttempt( { type: emitResponse.responseTypes.ERROR, message, messageContext: context } ) ) {
								dispatch( 'core/notices' ).createNotice( 'error', message, { context } );
							}
						},
					},
					{ paymentGateways: { allowed: row.allowed } }
				);
				expressMounted = { containerId, paymentId };
			} )
			.catch( ( e ) => {
				if ( e.cancellable ) {
					if ( expressMounted && expressMounted.containerId === containerId ) {
						window.Voucherly.destroyComponent( 'express' );
						expressMounted = null;
					}

					return;
				}

				// Voucherly.js missing, as when its script was blocked, must not show the browser's error text.
				const message = window.Voucherly && e.message ? e.message : config.unavailableMessage;
				dispatch( 'core/notices' ).createNotice( 'error', message, { context } );
			} );

		return () => {
			cancelled = true;
		};
	}, [ cart, generation, details ] );

	useEffect(
		() => () => {
			settleOrder( new Error( config.orderFailedMessage ) );
			if ( expressMounted && expressMounted.containerId === containerId ) {
				window.Voucherly.destroyComponent( 'express' );
				expressMounted = null;
			}
		},
		[]
	);

	// Tells process_payment the customer approved the Payment's amount in a sheet, so a changed cart refuses the order instead of changing what is charged.
	useEffect(
		() =>
			eventRegistration.onPaymentSetup( () => ( {
				type: emitResponse.responseTypes.SUCCESS,
				meta: { paymentMethodData: { voucherly_wallet: '1' } },
			} ) ),
		[ eventRegistration.onPaymentSetup ]
	);

	// process_payment has joined the order to the Payment: the sheet is answered and Voucherly charges, and the checkout waits until the page leaves or an error comes back.
	useEffect(
		() =>
			eventRegistration.onCheckoutSuccess(
				() =>
					new Promise( ( resolve ) => {
						attempt.current = resolve;
						settleOrder();
					} )
			),
		[ eventRegistration.onCheckoutSuccess ]
	);

	return (
		<>
			<PaymentNotice config={ config } context={ context } />
			<div className={ 'voucherly-wallet' + ( disabled && ! paying ? ' is-disabled' : '' ) } id={ containerId } hidden={ !! blocked || noButton } />
			{ noButton && ! blocked && (
				<div className="wc-block-components-notice-banner is-info voucherly-wallet-unavailable" role="status">
					<div className="wc-block-components-notice-banner__content">{ config.walletUnavailableMessage }</div>
				</div>
			) }
		</>
	);
};

const MealVoucherNote = () => {
	const [ summary, setSummary ] = useState( mealVoucherSummary );

	useEffect( () => {
		summaryListeners.add( setSummary );

		return () => summaryListeners.delete( setSummary );
	}, [] );

	return summary ? <small className="voucherly_row_note">{ summary.text }</small> : null;
};

const BalanceNote = ( { config, noteKey } ) => {
	const notes = useSelect( ( storeSelect ) => storeSelect( 'wc/store/cart' ).getCartData().extensions?.voucherly, [] );
	const note = notes ? notes[ noteKey ] : config[ noteKey ];

	return note ? <small className="voucherly_row_note">{ note }</small> : null;
};

const RowLabel = ( { config, row } ) => (
	<span className="voucherly_row_label">
		<span className="voucherly_row_title">
			<span>{ decodeEntities( row.name ) }</span>
			{ row.id === 'MealVoucher' && <MealVoucherNote /> }
			{ row.id === 'WALLET' && <BalanceNote config={ config } noteKey="walletNote" /> }
			{ row.id === 'PREPAID' && <BalanceNote config={ config } noteKey="prepaidNote" /> }
		</span>
		{ row.icons.length > 0 && (
			<span className="voucherly_row_icons">
				{ row.icons.map( ( src ) => (
					<img key={ src } src={ src } alt="" className="voucherly_icon" />
				) ) }
			</span>
		) }
	</span>
);

export const componentPaymentMethod = ( config, row ) => ( {
	name: 'voucherly_' + row.id,
	label: <RowLabel config={ config } row={ row } />,
	content: row.express ? <></> : <RowContent config={ config } row={ row } />,
	savedTokenComponent: row.express ? undefined : <RowContent config={ config } row={ row } saved />,
	placeOrderButton: row.express ? ( props ) => <WalletButton { ...props } config={ config } row={ row } /> : undefined,
	edit: <div>{ decodeEntities( row.name ) }</div>,
	canMakePayment: row.express ? () => canPayWithRow( config, row ) : () => true,
	ariaLabel: decodeEntities( row.name ),
	supports: { features: [ 'products', 'tokenization' ], showSavedCards: ! row.express, showSaveOption: false },
} );
