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
		$('.rclqh-line-price').each(function () {
			var price = parseFloat($(this).val());
			if (!isNaN(price) && price > 0) {
				subtotal += price;
			}
		});

		var taxPercent = parseFloat($('#rclqh-tax-percent').val());
		var discountPercent = parseFloat($('#rclqh-discount-percent').val());
		taxPercent = isNaN(taxPercent) ? 0 : Math.max(0, Math.min(100, taxPercent));
		discountPercent = isNaN(discountPercent) ? 0 : Math.max(0, Math.min(100, discountPercent));

		var taxAmount = subtotal * (taxPercent / 100);
		var discountAmount = subtotal * (discountPercent / 100);
		var finalTotal = Math.max(0, subtotal + taxAmount - discountAmount);

		$('#rclqh-subtotal').text(formatNumber(subtotal));
		$('#rclqh-tax-amount').text(formatNumber(taxAmount));
		$('#rclqh-discount-amount').text(formatNumber(discountAmount));
		$('#rclqh-final-total').text(formatNumber(finalTotal));
	}

	function bindEvents() {
        $('#rclqh-print-invoice').on('click', function () { window.print(); });
		$('#rclqh-add-line-item').on('click', function () {
			var row = '<div class="rclqh-line-item-row">'
				+ '<input type="text" name="line_description[]" placeholder="Description" class="regular-text rclqh-line-description" required>'
				+ '<input type="number" step="0.01" min="0" name="line_price[]" placeholder="Price" class="small-text rclqh-line-price" required>'
				+ '<button type="button" class="button rclqh-remove-line-item">Remove</button>'
				+ '</div>';
			$('#rclqh-line-items').append(row);
		});

		$(document).on('click', '.rclqh-remove-line-item', function () {
			if ($('.rclqh-line-item-row').length <= 1) {
				return;
			}
			$(this).closest('.rclqh-line-item-row').remove();
			calculateTotals();
		});

		$(document).on('input', '.rclqh-line-price, #rclqh-tax-percent, #rclqh-discount-percent', calculateTotals);
		$(document).on('blur', '.rclqh-line-price, #rclqh-tax-percent, #rclqh-discount-percent', calculateTotals);

		$(document).on('click', '.rclqh-delete-link', function (event) {
			if (!window.confirm('Are you sure you want to delete this quote?')) {
				event.preventDefault();
			}
		});
	}

	$(document).ready(function () {
		bindEvents();
		calculateTotals();
	});
})(jQuery);
