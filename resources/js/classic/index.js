import { canPayWithRow } from '../express';

// Mounts the Voucherly.js component inside the selected Voucherly row of the classic checkout, or a wallet's button in place of Place order.
( function ( $ ) {
	const cfg = window.voucherlyComponent;
	const $form = $( 'form.checkout' );
	const rows = {};
	cfg.rows.forEach( function ( row ) {
		rows[ 'voucherly_' + row.id ] = row;
	} );
	let mounted = null;
	let expressMounted = null;
	let pending = null;
	let mountAgain = false;
	let ready = null;
	let mealVoucherSummary = null;
	let walletOrder = null;
	const expressUsable = {};

	function selectedRow() {
		const value = $( 'input[name="payment_method"]:checked' ).val();

		return value && rows[ value ] ? value : null;
	}

	function formAddress( type ) {
		const address = {};
		[ 'first_name', 'last_name', 'company', 'email', 'phone', 'address_1', 'address_2', 'postcode', 'city', 'state', 'country' ].forEach( function ( field ) {
			const value = $( '#' + type + '_' + field ).val();
			if ( value ) {
				address[ field ] = value;
			}
		} );

		return address;
	}

	function unblock() {
		$form.removeClass( 'processing' ).unblock();
	}

	function showNotice( message, type ) {
		$( '.woocommerce-NoticeGroup-checkout, .woocommerce-error' ).remove();
		$form.prepend(
			'<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout"><ul class="woocommerce-' +
				type +
				'" role="alert"><li>' +
				$( '<div>' ).text( message ).html() +
				'</li></ul></div>'
		);
		$( 'html, body' ).animate( { scrollTop: $form.offset().top - 100 }, 300 );
	}

	function showError( message ) {
		showNotice( message, 'error' );
	}

	function onPartial() {
		unblock();
		// The checkout drawn again shows what is paid and what is left above the payment methods, and the customer picks the row for the rest.
		$( document.body ).trigger( 'update_checkout' );
	}

	function onError( e ) {
		unblock();
		if ( e && e.message ) {
			showError( e.message );
		}
	}

	// Voucherly no longer writes what meal vouchers can pay inside the component: the meal-voucher row's label shows it, as the component reports it when ready.
	function showMealVoucherSummary() {
		const $label = $( 'label[for="payment_method_voucherly_MealVoucher"]' );
		let $title = $label.children( '.voucherly_row_title' );
		if ( $label.length && ! $title.length ) {
			// WooCommerce prints the title as bare text: it is wrapped so the note can stand under it.
			$title = $( '<span class="voucherly_row_title"></span>' ).prependTo( $label );
			$title.append(
				$label.contents().filter( function () {
					return this.nodeType === 3 && this.textContent.trim() !== '';
				} )
			);
		}

		$title.find( '.voucherly_row_note' ).remove();
		if ( mealVoucherSummary ) {
			$( '<small class="voucherly_row_note"></small>' ).text( mealVoucherSummary.text ).appendTo( $title );
		}
	}

	function walletContainer() {
		let $container = $( '#voucherly-wallet' );
		if ( ! $container.length ) {
			$container = $( '<div id="voucherly-wallet" class="voucherly-wallet"></div>' );
			$( '#place_order' ).after( $container );
		}
		$( '#place_order' ).hide();

		return $container[ 0 ];
	}

	function unmountElement() {
		if ( mounted ) {
			window.Voucherly.destroyComponent( 'element' );
			mounted = null;
		}
	}

	function unmountExpress() {
		if ( expressMounted ) {
			window.Voucherly.destroyComponent( 'express' );
			expressMounted = null;
		}
		$( '#voucherly-wallet, .voucherly-wallet-unavailable' ).remove();
		$( '#place_order' ).show();
	}

	// Voucherly.js reports 0 when the provider shows no button on this device, and leaves its frame's space empty.
	function showWalletUnavailable( unavailable ) {
		$( '.voucherly-wallet-unavailable' ).remove();
		$( '#voucherly-wallet' ).prop( 'hidden', unavailable );
		if ( unavailable ) {
			$( '#voucherly-wallet' ).after( $( '<div class="woocommerce-info voucherly-wallet-unavailable" role="status"></div>' ).text( cfg.walletUnavailableMessage ) );
		}
	}

	function mountElement( row, paymentId ) {
		const container = document.getElementById( 'voucherly-component-' + row );
		if ( ! container || ( mounted && mounted.row === row && mounted.paymentId === paymentId && container.childElementCount > 0 ) ) {
			return;
		}

		let resolveReady;
		ready = new Promise( function ( resolve ) {
			resolveReady = resolve;
		} );

		window.Voucherly.init(
			{
				publicKey: cfg.publicKey,
				paymentId,
				containerId: container.id,
				baseUrl: cfg.baseUrl || undefined,
				redirect: 'always',
				returnUrl: cfg.returnUrl,
				onReady( e ) {
					resolveReady();
					mealVoucherSummary = ( e && e.mealVoucherSummary ) || null;
					showMealVoucherSummary();
				},
				// A payment started inside the component before the order exists would close the Payment with no order for the callback to find.
				onLockedAttempt() {
					$form.trigger( 'submit' );
				},
				onPaymentPartialComplete: onPartial,
				onPaymentError: onError,
			},
			{ showSubmitButton: false, locked: true, paymentGateways: { allowed: rows[ row ].allowed, savedPaymentMethods: { save: cfg.saveOffer } } }
		);
		mounted = { row, paymentId };
	}

	// Runs in the click that opens the wallet sheet, which must open at once: only what the page already knows is checked, and the server checks the rest when the order is placed.
	function walletFormIsComplete() {
		const missing = [];
		$form.find( '.validate-required:visible' ).each( function () {
			const $row = $( this );
			const $field = $row.find( 'input, select, textarea' ).first();
			if ( ! $field.length ) {
				return;
			}

			const empty = $field.is( ':checkbox' ) ? ! $field.is( ':checked' ) : String( $field.val() || '' ).trim() === '';
			if ( empty || $row.hasClass( 'woocommerce-invalid' ) ) {
				$row.addClass( 'woocommerce-invalid woocommerce-invalid-required-field' );
				missing.push( $row.find( 'label' ).first().text().replace( /\*|\(.*\)/g, '' ).trim() );
			}
		} );

		if ( missing.length ) {
			showError( cfg.requiredMessage.replace( '%s', missing.join( ', ' ) ) );

			return false;
		}

		return true;
	}

	function settleWalletOrder( error ) {
		$form.find( 'input[name="voucherly_wallet"]' ).remove();
		if ( ! walletOrder ) {
			return;
		}

		if ( error ) {
			walletOrder.reject( error );
		} else {
			walletOrder.resolve();
		}
		walletOrder = null;
	}

	// Called after the customer approves in the sheet and before Voucherly charges: the order is placed through the normal checkout, and a refusal closes the sheet with nothing charged.
	function placeWalletOrder() {
		settleWalletOrder( new Error( cfg.orderFailedMessage ) );

		return new Promise( function ( resolve, reject ) {
			walletOrder = { resolve, reject };
			$( '<input type="hidden" name="voucherly_wallet" value="1" />' ).appendTo( $form );
			$form.trigger( 'submit' );
		} );
	}

	function mountExpress( row, paymentId ) {
		const container = walletContainer();
		if ( expressMounted && expressMounted.row === row && expressMounted.paymentId === paymentId && container.childElementCount > 0 ) {
			return;
		}

		window.Voucherly.destroyComponent( 'express' );
		showWalletUnavailable( false );
		window.Voucherly.initExpress(
			{
				publicKey: cfg.publicKey,
				paymentId,
				containerId: container.id,
				baseUrl: cfg.baseUrl || undefined,
				redirect: 'always',
				returnUrl: cfg.returnUrl,
				onWalletClick: walletFormIsComplete,
				onWalletConfirm: placeWalletOrder,
				onResize( height ) {
					showWalletUnavailable( 0 === height );
				},
				onPaymentPartialComplete: onPartial,
				onPaymentError: onError,
			},
			{ paymentGateways: { allowed: rows[ row ].allowed } }
		);
		expressMounted = { row, paymentId };
	}

	function cancelLink() {
		return $( '<a href="#" role="button" class="voucherly-cancel-payment"></a>' ).text( cfg.cancelLabel );
	}

	// Kept in the payment block rather than among the checkout notices, which WooCommerce replaces with its own errors.
	function showPaidInfo( message ) {
		$( '.voucherly-paid-info' ).remove();
		if ( message ) {
			$( '#payment' ).prepend( $( '<div class="woocommerce-info voucherly-paid-info" role="status"></div>' ).text( message + ' ' ).append( cancelLink() ) );
		}
	}

	function mount() {
		const row = selectedRow();
		const wallet = row && rows[ row ].express;

		if ( ! row || wallet ) {
			unmountElement();
		}
		if ( ! wallet ) {
			unmountExpress();
		}
		if ( ! row ) {
			showPaidInfo( null );

			return;
		}

		// Concurrent requests would each create a Payment, and the session would keep only one of them.
		if ( pending ) {
			mountAgain = true;

			return;
		}

		if ( ! window.Voucherly ) {
			showError( cfg.unavailableMessage );

			return;
		}

		pending = $.post( cfg.ajaxUrl, {
			security: cfg.nonce,
			billing: formAddress( 'billing' ),
			// Without a different address, WooCommerce ships to the billing one.
			shipping: formAddress( $( '#ship-to-different-address-checkbox' ).is( ':checked' ) ? 'shipping' : 'billing' ),
		} )
			.done( function ( res ) {
				if ( mountAgain || ! res.success || selectedRow() !== row ) {
					return;
				}

				$( '.voucherly-cancel-payment' ).closest( '.woocommerce-NoticeGroup' ).remove();
				showPaidInfo( res.data.paidMessage );

				if ( wallet ) {
					mountExpress( row, res.data.paymentId );
				} else {
					mountElement( row, res.data.paymentId );
				}
			} )
			.fail( function ( xhr ) {
				const data = xhr.responseJSON && xhr.responseJSON.data;
				showError( ( data && data.message ) || cfg.unavailableMessage );
				if ( data && data.cancellable ) {
					unmountElement();
					unmountExpress();
					showPaidInfo( null );
					$( '.woocommerce-NoticeGroup-checkout li' ).first().append( ' ', cancelLink() );
				}
			} )
			.always( function () {
				pending = null;
				if ( mountAgain ) {
					mountAgain = false;
					mount();
				}
			} );
	}

	// The answer is kept for the page, so asking again is cheap; a row stays hidden until it comes, so the customer never picks a wallet that cannot pay.
	function checkExpressRows() {
		if ( window.Voucherly && typeof window.Voucherly.canMakePayment !== 'function' ) {
			return;
		}

		Object.keys( rows )
			.filter( function ( id ) {
				return rows[ id ].express && ! expressUsable[ id ];
			} )
			.forEach( function ( id ) {
				$( 'li.payment_method_' + id ).hide();
				canPayWithRow( cfg, rows[ id ] ).then( function ( usable ) {
					if ( usable ) {
						expressUsable[ id ] = true;
						$( 'li.payment_method_' + id ).show();

						return;
					}

					if ( selectedRow() === id ) {
						$( '.wc_payment_methods > li:visible input[name="payment_method"]' ).first().prop( 'checked', true ).trigger( 'click' );
					}
				} );
			} );
	}

	// The classic checkout replaces the payment block on every update_order_review, which empties the component container and removes the wallet's.
	$( document.body ).on( 'updated_checkout', function () {
		checkExpressRows();
		showMealVoucherSummary();
		mounted = null;
		expressMounted = null;
		mount();
	} );
	$( document.body ).on( 'payment_method_selected', mount );
	// The server sends changed billing and shipping details to the Payment, and the component, still on the same Payment, is not mounted again.
	$form.on( 'change', '.woocommerce-billing-fields :input, .woocommerce-shipping-fields :input', mount );
	$( document.body ).on( 'click', '.voucherly-cancel-payment', function ( e ) {
		e.preventDefault();
		if ( ! window.confirm( cfg.cancelConfirm ) ) {
			return;
		}

		$form.addClass( 'processing' ).block( { message: null, overlayCSS: { background: '#fff', opacity: 0.6 } } );
		$.post( cfg.cancelUrl, { security: cfg.nonce } )
			.done( function ( res ) {
				unblock();
				showNotice( res.data.message, 'message' );
				$( document.body ).trigger( 'update_checkout' );
			} )
			.fail( function ( xhr ) {
				const data = xhr.responseJSON && xhr.responseJSON.data;
				unblock();
				showError( ( data && data.message ) || cfg.unavailableMessage );
			} );
	} );
	$( document.body ).on( 'checkout_error', function () {
		const message = $( '.woocommerce-NoticeGroup-checkout' ).first().text().trim();
		settleWalletOrder( new Error( message || cfg.orderFailedMessage ) );
	} );

	// process_payment answers with this hash once the order is joined to the Payment: the component is unlocked and pays it.
	window.addEventListener( 'hashchange', function () {
		if ( window.location.hash !== '#voucherly-pay' ) {
			return;
		}

		window.history.replaceState( null, '', window.location.pathname + window.location.search );

		// The wallet sheet is waiting for the order: Voucherly charges now, and the form stays blocked until the page leaves or an error comes back.
		if ( walletOrder ) {
			settleWalletOrder();

			return;
		}

		// A component still mounting, after a row switch or a checkout update, would never answer the submission.
		$.when( pending )
			.then( function () {
				return ready;
			} )
			.then( function () {
				window.Voucherly.configure( 'element', { locked: false } );

				return window.Voucherly.submit();
			} )
			.then(
				function ( result ) {
					// A closed Payment takes the page to the return URL; anything else, such as a card the component rejected, leaves the customer here to try again.
					// Locked again, the component pays only through Place order, which checks the cart against the Payment first.
					if ( ! result || result.status !== 'done' ) {
						window.Voucherly.configure( 'element', { locked: true } );
					}
					unblock();
				},
				function () {
					unblock();
					showError( cfg.unavailableMessage );
				}
			);
	} );
} )( window.jQuery );
