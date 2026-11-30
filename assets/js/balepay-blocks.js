/**
 * WooCommerce Blocks integration — Card-to-Card
 */
(function () {
	'use strict';

	var registerPaymentMethod = wc.blocksRegistry.registerPaymentMethodType;
	var PaymentMethodLabel = wp.element.createElement;
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;

	var data = window.balepayC2cData || {};

	function BalePayC2CCheckout(props) {
		var cards = data.cards || [];
		var allowMultiple = data.allowMultipleCards;
		var receiptRequired = data.receiptRequired;
		var selectedCard = useState(cards.length > 0 ? String(cards[0].id) : '');
		var fileState = useState(null);

		function onCardChange(e) {
			selectedCard[1](e.target.value);
		}

		function onFileChange(e) {
			var f = e.target.files && e.target.files[0];
			if (!f) return;
			if (f.size > 2 * 1024 * 1024) {
				window.alert('حجم فایل بیش از ۲ مگابایت است.');
				e.target.value = '';
				return;
			}
			fileState[1](f);
		}

		return el(Fragment, null,
			data.instructions ? el('div', { className: 'balepay-blocks-instructions', dangerouslySetInnerHTML: { __html: data.instructions } }) : null,
			el('div', { className: 'balepay-cards-list' },
				cards.map(function(card, idx) {
					return el('label', { key: card.id, className: 'balepay-card-option' + (allowMultiple ? '' : ' single') },
						allowMultiple
							? el('input', { type: 'radio', name: 'balepay_dest_card', value: String(card.id), checked: selectedCard[0] === String(card.id), onChange: onCardChange })
							: el('input', { type: 'hidden', name: 'balepay_dest_card', value: String(card.id) }),
						el('span', { className: 'balepay-card-meta' },
							el('strong', null, card.holder || card.label),
							el('br'),
							el('code', { dir: 'ltr' }, card.cardNumber),
							el('br'),
							el('small', null, card.bank + (card.sheba ? ' — IR' + card.sheba : ''))
						)
					);
				})
			),
			el('p', { className: 'form-row form-row-wide' },
				el('label', null, 'کد رهگیری / ۱۰ رقم آخر کارت مبدأ (اختیاری)'),
				el('input', { type: 'text', name: 'balepay_trace_code', maxLength: 40 })
			),
			receiptRequired
				? el('p', { className: 'form-row form-row-wide' },
					el('label', null, 'تصویر یا فایل رسید واریز '),
					el('input', { type: 'file', name: 'balepay_receipt_file', accept: '.jpg,.jpeg,.png,.webp,.pdf', onChange: onFileChange, required: true }),
					el('small', null, 'حداکثر حجم: ۲ مگابایت — فرمت‌های مجاز: JPG, PNG, WebP, PDF')
				)
				: null
		);
	}

	registerPaymentMethod({
		name: 'balepay_c2c',
		label: el('span', null, data.title || 'کارت‌به‌کارت'),
		content: el(BalePayC2CCheckout, {}),
		edit: el(BalePayC2CCheckout, {}),
		canMakePayment: function() { return true; },
		ariaLabel: data.title || 'کارت‌به‌کارت',
		supports: { features: ['products'] }
	});
})();