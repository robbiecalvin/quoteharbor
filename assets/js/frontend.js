(function ($) {
	'use strict';

	function formatNumber(value) {
		var num = parseFloat(value);
		if (isNaN(num)) {
			return '0.00';
		}
		return num.toFixed(2);
	}

	function calculateTotals() {
		var subtotal = 0;
		$('#rclqh-front-line-items input[name="line_price[]"]').each(function () {
			var price = parseFloat($(this).val());
			if (!isNaN(price) && price > 0) {
				subtotal += price;
			}
		});

		var taxPercent = parseFloat($('#rclqh-front-tax').val());
		var discountPercent = parseFloat($('#rclqh-front-discount').val());
		taxPercent = isNaN(taxPercent) ? 0 : Math.max(0, Math.min(100, taxPercent));
		discountPercent = isNaN(discountPercent) ? 0 : Math.max(0, Math.min(100, discountPercent));

		var taxAmount = subtotal * (taxPercent / 100);
		var discountAmount = subtotal * (discountPercent / 100);
		var finalTotal = Math.max(0, subtotal + taxAmount - discountAmount);

		$('#rclqh-front-subtotal').text(formatNumber(subtotal));
		$('#rclqh-front-tax-amount').text(formatNumber(taxAmount));
		$('#rclqh-front-discount-amount').text(formatNumber(discountAmount));
		$('#rclqh-front-final-total').text(formatNumber(finalTotal));
	}

	function showMessage(type, message) {
		var $message = $('#rclqh-front-message');
		$message.removeClass('rclqh-error rclqh-success').addClass(type === 'error' ? 'rclqh-error' : 'rclqh-success');
		$message.text(message);
	}

	function resetLineItems() {
		var row = '<div class="rclqh-line-item-row">'
			+ '<input type="text" name="line_description[]" placeholder="Description" required />'
			+ '<input type="number" name="line_price[]" step="0.01" min="0" placeholder="Price" required />'
			+ '<button type="button" class="rclqh-remove-line-item">Remove</button>'
			+ '</div>';
		$('#rclqh-front-line-items').html(row);
	}

	function bindEvents() {
		$(document).on('click', '.rclqh-add-line-item', function () {
			var row = '<div class="rclqh-line-item-row">'
				+ '<input type="text" name="line_description[]" placeholder="Description" required />'
				+ '<input type="number" name="line_price[]" step="0.01" min="0" placeholder="Price" required />'
				+ '<button type="button" class="rclqh-remove-line-item">Remove</button>'
				+ '</div>';
			$('#rclqh-front-line-items').append(row);
		});

		$(document).on('click', '.rclqh-remove-line-item', function () {
			if ($('#rclqh-front-line-items .rclqh-line-item-row').length <= 1) {
				return;
			}
			$(this).closest('.rclqh-line-item-row').remove();
			calculateTotals();
		});

		$(document).on('input', '#rclqh-front-line-items input[name="line_price[]"], #rclqh-front-tax, #rclqh-front-discount', calculateTotals);
		$(document).on('blur', '#rclqh-front-line-items input[name="line_price[]"], #rclqh-front-tax, #rclqh-front-discount', calculateTotals);

		$('#rclqh-frontend-form').on('submit', function (event) {
			event.preventDefault();

			var $form = $(this);
			var $submit = $form.find('.rclqh-submit');
			var hasValidLineItem = false;

			$('#rclqh-front-line-items .rclqh-line-item-row').each(function () {
				var desc = $(this).find('input[name="line_description[]"]').val();
				var price = parseFloat($(this).find('input[name="line_price[]"]').val());
				if (desc && !isNaN(price) && price >= 0) {
					hasValidLineItem = true;
				}
			});

			if (!hasValidLineItem) {
				showMessage('error', 'Please add at least one valid line item.');
				return;
			}

			var data = $form.serializeArray();
			data.push({ name: 'action', value: 'rclqh_submit_quote' });
			data.push({ name: 'nonce', value: rclqhFrontendData.nonce });

			$submit.prop('disabled', true).text('Submitting...');
			showMessage('success', '');

			$.ajax({
				url: rclqhFrontendData.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: data
			})
				.done(function (response) {
					if (response && response.success) {
						showMessage('success', response.data && response.data.message ? response.data.message : rclqhFrontendData.successMsg);
						$form[0].reset();
						resetLineItems();
						calculateTotals();
					} else {
						var message = response && response.data && response.data.message ? response.data.message : rclqhFrontendData.errorMsg;
						showMessage('error', message);
					}
				})
				.fail(function (xhr) {
					var message = rclqhFrontendData.errorMsg;
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						message = xhr.responseJSON.data.message;
					}
					showMessage('error', message);
				})
				.always(function () {
					$submit.prop('disabled', false).text('Submit Quote Request');
				});
		});
	}

	$(document).ready(function () {
		bindEvents();
		calculateTotals();
	});
})(jQuery);
