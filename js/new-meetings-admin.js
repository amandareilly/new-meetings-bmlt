/* New Meetings BMLT: settings page. Turns the service body list into a searchable select2 box. */
jQuery(function ($) {
	'use strict';
	var $picker = $('.new-meetings-body-picker');
	if ($picker.length && $.fn.select2) {
		$picker.select2({
			width: '100%',
			placeholder: $picker.data('placeholder') || '',
			allowClear: true
		});
	}
});
