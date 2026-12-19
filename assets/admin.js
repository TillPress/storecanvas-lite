(function ($) {
	'use strict';

	function uid() {
		return 'f' + Math.random().toString(36).slice(2, 8);
	}

	function parseJSON(sel, fallback) {
		try {
			var v = $(sel).val();
			if (!v) return fallback;
			var d = JSON.parse(v);
			return Array.isArray(d) ? d : fallback;
		} catch (e) {
			return fallback;
		}
	}

	function fieldTypes() {
		return ( window.scltBuilderTypes && window.scltBuilderTypes.fields ) || {};
	}

	function priceTypes() {
		return ( window.scltBuilderTypes && window.scltBuilderTypes.prices ) || {};
	}

	var OPS = [
		['is', 'is'],
		['is_not', 'is not'],
		['contains', 'contains'],
		['not_contains', 'does not contain'],
		['gt', 'is more than'],
		['gte', 'is at least'],
		['lt', 'is less than'],
		['lte', 'is at most'],
		['empty', 'is empty'],
		['not_empty', 'is not empty'],
		['in', 'is one of (a, b, c)'],
	];
	var NO_VALUE_OPS = ['empty', 'not_empty'];
	var FILE_TYPES = ['jpg', 'png', 'gif', 'webp', 'pdf'];

	/* Older products store one "show if field equals value" rule; the editor shows it as an AND rule. */
	function conditionsOf(f) {
		if (f.conditions && Array.isArray(f.conditions.rules) && f.conditions.rules.length) {
			return { logic: f.conditions.logic === 'or' ? 'or' : 'and', rules: f.conditions.rules.slice() };
		}
		var sf = (f.show_if && f.show_if.field) || f.show_if_field || '';
		var sv = (f.show_if && f.show_if.value != null) ? String(f.show_if.value) : (f.show_if_value || '');
		if (sf && sv !== '') {
			return { logic: 'and', rules: [{ field: sf, op: 'is', value: sv }] };
		}
		return { logic: 'and', rules: [] };
	}

	function ruleHtml(rule, others) {
		var known = false;
		var fieldOpts = '<option value="">Choose a field…</option>' + others
			.map(function (o) {
				var sel = o.id === rule.field;
				if (sel) known = true;
				return '<option value="' + esc(o.id) + '"' + (sel ? ' selected' : '') + '>' + esc(o.label || o.id) + ' (' + esc(o.id) + ')</option>';
			})
			.join('');
		if (rule.field && !known) {
			fieldOpts += '<option value="' + esc(rule.field) + '" selected>Missing field (' + esc(rule.field) + ')</option>';
		}
		var opOpts = OPS.map(function (o) {
			return '<option value="' + o[0] + '"' + ((rule.op || 'is') === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
		}).join('');
		var hideVal = NO_VALUE_OPS.indexOf(rule.op) >= 0;
		return (
			'<div class="sclt-cond-rule" style="margin:3px 0;">' +
			'<select class="sclt-cond-field" aria-label="Field">' + fieldOpts + '</select> ' +
			'<select class="sclt-cond-op" aria-label="Test">' + opOpts + '</select> ' +
			'<input type="text" class="sclt-cond-value" aria-label="Value" placeholder="value" value="' + esc(rule.value != null ? rule.value : '') + '" style="width:120px;' + (hideVal ? 'display:none;' : '') + '" /> ' +
			'<button type="button" class="button-link sclt-cond-remove" aria-label="Remove rule">Remove</button>' +
			'</div>'
		);
	}

	function conditionsHtml(cond, others) {
		return (
			'<div class="sclt-cond" style="margin-top:6px;padding:6px;background:#f6f7f7;">' +
			'<span class="sclt-cond-head"' + (cond.rules.length ? '' : ' style="display:none"') + '>Show this field only when <select class="sclt-cond-logic" aria-label="Match">' +
			'<option value="and"' + (cond.logic !== 'or' ? ' selected' : '') + '>all</option>' +
			'<option value="or"' + (cond.logic === 'or' ? ' selected' : '') + '>any</option>' +
			'</select> of these rules match:</span>' +
			'<div class="sclt-cond-rules">' + cond.rules.map(function (r) { return ruleHtml(r, others); }).join('') + '</div>' +
			'<button type="button" class="button button-small sclt-cond-add">Add condition</button>' +
			'</div>'
		);
	}

	function fileHtml(f) {
		var chosen = Array.isArray(f.file_types) && f.file_types.length ? f.file_types : ['jpg', 'png', 'pdf'];
		return (
			'<div class="sclt-file-wrap" style="margin-top:6px;">File types ' +
			FILE_TYPES.map(function (t) {
				return '<label style="margin-right:6px;"><input type="checkbox" class="sclt-file-type" value="' + t + '"' + (chosen.indexOf(t) >= 0 ? ' checked' : '') + ' /> ' + t.toUpperCase() + '</label>';
			}).join('') +
			' <label>Max size (MB) <input type="number" class="sclt-file-max" min="0.1" step="any" placeholder="5" value="' + (f.max_mb != null ? f.max_mb : '') + '" style="width:70px" /></label>' +
			'</div>'
		);
	}

	function toggleRowParts($row) {
		var type = $row.find('.sclt-field-type').val();
		$row.find('.sclt-file-wrap').toggle(type === 'file');
		$row.find('.sclt-choices-wrap').toggle(CHOICE_TYPES.indexOf(type) >= 0);
		$row.find('.sclt-choice-img-col').toggle(type === 'image_choice');
	}

	/* ---- Choice grid (1.8.0): one row per choice with its own price and stock ---- */
	var CHOICE_TYPES = ['select', 'radio', 'checkbox', 'multi_select', 'image_choice'];

	function choiceImage(c) {
		if (!c || typeof c !== 'object') return '';
		if (c.image_url) return String(c.image_url);
		if (c.image_id) return '#' + c.image_id;
		return '';
	}

	function choiceRowHtml(c) {
		var o = c && typeof c === 'object' ? c : { label: c == null ? '' : String(c) };
		var price = o.price != null && o.price !== '' && Number(o.price) !== 0 ? o.price : '';
		var stock = o.stock_qty != null && o.stock_qty !== '' ? o.stock_qty : '';
		var img = choiceImage(o);
		var thumb = img && img.charAt(0) !== '#' ? '<img src="' + esc(img) + '" alt="" width="28" height="28" style="object-fit:cover;vertical-align:middle;" /> ' : (img ? esc(img) + ' ' : '');
		return (
			'<tr class="sclt-choice-row">' +
			'<td><input type="text" class="sclt-choice-label" aria-label="Choice" value="' + esc(o.label || o.value || '') + '" /></td>' +
			'<td><input type="number" class="sclt-choice-price" aria-label="Extra price" step="0.01" placeholder="0.00" value="' + esc(price) + '" /></td>' +
			'<td><input type="number" class="sclt-choice-stock" aria-label="Stock" min="0" step="1" placeholder="No limit" value="' + esc(stock) + '" /></td>' +
			'<td class="sclt-choice-img-col"><input type="hidden" class="sclt-choice-image" value="' + esc(img) + '" /><span class="sclt-choice-thumb">' + thumb + '</span>' +
			'<button type="button" class="button button-small sclt-choice-pick">Image</button></td>' +
			'<td class="sclt-choice-acts"><button type="button" class="button-link sclt-choice-up" aria-label="Move up">&uarr;</button> ' +
			'<button type="button" class="button-link sclt-choice-remove">Remove</button></td>' +
			'</tr>'
		);
	}

	function choiceGridHtml(choices) {
		return (
			'<div class="sclt-choices-wrap">' +
			'<table class="widefat striped sclt-choice-grid"><thead><tr>' +
			'<th>Choice</th><th>Extra price</th><th>Stock</th><th class="sclt-choice-img-col">Image</th><th></th>' +
			'</tr></thead><tbody>' +
			choices.map(choiceRowHtml).join('') +
			'</tbody></table>' +
			'<p class="sclt-choice-foot"><button type="button" class="button button-small sclt-choice-add">Add choice</button> ' +
			'<input type="text" class="sclt-choice-paste" aria-label="Add several choices" placeholder="Add several: Red, Blue=2, Gold=5@10" /> ' +
			'<button type="button" class="button button-small sclt-choice-paste-add">Add these</button></p>' +
			'<p class="description sclt-choice-help">Extra price is added when the shopper picks that choice (the field price switches to per-choice pricing). Stock empty = no limit; 0 = sold out, the shopper cannot pick it.</p>' +
			'</div>'
		);
	}

	// Read the grid back into choice objects. A row whose label did not change keeps
	// its stored value, id and stock check, so orders, conditions and stock stay linked.
	function readChoiceGrid($r) {
		var out = [];
		$r.find('.sclt-choice-row').each(function () {
			var $c = $(this);
			var label = ($c.find('.sclt-choice-label').val() || '').trim();
			if (!label) return;
			var c = { value: label, label: label };
			var price = ($c.find('.sclt-choice-price').val() || '').trim();
			if (price !== '' && !isNaN(parseFloat(price)) && parseFloat(price) !== 0) c.price = parseFloat(price);
			var stock = ($c.find('.sclt-choice-stock').val() || '').trim();
			if (stock !== '' && /^\d+$/.test(stock)) c.stock_qty = parseInt(stock, 10);
			var img = ($c.find('.sclt-choice-image').val() || '').trim();
			if (img.charAt(0) === '#') {
				if (parseInt(img.slice(1), 10)) c.image_id = parseInt(img.slice(1), 10);
			} else if (img) {
				c.image_url = img;
			}
			var p = $c.data('orig');
			if (p && typeof p === 'object' && (p.label || p.value) === label && p.value) {
				c.value = p.value;
				if (p.id) c.id = p.id;
				if (p.stock_qty_orig != null && p.stock_qty_orig !== '') c.stock_qty_orig = p.stock_qty_orig;
				else if (p.stock_qty != null && p.stock_qty !== '') c.stock_qty_orig = p.stock_qty;
			}
			out.push(c);
		});
		return out;
	}

	/* ---- Fields ---- */
	function renderFields() {
		var fields = parseJSON('#sclt_options_fields_json', []);
		var types = fieldTypes();
		var prices = priceTypes();
		var $list = $('#sclt-fields-list').empty();
		fields.forEach(function (f) {
			if (!f.id) f.id = uid();
		});
		fields.forEach(function (f) {
			var others = fields
				.filter(function (o) { return o.id !== f.id && o.type !== 'heading'; })
				.map(function (o) { return { id: o.id, label: o.label }; });
			var typeOpts = Object.keys(types)
				.map(function (k) {
					return (
						'<option value="' +
						k +
						'"' +
						(f.type === k ? ' selected' : '') +
						'>' +
						esc(types[k]) +
						'</option>'
					);
				})
				.join('');
			var priceOpts = Object.keys(prices)
				.map(function (k) {
					return (
						'<option value="' +
						k +
						'"' +
						(f.price_type === k ? ' selected' : '') +
						'>' +
						esc(prices[k]) +
						'</option>'
					);
				})
				.join('');
			var rolesStr = Array.isArray(f.roles_allowed) ? f.roles_allowed.join(',') : (f.roles_allowed || '');
			var varsStr = Array.isArray(f.variation_ids) ? f.variation_ids.join(',') : (f.variation_ids || '');
			var defVal = Array.isArray(f.default_value) ? f.default_value.join(',') : (f.default_value != null ? f.default_value : '');
			var $row = $(
				'<div class="sclt-row sclt-field-row" style="margin-bottom:8px;padding:8px;border:1px solid #ddd;background:#fff;">' +
					'<input type="hidden" class="sclt-field-id" value="' +
					esc(f.id || uid()) +
					'" />' +
					'<span class="sclt-field-id-show" style="float:right;color:#50575e;">Field ID <code class="sclt-field-id-code" title="Other fields can use this field in their conditions">' +
					esc(f.id || '') +
					'</code></span>' +
					'<label>Label <input type="text" class="sclt-field-label" value="' +
					esc(f.label || '') +
					'" /></label> ' +
					'<label>Type <select class="sclt-field-type">' +
					typeOpts +
					'</select></label> ' +
					'<label><input type="checkbox" class="sclt-field-required"' +
					(f.required ? ' checked' : '') +
					'/> Required</label><br/>' +
					'<label>Price <select class="sclt-field-price-type">' +
					priceOpts +
					'</select></label> ' +
					'<input type="number" class="sclt-field-price" value="' +
					(f.price != null ? f.price : 0) +
					'" step="0.01" style="width:80px" /> ' +
					choiceGridHtml(Array.isArray(f.choices) ? f.choices : []) +
					'<label>Default <input type="text" class="sclt-field-default" value="' +
					esc(defVal) +
					'" style="width:100px" /></label> ' +
					'<label>Min chars <input type="number" class="sclt-field-min-chars" value="' +
					(f.min_chars != null ? f.min_chars : '') +
					'" style="width:60px" /></label> ' +
					'<label>Max chars <input type="number" class="sclt-field-max-chars" value="' +
					(f.max_chars != null ? f.max_chars : '') +
					'" style="width:60px" /></label> ' +
					'<label>Min <input type="number" class="sclt-field-min" value="' +
					(f.min != null ? f.min : '') +
					'" style="width:60px" step="any" /></label> ' +
					'<label>Max <input type="number" class="sclt-field-max" value="' +
					(f.max != null ? f.max : '') +
					'" style="width:60px" step="any" /></label> ' +
					'<label>Step <input type="number" class="sclt-field-step" value="' +
					(f.step != null ? f.step : '') +
					'" style="width:60px" step="any" /></label><br/>' +
					'<label>Roles <input type="text" class="sclt-field-roles" placeholder="customer,wholesale" value="' +
					esc(rolesStr) +
					'" style="width:140px" /></label> ' +
					'<label>Variation IDs <input type="text" class="sclt-field-variations" placeholder="101,102" value="' +
					esc(varsStr) +
					'" style="width:120px" /></label> ' +
					'<button type="button" class="button sclt-remove-field">Remove</button>' +
					fileHtml(f) +
					conditionsHtml(conditionsOf(f), others) +
					'</div>'
			);
			$row.data('scltChoices', Array.isArray(f.choices) ? f.choices : []);
			$row.find('.sclt-choice-row').each(function (i) {
				$(this).data('orig', (f.choices || [])[i]);
			});
			$list.append($row);
			toggleRowParts($row);
		});
	}

	function parseChoiceToken(s) {
		s = s.trim();
		if (!s) return null;
		var stock = null;
		var at = s.lastIndexOf('@');
		if (at > 0 && /^\d+$/.test(s.slice(at + 1))) {
			stock = parseInt(s.slice(at + 1), 10);
			s = s.slice(0, at);
		}
		// Per-choice price for lookup pricing: "Large=10", "Student=-5".
		var price = null;
		var eq = s.lastIndexOf('=');
		if (eq > 0 && /^-?\d+(?:\.\d+)?$/.test(s.slice(eq + 1).trim())) {
			price = parseFloat(s.slice(eq + 1));
			s = s.slice(0, eq).trim();
		}
		var image_url = '';
		var image_id = 0;
		var pipe = s.indexOf('|');
		var label = s;
		if (pipe >= 0) {
			label = s.slice(0, pipe).trim();
			var img = s.slice(pipe + 1).trim();
			if (img.charAt(0) === '#') image_id = parseInt(img.slice(1), 10) || 0;
			else image_url = img;
		}
		var row = { value: label, label: label };
		if (image_url) row.image_url = image_url;
		if (image_id) row.image_id = image_id;
		if (stock != null) row.stock_qty = stock;
		if (price != null) row.price = price;
		return row;
	}

	function syncFields() {
		var fields = [];
		$('#sclt-fields-list .sclt-field-row').each(function () {
			var $r = $(this);
			var type = $r.find('.sclt-field-type').val();
			var choices = CHOICE_TYPES.indexOf(type) >= 0 ? readChoiceGrid($r) : [];
			var row = {
				id: $r.find('.sclt-field-id').val() || uid(),
				type: type,
				label: $r.find('.sclt-field-label').val() || '',
				required: $r.find('.sclt-field-required').is(':checked'),
				price_type: $r.find('.sclt-field-price-type').val() || 'none',
				price: parseFloat($r.find('.sclt-field-price').val()) || 0,
				choices: choices,
			};
			var def = ($r.find('.sclt-field-default').val() || '').trim();
			if (def) row.default_value = def;
			['min_chars', 'max_chars', 'min', 'max', 'step'].forEach(function (k) {
				var cls = '.sclt-field-' + k.replace('_', '-');
				if (k === 'min_chars') cls = '.sclt-field-min-chars';
				if (k === 'max_chars') cls = '.sclt-field-max-chars';
				var v = $r.find(cls).val();
				if (v !== '' && v != null) row[k] = parseFloat(v);
			});
			var roles = ($r.find('.sclt-field-roles').val() || '').trim();
			if (roles) row.roles_allowed = roles.split(/[\s,]+/).filter(Boolean);
			var vars = ($r.find('.sclt-field-variations').val() || '').trim();
			if (vars) row.variation_ids = vars.split(/[\s,]+/).map(function (x) { return parseInt(x, 10); }).filter(Boolean);
			var rules = [];
			$r.find('.sclt-cond-rule').each(function () {
				var $c = $(this);
				var field = $c.find('.sclt-cond-field').val() || '';
				if (!field) return;
				var op = $c.find('.sclt-cond-op').val() || 'is';
				rules.push({ field: field, op: op, value: NO_VALUE_OPS.indexOf(op) >= 0 ? '' : ($c.find('.sclt-cond-value').val() || '') });
			});
			if (rules.length) {
				row.conditions = { logic: $r.find('.sclt-cond-logic').val() === 'or' ? 'or' : 'and', rules: rules };
			}
			if (type === 'file') {
				row.file_types = $r.find('.sclt-file-type:checked').map(function () { return this.value; }).get();
				var maxMb = parseFloat($r.find('.sclt-file-max').val());
				if (maxMb > 0) row.max_mb = maxMb;
			}
			fields.push(row);
		});
		$('#sclt_options_fields_json').val(JSON.stringify(fields));
	}

	function esc(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;')
			.replace(/"/g, '&quot;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;');
	}

	$(function () {
		if (!$('#sclt_product_data').length) {
			return;
		}

		renderFields();

		$('#sclt-add-field').on('click', function () {
			syncFields();
			var fields = parseJSON('#sclt_options_fields_json', []);
			fields.push({
				id: uid(),
				type: 'text',
				label: 'New field',
				required: false,
				price_type: 'none',
				price: 0,
				choices: [],
			});
			$('#sclt_options_fields_json').val(JSON.stringify(fields));
			renderFields();
		});

		$('#sclt-fields-list')
			.on('click', '.sclt-remove-field', function () {
				$(this).closest('.sclt-field-row').remove();
				syncFields();
			})
			.on('click', '.sclt-cond-add', function () {
				syncFields();
				var $row = $(this).closest('.sclt-field-row');
				var fields = parseJSON('#sclt_options_fields_json', []);
				var id = $row.find('.sclt-field-id').val();
				var others = fields
					.filter(function (o) { return o.id !== id && o.type !== 'heading'; })
					.map(function (o) { return { id: o.id, label: o.label }; });
				$row.find('.sclt-cond-rules').append(ruleHtml({ field: '', op: 'is', value: '' }, others));
				$row.find('.sclt-cond-head').show();
			})
			.on('click', '.sclt-cond-remove', function () {
				var $row = $(this).closest('.sclt-field-row');
				$(this).closest('.sclt-cond-rule').remove();
				if (!$row.find('.sclt-cond-rule').length) $row.find('.sclt-cond-head').hide();
				syncFields();
			})
			.on('change', '.sclt-cond-op', function () {
				$(this).siblings('.sclt-cond-value').toggle(NO_VALUE_OPS.indexOf($(this).val()) < 0);
			})
			.on('click', '.sclt-choice-add', function () {
				var $rows = $(this).closest('.sclt-choices-wrap').find('.sclt-choice-grid tbody');
				var $tr = $(choiceRowHtml({ label: '' }));
				$rows.append($tr);
				toggleRowParts($(this).closest('.sclt-field-row'));
				$tr.find('.sclt-choice-label').trigger('focus');
			})
			.on('click', '.sclt-choice-paste-add', function () {
				var $wrap = $(this).closest('.sclt-choices-wrap');
				var $in = $wrap.find('.sclt-choice-paste');
				var list = ($in.val() || '').split(/[,\n]/).map(parseChoiceToken).filter(Boolean);
				list.forEach(function (c) {
					$wrap.find('.sclt-choice-grid tbody').append(choiceRowHtml(c));
				});
				$in.val('');
				toggleRowParts($(this).closest('.sclt-field-row'));
				syncFields();
			})
			.on('keydown', '.sclt-choice-paste', function (e) {
				if (e.key === 'Enter') {
					e.preventDefault(); // never submit the product form from here.
					$(this).siblings('.sclt-choice-paste-add').trigger('click');
				}
			})
			.on('click', '.sclt-choice-remove', function () {
				$(this).closest('.sclt-choice-row').remove();
				syncFields();
			})
			.on('click', '.sclt-choice-up', function () {
				var $tr = $(this).closest('.sclt-choice-row');
				$tr.prev('.sclt-choice-row').before($tr);
				syncFields();
			})
			.on('change', '.sclt-choice-price', function () {
				// A per-choice price only counts with per-choice (lookup) pricing.
				var $row = $(this).closest('.sclt-field-row');
				var $pt = $row.find('.sclt-field-price-type');
				if (parseFloat($(this).val()) && $pt.val() !== 'lookup' && $pt.find('option[value="lookup"]').length) {
					$pt.val('lookup');
				}
			})
			.on('click', '.sclt-choice-pick', function () {
				var $tr = $(this).closest('.sclt-choice-row');
				if (!window.wp || !wp.media) return;
				var frame = wp.media({ title: 'Choice image', multiple: false, library: { type: 'image' } });
				frame.on('select', function () {
					var a = frame.state().get('selection').first().toJSON();
					var url = (a.sizes && a.sizes.thumbnail && a.sizes.thumbnail.url) || a.url;
					$tr.find('.sclt-choice-image').val('#' + a.id);
					$tr.find('.sclt-choice-thumb').html('<img src="' + esc(url) + '" alt="" width="28" height="28" style="object-fit:cover;vertical-align:middle;" /> ');
					syncFields();
				});
				frame.open();
			})
			.on('change', '.sclt-field-type', function () {
				toggleRowParts($(this).closest('.sclt-field-row'));
			})
			.on('change', '.sclt-field-label', function () {
				// Keep the field names in other rows' condition pickers current.
				var $row = $(this).closest('.sclt-field-row');
				var id = $row.find('.sclt-field-id').val();
				var text = ($(this).val() || id) + ' (' + id + ')';
				$('#sclt-fields-list .sclt-cond-field option').filter(function () { return this.value === id; }).text(text);
			})
			.on('change', 'input,select', syncFields);

		// Before product save, force sync.
		$('#post').on('submit', function () {
			syncFields();
		});
	});
})(jQuery);
