/**
 * WooCommerce Blocks integration — Bale Wallet
 */
(function () {
	'use strict';

	var registerPaymentMethod = wc.blocksRegistry.registerPaymentMethodType;
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;

	var data = window.balepayWalletData || {};

	function BalePayWalletCheckout() {
		return el(Fragment, null,
			data.description ? el('p', null, data.description) : null,
			data.instructions ? el('div', { className: 'balepay-blocks-instructions', dangerouslySetInnerHTML: { __html: data.instructions } }) : null,
			el('p', { className: 'form-row form-row-wide' },
				el('label', null, 'شماره موبایل ثبت‌شده در بله '),
				el('input', { type: 'tel', name: 'balepay_wallet_phone', required: true, pattern: '^09[0-9]{9}$', placeholder: '09xxxxxxxxx', maxLength: 11 })
			),
			el('p', { className: 'notice-info' },
				el('small', null, 'فاکتور پرداخت به حساب بله شما ارسال می‌گردد و پس از تأیید در بله، سفارش شما نهایی می‌شود.')
			)
		);
	}

	registerPaymentMethod({
		name: 'balepay_wallet',
		label: el('span', null, data.title || 'کیف پول بله'),
		content: el(BalePayWalletCheckout, {}),
		edit: el(BalePayWalletCheckout, {}),
		canMakePayment: function() { return true; },
		ariaLabel: data.title || 'کیف پول بله',
		supports: { features: ['products'] }
	});
})();