/**
 * Select2 product search (load all products once, filter locally) for:
 *   /pos/create, /sells/create  -> adds row via pos_product_row()
 *   /purchases/create           -> adds row via get_purchase_entry_row()
 *
 * All products for the selected location are fetched once from /products/list (empty term)
 * and kept in memory. Typing in select2 only filters that list in the browser.
 * The list is reloaded only when location / price group / search fields change.
 *
 * The original input#search_product is kept in the DOM (visually hidden) because existing code
 * focuses / enables / disables it. This file mirrors that state on the select2.
 */
$(document).ready(function () {
    var $input = $('input#search_product');
    if (!$input.length || typeof $.fn.select2 === 'undefined') {
        return;
    }

    var is_purchase = $('form#add_purchase_form').length > 0;
    var PAGE_SIZE = 50;

    // Stop the old jQuery UI autocomplete
    if ($input.data('ui-autocomplete')) {
        $input.autocomplete('disable');
    }

    if (!$('#product_search_select2_css').length) {
        $('head').append(
            '<style id="product_search_select2_css">' +
                '.input-group .select2-container.product-search-s2-wrap{display:table-cell;width:100% !important;vertical-align:middle;}' +
                '.product-search-s2 .select2-selection--single,.product-search-s2.select2-selection--single{height:34px;border-radius:0;}' +
                '.product-search-s2 .select2-selection__rendered{line-height:32px !important;}' +
                '.product-search-s2 .select2-selection__arrow{height:32px !important;}' +
                '.product-search-s2-dropdown .select2-results__option[aria-disabled=true]{color:#b0b0b0;}' +
                '.product-search-s2-dropdown .select2-results>.select2-results__options{max-height:350px;}' +
                'input#search_product.s2-hidden-input{position:absolute !important;width:1px !important;height:1px !important;padding:0 !important;border:0 !important;opacity:0 !important;pointer-events:none;}' +
            '</style>'
        );
    }

    var placeholder = $input.attr('placeholder') || '';
    var $select = $('<select id="search_product_select2" class="form-control" style="width:100%;"></select>');
    $select.append('<option></option>');
    $input.after($select);
    $input.addClass('s2-hidden-input').attr('tabindex', '-1');

    // ---------------- helpers ----------------
    function getLang(key, fallback) {
        return typeof LANG !== 'undefined' && LANG[key] ? LANG[key] : fallback;
    }

    // Server already HTML-escapes name / variation / sub_sku; decode for matching
    var decoder = document.createElement('textarea');
    function decode(s) {
        if (s === null || s === undefined) return '';
        decoder.innerHTML = String(s);
        return decoder.value;
    }

    function posFlags() {
        return {
            is_overselling_allowed: $('input#is_overselling_allowed').length > 0,
            for_so: $('#sale_type').length && $('#sale_type').val() == 'sales_order',
            is_draft: $('#status').length && ($('#status').val() == 'quotation' || $('#status').val() == 'draft')
        };
    }

    function posItemSelectable(item) {
        var f = posFlags();
        return item.enable_stock != 1 || item.qty_available > 0 || f.is_overselling_allowed || f.for_so || f.is_draft;
    }

    function getSearchFields() {
        var fields = [];
        $('.search_fields:checked').each(function () {
            fields.push($(this).val());
        });
        return fields.length ? fields : ['name', 'sku'];
    }

    function getPriceGroup() {
        var price_group = '';
        if ($('#price_group').length > 0) {
            price_group = $('#price_group').val();
        }
        if ($('#default_price_group').length > 0 && !price_group) {
            price_group = $('#default_price_group').val();
        }
        if ($('#types_of_service_price_group').length > 0 && $('#types_of_service_price_group').val()) {
            price_group = $('#types_of_service_price_group').val();
        }
        return price_group || '';
    }

    function getLocationId() {
        return is_purchase ? $('#location_id').val() : $('input#location_id').val();
    }

    function fmt(n) {
        return __currency_trans_from_en(n, false, false, __currency_precision, true);
    }

    // ---------------- product cache ----------------
    var all_products = [];
    var loaded_key = null;
    var loading_xhr = null;
    var is_loading = false;

    function cacheKey() {
        return [getLocationId(), is_purchase ? '' : getPriceGroup(), is_purchase ? '' : getSearchFields().join(',')].join('|');
    }

    function buildPosItems(data) {
        return $.map(data || [], function (item) {
            item.id = item.variation_id + '_' + (item.purchase_line_id || '');
            item.text = decode(item.name);
            item._name = decode(item.name).toLowerCase();
            item._sku = decode(item.sub_sku).toLowerCase();
            item._lot = (item.lot_number ? String(item.lot_number) : '').toLowerCase();
            return item;
        });
    }

    function buildPurchaseItems(data) {
        // Same shape as /purchases/get_products: parent row (variation_id 0) for variable products + each variation
        var groups = {}, order = [];
        $.each(data || [], function (i, row) {
            if (row.enable_stock != 1) return; // purchase only lists stock-enabled products
            if (!groups[row.product_id]) {
                groups[row.product_id] = { name: decode(row.name), type: row.type, variations: [] };
                order.push(row.product_id);
            }
            groups[row.product_id].variations.push(row);
        });
        var items = [];
        $.each(order, function (i, pid) {
            var g = groups[pid];
            if (g.type == 'variable' && g.variations.length > 0) {
                var sku = decode(g.variations[0].sub_sku);
                items.push({
                    id: 'p_' + pid,
                    product_id: pid,
                    variation_id: 0,
                    text: g.name + ' - ' + sku,
                    _name: g.name.toLowerCase(),
                    _sku: sku.toLowerCase(),
                    _lot: ''
                });
            }
            $.each(g.variations, function (j, v) {
                var text = g.name;
                if (g.type == 'variable') {
                    text += ' (' + decode(v.variation) + ')';
                }
                var sub_sku = decode(v.sub_sku);
                items.push({
                    id: 'v_' + v.variation_id,
                    product_id: pid,
                    variation_id: v.variation_id,
                    text: text + ' - ' + sub_sku,
                    _name: text.toLowerCase(),
                    _sku: sub_sku.toLowerCase(),
                    _lot: ''
                });
            });
        });
        return items;
    }

    function loadProducts(force) {
        var location_id = getLocationId();
        if (!location_id) {
            all_products = [];
            loaded_key = null;
            return;
        }
        var key = cacheKey();
        if (!force && key === loaded_key) return;

        if (loading_xhr) {
            loading_xhr.abort();
        }
        is_loading = true;
        loaded_key = key;

        var params = { term: '', location_id: location_id };
        if (is_purchase) {
            params.search_fields = ['name', 'sku'];
        } else {
            var f = posFlags();
            params.price_group = getPriceGroup();
            params.not_for_selling = 0;
            params.search_fields = getSearchFields();
            params.customer_id = $('select#customer_id').val();
            params.is_sales_order = f.for_so ? true : false;
            params.is_draft = f.is_draft ? true : false;
        }

        loading_xhr = $.ajax({
            url: '/products/list',
            dataType: 'json',
            data: params,
            success: function (data) {
                all_products = is_purchase ? buildPurchaseItems(data) : buildPosItems(data);
                is_loading = false;
                loading_xhr = null;
                refreshOpenDropdown();
            },
            error: function (xhr, status) {
                if (status === 'abort') return;
                is_loading = false;
                loading_xhr = null;
                loaded_key = null;
                toastr.error(getLang('something_went_wrong', 'Could not load products'));
            }
        });
    }

    function refreshOpenDropdown() {
        var s2 = $select.data('select2');
        if (s2 && s2.isOpen()) {
            var $search = $('.product-search-s2-dropdown .select2-search__field');
            $search.trigger('input');
        }
    }

    function filterProducts(term) {
        term = $.trim(term || '').toLowerCase();
        if (!term) return all_products;

        var fields = is_purchase ? ['name', 'sku'] : getSearchFields();
        var use_name = $.inArray('name', fields) !== -1;
        var use_sku = $.inArray('sku', fields) !== -1 || $.inArray('sub_sku', fields) !== -1;
        var use_lot = $.inArray('lot', fields) !== -1;
        var words = term.split(/\s+/);

        var exact = [], starts = [], contains = [];
        for (var i = 0; i < all_products.length; i++) {
            var p = all_products[i];
            if (use_sku && p._sku === term || use_lot && p._lot && p._lot === term) {
                exact.push(p);
                continue;
            }
            var hit = false;
            if (use_name) {
                hit = true;
                for (var w = 0; w < words.length; w++) {
                    if (p._name.indexOf(words[w]) === -1) { hit = false; break; }
                }
            }
            if (!hit && use_sku && p._sku.indexOf(term) !== -1) hit = true;
            if (!hit && use_lot && p._lot && p._lot.indexOf(term) !== -1) hit = true;
            if (hit) {
                if (p._name.indexOf(term) === 0 || p._sku.indexOf(term) === 0) starts.push(p);
                else contains.push(p);
            }
        }
        return exact.concat(starts, contains);
    }

    // ---------------- adding rows ----------------
    var auto_add_timer = null;
    var current_term = '';

    function clearAutoAdd() {
        if (auto_add_timer) {
            clearTimeout(auto_add_timer);
            auto_add_timer = null;
        }
    }

    function addItem(item, term) {
        clearAutoAdd();
        if (is_purchase) {
            get_purchase_entry_row(item.product_id, item.variation_id);
            return;
        }
        if (!posItemSelectable(item)) {
            alert(getLang('out_of_stock', 'Out of stock'));
            return;
        }
        var purchase_line_id = item.purchase_line_id && term && term == item.lot_number ? item.purchase_line_id : null;
        pos_product_row(item.variation_id, purchase_line_id);
    }

    function closeAndReset() {
        clearAutoAdd();
        setTimeout(function () {
            $select.val(null).trigger('change.select2');
            $select.select2('close');
        }, 0);
    }

    // Barcode scan / single match: auto add after typing stops (same behaviour as before)
    function scheduleAutoAdd(term, results) {
        clearAutoAdd();
        var t = $.trim(term || '');
        if (t.length < 2 || !results.length) return;

        var lc = t.toLowerCase();
        var target = null;
        var first = results[0];
        if (first._sku === lc || (first._lot && first._lot === lc)) {
            target = first; // exact sku / lot match
        } else if (results.length === 1) {
            target = first;
        }
        if (!target || target.variation_id === 0) return;
        if (!is_purchase && !posItemSelectable(target)) return;

        auto_add_timer = setTimeout(function () {
            auto_add_timer = null;
            var s2 = $select.data('select2');
            if (!s2 || !s2.isOpen() || current_term !== term) return;
            addItem(target, t);
            closeAndReset();
        }, 400);
    }

    // ---------------- select2 ----------------
    $select.select2({
        placeholder: placeholder,
        allowClear: false,
        minimumInputLength: 0,
        // Always show the search box (global default in common.js is 6, which hides it
        // while products are loading or when the list is short)
        minimumResultsForSearch: 0,
        containerCssClass: 'product-search-s2',
        dropdownCssClass: 'product-search-s2-dropdown',
        language: {
            noResults: function () {
                if (is_loading) {
                    return getLang('loading', 'Loading...');
                }
                if (is_purchase && current_term) {
                    return $('<span>' + escapeHtml(getLang('no_products_found', 'No products found')) +
                        ' &mdash; <a href="#" class="s2-quick-add-product">' +
                        escapeHtml(__translate('add_name_as_new_product', { term: current_term })) + '</a></span>');
                }
                return getLang('no_products_found', 'No products found');
            }
        },
        ajax: {
            delay: 0,
            transport: function (params, success) {
                var term = params.data.term || '';
                var page = params.data.page || 1;
                current_term = term;

                if (!loaded_key) {
                    loadProducts();
                }
                var results = is_loading ? [] : filterProducts(term);

                if (!is_purchase) {
                    $.each(results, function (i, item) {
                        item.disabled = !posItemSelectable(item);
                    });
                }

                if (page === 1) {
                    scheduleAutoAdd(term, results);
                }

                var start = (page - 1) * PAGE_SIZE;
                success({
                    results: results.slice(start, start + PAGE_SIZE),
                    pagination: { more: start + PAGE_SIZE < results.length }
                });
                return { abort: function () {} };
            },
            processResults: function (data) {
                return data;
            }
        },
        escapeMarkup: function (m) {
            return m;
        },
        templateResult: function (item) {
            if (item.loading) {
                return escapeHtml(item.text);
            }
            if (is_purchase) {
                return escapeHtml(item.text);
            }
            // name / variation / sub_sku already escaped by server
            var html = '<div>' + item.name;
            if (item.type == 'variable') {
                html += '-' + item.variation;
            }
            var price = item.variation_group_price ? item.variation_group_price : item.selling_price;
            html += ' (' + item.sub_sku + ')<br> Price: ' + fmt(price);
            if (item.disabled) {
                html += ' (Out of stock)';
            } else if (item.enable_stock == 1) {
                html += ' - ' + fmt(item.qty_available) + escapeHtml(item.unit || '');
            }
            return html + '</div>';
        },
        templateSelection: function (item) {
            return escapeHtml(item.text || placeholder);
        }
    });

    $select.data('select2').$container.addClass('product-search-s2-wrap');

    // ---------------- events ----------------
    $select.on('select2:select', function (e) {
        addItem(e.params.data, current_term);
        closeAndReset();
    });

    $select.on('select2:open', function () {
        setTimeout(function () {
            var f = document.querySelector('.product-search-s2-dropdown .select2-search__field');
            if (f) f.focus();
        }, 0);
    });

    $select.on('select2:close', function () {
        clearAutoAdd();
    });

    // Purchase: quick add product from "no results"
    $(document).on('click', '.s2-quick-add-product', function (e) {
        e.preventDefault();
        var term = current_term;
        $select.select2('close');
        $.ajax({
            url: '/products/quick_add?product_name=' + encodeURIComponent(term),
            dataType: 'html',
            success: function (result) {
                $('.quick_add_product_modal').html(result).modal('show');
            }
        });
    });

    // Existing code calls $('input#search_product').focus() -> open select2 instead
    $input.on('focus', function () {
        if (!$select.prop('disabled')) {
            $select.select2('open');
        }
    });

    // Mirror disabled state of original input; (re)load products when search gets enabled
    function syncDisabled() {
        var disabled = $input.prop('disabled');
        $select.prop('disabled', disabled);
        if (!disabled) {
            loadProducts();
        }
    }
    syncDisabled();
    if (window.MutationObserver) {
        new MutationObserver(syncDisabled).observe($input[0], { attributes: true, attributeFilter: ['disabled'] });
    }

    // Reload list when things that change the product list change
    var reload_selectors = is_purchase
        ? 'select#location_id'
        : 'select#select_location_id, select#price_group, #types_of_service_price_group, .search_fields';
    $(document).on('change', reload_selectors, function () {
        setTimeout(function () {
            loadProducts();
        }, 50);
    });

    // POS: Tab from search jumps to last quantity (same as before)
    if (!is_purchase) {
        $(document).on('keydown', '.product-search-s2-dropdown .select2-search__field', function (e) {
            if (e.which == 9 && $('#pos_table tbody tr').length > 0) {
                e.preventDefault();
                $select.select2('close');
                $('#pos_table tbody tr:last').find('input.pos_quantity').focus().select();
            }
        });
    }

    // Open on load if the original input had autofocus and search is enabled
    if ($input.is('[autofocus]') && !$input.prop('disabled') && !$('#__is_mobile').length) {
        setTimeout(function () {
            $select.select2('open');
        }, 300);
    }
});
