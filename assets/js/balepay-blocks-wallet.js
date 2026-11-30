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
				el('label', null, 'شماره موبایل بله '),
				el('input', { type: 'tel', name: 'balepay_wallet_phone', required: true, pattern: '^09[0-9]{9}$', placeholder: '09xxxxxxxxx', maxLength: 11 })
			),
			el('p', { className: 'form-row form-row-wide' },
				el('label', null, 'رمز دوم (PIN) کیف پول '),
				el('input', { type: 'password', name: 'balepay_wallet_pin', required: true, autoComplete: 'off', maxLength: 20 })
			),
			el('p', { className: 'notice-info' },
				el('small', null, '⚠️ رمز عبور ذخیره نمی‌شود. در نسخه آزاد، سفارش در حالت «در انتظار» باقی می‌ماند.')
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