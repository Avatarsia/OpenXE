/* SPDX-License-Identifier: AGPL-3.0-only */
(function ($) {
    'use strict';

    $(function () {
        $('.wc-assignment').each(function () {
            var $page = $(this);
            var $error = $page.find('[data-wc-assignment-error]');
            var $status = $page.find('[data-wc-assignment-status]');
            var url = $page.attr('data-url');
            var category = $page.attr('data-category');
            var onlyUnassigned = $page.attr('data-unassigned') === '1';
            var busy = false;
            var scrollKey = 'wc-assignment-scroll';
            var labels = {
                toggle_shop: 'im Shop',
                toggle_soldout: 'nicht mehr lieferbar',
                toggle_onrequest: 'auf Nachfrage lieferbar'
            };

            // Restore scroll position and focused row after a reload triggered by this page.
            try {
                var saved = JSON.parse(window.sessionStorage.getItem(scrollKey) || 'null');
                window.sessionStorage.removeItem(scrollKey);
                if (saved && window.location.href.indexOf(saved.url) !== -1) {
                    window.scrollTo(0, saved.y);
                    var focusTarget = saved.article
                        ? $page.find('tr[data-article="' + saved.article + '"] :input:visible')[0] : null;
                    if (focusTarget) {
                        focusTarget.focus({preventScroll: true});
                    }
                }
            } catch (ignore) {
                // Without storage the page simply starts at the top.
            }

            function reload(target) {
                try {
                    window.sessionStorage.setItem(scrollKey, JSON.stringify({
                        url: target,
                        y: window.scrollY,
                        article: $(document.activeElement).closest('tr[data-article]').attr('data-article') || ''
                    }));
                } catch (ignore) {
                    // Storage may be unavailable (private mode); reload without restoring.
                }
                window.location.href = target;
            }

            // A main article row together with the variant rows directly below it.
            function groupRows($row) {
                return $row.add($row.nextUntil('tr:not(.wc-row-variant)'));
            }

            function rowNumber($row) {
                return $.trim($row.find('th').first().text());
            }

            function updateToggle(cmd, response, $checkbox) {
                var $row = $checkbox.closest('tr');
                var message = 'Gespeichert.';
                if (response.cleared) {
                    // "nicht mehr lieferbar" and "auf Nachfrage lieferbar" exclude each other.
                    $row.find(':checkbox[data-command="' + response.cleared + '"]').prop('checked', false);
                    message += ' "' + labels[response.cleared] + '" wurde entfernt.';
                }
                if (cmd === 'toggle_shop' && onlyUnassigned) {
                    // The row stays in the "nicht im Shop" list so nothing shifts; it is only marked.
                    groupRows($row).toggleClass('wc-row-in-shop', $checkbox.prop('checked'));
                    if ($checkbox.prop('checked')) {
                        message = 'Artikel ' + rowNumber($row) + ' ist jetzt im Shop.';
                    }
                }
                $status.text(message).prop('hidden', false);
            }

            function updateCategoryCell(cmd, response, $control) {
                var $row = $page.find('tr[data-article="' + response.article + '"]');
                var label = $control.is('select') ? $.trim($control.find('option:selected').text()) : '';
                var $cell = $(response.cell);
                $row.children('td.wc-col-category').replaceWith($cell);
                // The row (and its variants) leaves "ohne Kategorie" resp. the selected category: mark it, keep it in place.
                if ((cmd === 'cat_assign' && category === '0') || (cmd === 'cat_unassign' && category !== '0' && category !== 'all')) {
                    groupRows($row).addClass('wc-row-changed');
                }
                $status.text(cmd === 'cat_assign'
                    ? 'Artikel ' + rowNumber($row) + (label ? ' der Kategorie "' + label + '"' : '') + ' zugeordnet.'
                    : 'Artikel ' + rowNumber($row) + ' aus der Kategorie entfernt.').prop('hidden', false);
                $cell.find(':input').first().trigger('focus');
            }

            function showError(message) {
                $error.text(message).prop('hidden', false).attr('tabindex', '-1').trigger('focus');
            }

            function save($control, data) {
                var cmd = $control.attr('data-command');
                var checkbox = $control.is(':checkbox');
                var select = $control.is('select');
                if (busy) {
                    if (checkbox) {
                        $control.prop('checked', !$control.prop('checked'));
                    } else if (select) {
                        $control.val('');
                    }
                    return;
                }
                var $active = $(document.activeElement);
                var $enabledControls = $page.find('[data-command], [data-command] :input').filter(':input:enabled');
                var navigating = false;
                busy = true;
                $enabledControls.prop('disabled', true);
                $error.prop('hidden', true);
                $status.prop('hidden', true);

                function failed(message) {
                    if (checkbox) {
                        $control.prop('checked', !$control.prop('checked'));
                    } else if (select) {
                        $control.val('');
                    }
                    if (cmd === 'stock_set' && $stockDialog[0].open) {
                        // The page error sits behind the modal dialog, so report inside it.
                        $stockDialog.find('[data-wc-stock-error]')
                            .text(message || 'Die \u00c4nderung konnte nicht gespeichert werden.').prop('hidden', false);
                        return;
                    }
                    showError(message || 'Die \u00c4nderung konnte nicht gespeichert werden.');
                }

                $.ajax({
                    url: url + '&cmd=' + encodeURIComponent(cmd),
                    method: 'POST',
                    dataType: 'json',
                    data: $.extend({
                        csrf_token: $page.attr('data-token'),
                        shop: $page.attr('data-shop'),
                        category: category,
                        // The listed view, so cat_assign/cat_unassign can render the row's new category cell.
                        view: category
                    }, data)
                }).done(function (response) {
                    if (!response || response.ok !== true) {
                        failed(response && response.error);
                    } else if (cmd === 'stock_set') {
                        var $cell = $(response.cell);
                        $page.find('tr[data-article="' + response.article + '"] td.wc-col-stock').replaceWith($cell);
                        closeStockDialog();
                        $status.text('Gespeichert.').prop('hidden', false);
                        // The focused control was replaced; keep keyboard users in the same cell.
                        $cell.find('input[data-place], [data-stock-dialog]').first().trigger('focus');
                    } else if (response.cell !== undefined && $page.find('tr[data-article="' + response.article + '"]').length) {
                        updateCategoryCell(cmd, response, $control);
                    } else if (checkbox) {
                        // Checkbox toggles never reload the page.
                        updateToggle(cmd, response, $control);
                    } else {
                        // Tree edits (and assigning an article that is not listed) need the server-rendered page.
                        var next = response.category === undefined ? category : response.category;
                        // Stay on the current page when the view itself does not change.
                        var current = /[?&]page=(\d+)/.exec(window.location.search);
                        navigating = true;
                        reload(url + '&category=' + encodeURIComponent(next)
                            + (onlyUnassigned ? '&unassigned=1' : '')
                            + (String(next) === String(category) && current ? '&page=' + current[1] : ''));
                    }
                }).fail(function () {
                    failed();
                }).always(function () {
                    if (!navigating) {
                        busy = false;
                        $enabledControls.prop('disabled', false);
                        if ($error.prop('hidden') && $active.is(':input') && $.contains(document, $active[0])) {
                            $active.trigger('focus');
                        }
                    }
                });
            }

            var $stockDialog = $('<dialog class="wc-stock-dialog" aria-label="Lagerbestand korrigieren"></dialog>').appendTo($page);

            function closeStockDialog() {
                if ($stockDialog[0].open) {
                    $stockDialog[0].close();
                }
            }

            $stockDialog.on('close', function () {
                $stockDialog.empty();
            });

            $page.on('click', '[data-stock-dialog]', function () {
                var $row = $(this).closest('[data-article]');
                var template = $(this).siblings('template.wc-stock-template')[0];
                if (!template || busy) {
                    return;
                }
                $stockDialog.empty().append(document.importNode(template.content, true));
                $stockDialog.find('form').attr('data-article', $row.attr('data-article'))
                    .prepend('<p class="error" role="alert" data-wc-stock-error hidden></p>');
                $stockDialog[0].showModal();
                $stockDialog.find('input[data-place]').first().trigger('focus');
            });

            $page.on('click', '[data-stock-close]', function () {
                closeStockDialog();
            });

            $page.on('submit', 'form[data-command="stock_set"]', function (event) {
                event.preventDefault();
                var $form = $(this);
                var counts = $form.find('input[data-place]').map(function () {
                    var $input = $(this);
                    return $input.attr('data-place') + ':' + $input.attr('data-expected') + ':' + $.trim($input.val());
                }).get().join(';');
                save($form, {
                    article: $form.closest('[data-article]').attr('data-article'),
                    counts: counts
                });
            });

            $page.on('submit', 'form[data-command]:not([data-command="stock_set"])', function (event) {
                event.preventDefault();
                var $form = $(this);
                var data = {};
                $form.serializeArray().forEach(function (field) {
                    data[field.name] = field.value;
                });
                save($form, data);
            });

            $page.on('change', ':checkbox[data-command]', function () {
                var $checkbox = $(this);
                save($checkbox, {
                    article: $checkbox.closest('[data-article]').attr('data-article'),
                    enabled: $checkbox.prop('checked') ? '1' : '0'
                });
            });

            $page.on('change', 'select[data-command]', function () {
                var $select = $(this);
                var targetCategory = $select.val();
                if (!targetCategory) {
                    return;
                }
                save($select, {
                    article: $select.closest('[data-article]').attr('data-article'),
                    category: targetCategory
                });
            });

            // Filter selects in the table head submit the GET filter form (no data-command, no AJAX).
            $page.on('change', 'select[form="wc-assignment-filter"]', function () {
                var form = document.getElementById('wc-assignment-filter');
                if (form.requestSubmit) {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            });

            $page.on('click', 'button[data-command]', function () {
                var $button = $(this);
                save($button, {article: $button.closest('[data-article]').attr('data-article') || ''});
            });
        });
    });
}(jQuery));
