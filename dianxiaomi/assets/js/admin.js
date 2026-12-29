var dianxiaomi_woocommerce_tracking_onload_run = false;

var dianxiaomi_woocommerce_tracking_onload = function () {
	if (dianxiaomi_woocommerce_tracking_onload_run) {
		return dianxiaomi_woocommerce_tracking_onload_run;
	}
	dianxiaomi_woocommerce_tracking_onload_run = true;

	var fields_id = {
		'tracking_ship_date': 'dianxiaomi_tracking_shipdate',
		'tracking_postal_code': 'dianxiaomi_tracking_postal',
		'tracking_account_number': 'dianxiaomi_tracking_account',
		'tracking_key': 'dianxiaomi_tracking_key',
		'tracking_destination_country': 'dianxiaomi_tracking_destination_country'
	};

	var providers;

	function hide_input_and_label(id) {
		jQuery('#' + id).hide();
		jQuery('label[for=' + id + ']').hide();
	}

	function show_input_and_label(id) {
		jQuery('#' + id).show();
		jQuery('label[for=' + id + ']').show();
	}

	// Orders can hold a carrier slug or name written by the API or an import.
	function escape_html(value) {
		return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	}

	function required_field_names(required) {
		if (jQuery.isArray(required)) {
			return required;
		}
		if (typeof required !== 'string' || required === '') {
			return [];
		}
		var names = [];
		jQuery.each(required.split(','), function (index, item) {
			var name = String(item).replace(/^\s+|\s+$/g, '');
			if (name !== '') {
				names.push(name);
			}
		});
		return names;
	}

	function set_dianxiaomi_tracking_provider() {

		jQuery('#dianxiaomi_tracking_provider').on('change', function () {
			jQuery.each(fields_id, function (index, item) {
				hide_input_and_label(item);
			});

			var slug = jQuery(this).val();
			if (slug) {
				var provider = providers[slug];
				var fields = provider ? required_field_names(provider.required_fields) : [];
				jQuery.each(fields, function (index, item) {
					if (fields_id[item]) {
						show_input_and_label(fields_id[item]);
					}
				});
				if (provider) {
					jQuery('#dianxiaomi_tracking_provider_name').val(provider.name);
					jQuery('#dianxiaomi_tracking_required_fields').val(fields.join());
				}
			} else {
				jQuery('#dianxiaomi_tracking_provider_name').val('');
				jQuery('#dianxiaomi_tracking_required_fields').val('');
			}
		});
	}


	function fill_meta_box(couriers_selected) {
		var response = get_couriers();
		var couriers = [];
		var selected_provider = jQuery('#dianxiaomi_tracking_provider_hidden').val();
		var find_selected_provider = false;
		jQuery.each(response, function (index, courier) {
			// Keep the carrier of this order even when it is not in the settings selection.
			if (couriers_selected.indexOf(courier.slug) != -1 || courier.slug === selected_provider) {
				couriers.push(courier);
			}
			if (courier.slug === selected_provider) {
				find_selected_provider = true;
			}
		});

		if (!find_selected_provider && selected_provider) {
			couriers.push({
				slug: selected_provider,
				name: jQuery("#dianxiaomi_tracking_provider_name").val() || selected_provider,
				required_fields: jQuery("#dianxiaomi_tracking_required_fields").val()
			});
		}
//		console.log(couriers);

		couriers = sort_couriers(couriers);

		jQuery.each(couriers, function (key, courier) {
			var str = '<option ';
			if (!find_selected_provider && courier['slug'] == selected_provider) {
				str += 'style="display:none;" ';
			}
			str += 'value="' + escape_html(courier['slug']) + '" ';
			if (courier['slug'] == selected_provider) {
				str += 'selected="selected"';
			}
			str += '>' + escape_html(courier['name']) + '</option>';
			jQuery('#dianxiaomi_tracking_provider').append(str);
		});
		// Initialize SelectWoo on the dropdown.
		jQuery('#dianxiaomi_tracking_provider').selectWoo({
			width: '100%',
			allowClear: true,
			placeholder: jQuery('#dianxiaomi_tracking_provider').data('placeholder') || ''
		});

		providers = {};
		jQuery.each(couriers, function (index, courier) {
			providers[courier.slug] = courier;
		});
		set_dianxiaomi_tracking_provider();
		jQuery('#dianxiaomi_tracking_provider').trigger('change');

		// A store with a single carrier only has to type the number.
		jQuery('#dianxiaomi_tracking_number').on('change', function () {
			if (couriers.length === 1 && jQuery(this).val() && !jQuery('#dianxiaomi_tracking_provider').val()) {
				jQuery('#dianxiaomi_tracking_provider').val(couriers[0].slug).trigger('change');
			}
		});
	}

	if (jQuery('#dianxiaomi_tracking_provider').length > 0) {

		jQuery.each(fields_id, function (index, item) {
			hide_input_and_label(item);
		});

		var couriers_selected = jQuery('#dianxiaomi_couriers_selected').val();
		var couriers_selected_arr = (couriers_selected) ? JSON.parse(couriers_selected) : [];
		fill_meta_box(couriers_selected_arr);
	}

	if (jQuery('#dianxiaomi_tracking_provider_name').length > 0) {
		jQuery('#dianxiaomi_tracking_provider_name').parent().hide();
	}

	if (jQuery('#dianxiaomi_tracking_required_fields').length > 0) {
		jQuery('#dianxiaomi_tracking_required_fields').parent().hide();
	}

	return dianxiaomi_woocommerce_tracking_onload_run;
};
