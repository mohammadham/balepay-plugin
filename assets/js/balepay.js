(function ($) {
	'use strict';

	var ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

	function validateReceipt(input) {
		var file = input.files && input.files[0];
		if (!file) return true;
		var maxSize = 2 * 1024 * 1024;
		if (file.size > maxSize) {
			alert(balepayCheckout.i18n.receiptTooBig);
			input.value = '';
			return false;
		}
		if (ALLOWED_TYPES.indexOf(file.type) === -1) {
			alert(balepayCheckout.i18n.badType);
			input.value = '';
			return false;
		}
		return true;
	}

	$(document).ready(function () {
		$('#balepay_receipt_file').on('change', function () {
			validateReceipt(this);
		});

		// فیلتر ورودی کد رهگیری به کاراکترهای مجاز.
		$('input[name="balepay_trace_code"]').on('input', function () {
			this.value = this.value.replace(/[^0-9a-zA-Z\- ]/g, '').slice(0, 40);
		});

		// انتخاب بصری کارت مقصد.
		$('.balepay-card-option').on('click keydown', function (e) {
			if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
			$('.balepay-card-option').removeClass('selected');
			$(this).addClass('selected');
			$(this).find('input[type=radio]').prop('checked', true);
		});

		// شمارش معکوس زنده مهلت پرداخت در صفحه تشکر یا پرداخت
		var $timerElem = $('#balepay-countdown-timer');
		if ($timerElem.length) {
			var remainingSeconds = parseInt($timerElem.data('seconds'), 10) || 0;
			function updateCountdown() {
				if (remainingSeconds <= 0) {
					$timerElem.html('<span class="balepay-timer-expired" style="color:#ef4444;font-weight:bold;">مهلت پرداخت به پایان رسید.</span>');
					return;
				}
				var mins = Math.floor(remainingSeconds / 60);
				var secs = remainingSeconds % 60;
				var formatted = (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
				$timerElem.find('.balepay-timer-value').text(formatted);
				remainingSeconds--;
				setTimeout(updateCountdown, 1000);
			}
			updateCountdown();
		}

		// S1 FIX: کپی از طریق AJAX (مقدار واقعی هرگز در DOM چاپ نمی‌شود).
		$(document).on('click', '.balepay-copy-btn', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var btn = $(this);
			var wrapper = btn.closest('.balepay-copyable');
			var cardId = wrapper.data('card-id');
			var field = btn.data('field') || 'card';

			btn.prop('disabled', true).text('…');

			$.post(balepayCheckout.ajaxUrl, {
				action: 'balepay_copy_value',
				nonce: balepayCheckout.copyNonce,
				card_id: cardId,
				field: field
			}).done(function (res) {
				if (res && res.success && res.data.value) {
					navigator.clipboard.writeText(res.data.value).then(function () {
						btn.text('✓');
						setTimeout(function () { btn.text('📋').prop('disabled', false); }, 1500);
					}, function () {
						fallbackCopy(res.data.value, btn);
					});
				} else {
					btn.text('✕');
					setTimeout(function () { btn.text('📋').prop('disabled', false); }, 1500);
				}
			}).fail(function () {
				btn.text('✕');
				setTimeout(function () { btn.text('📋').prop('disabled', false); }, 1500);
			});
		});

		function fallbackCopy(text, btn) {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			try { document.execCommand('copy'); btn.text('✓'); }
			catch (err) { btn.text('✕'); }
			document.body.removeChild(ta);
			setTimeout(function () { btn.text('📋').prop('disabled', false); }, 1500);
		}
	});
})(jQuery);