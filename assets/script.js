/* PicsNPals v4 - Frontend scanner med live tidslinje */
(function ($) {
    'use strict';

    var state = {
        running: false,
        total:   0,
        scanned: 0,
        found:   0,
        pages:   [],
    };

    /* --- GEM ADGANGSKODE --- */
    $('#pnp-pw-save').on('click', function () {
        var pw  = $('#pnp-pw-input').val();
        var $st = $('#pnp-pw-status');
        $st.html('<span style="color:#94a3b8">Gemmer...</span>');
        $.post(PNP.ajax, { action: 'pnp_save_password', nonce: PNP.nonce, password: pw })
            .done(function (res) {
                if (res.success) {
                    $st.html(res.data.saved
                        ? '<span class="pnp-pwbar__ok">&#10003; Gemt &mdash; bruges automatisk ved scanning</span>'
                        : '<span style="color:#94a3b8">Adgangskode slettet</span>'
                    );
                } else {
                    $st.html('<span style="color:#ef4444">Fejl</span>');
                }
            })
            .fail(function () {
                $st.html('<span style="color:#ef4444">Netvaerksfejl</span>');
            });
    });

    $('#pnp-pw-input').on('keydown', function (e) {
        if (e.key === 'Enter') $('#pnp-pw-save').trigger('click');
    });

    /* --- START SCANNING --- */
    $('#pnp-scan-btn').on('click', function () {
        if (state.running) return;
        startScan();
    });

    function startScan() {
        state.running = true;
        state.scanned = 0;
        state.found   = 0;

        $('#pnp-scan-overlay').show();
        $('#pnp-timeline').empty();
        setBar(0);
        setStats(0, '-', 0);

        $.post(PNP.ajax, { action: 'pnp_init', nonce: PNP.nonce })
            .done(function (res) {
                if (!res.success) { showError(res.data); return; }
                state.total = res.data.total;
                state.pages = res.data.pages;
                setStats(0, state.total, 0);
                addTimelineHeader('Fandt ' + state.total + ' sider - starter scanning...');
                nextPage();
            })
            .fail(function () { showError('Netvaerksfejl ved opstart.'); });
    }

    /* --- SCAN EN SIDE AD GANGEN --- */
    function nextPage() {
        var pageInfo = state.pages[state.scanned] || null;
        var title    = pageInfo ? pageInfo.title : '...';
        var type     = pageInfo ? pageInfo.type  : '';
        var scanRow  = addTimelineRow('is-scan', title, type, '');
        scrollTimeline();

        $.post(PNP.ajax, { action: 'pnp_batch', nonce: PNP.nonce })
            .done(function (res) {
                if (!res.success) { showError(res.data); return; }
                var d = res.data;

                if (d.done) {
                    updateRow(scanRow, 'is-ok', title, type, '&#10003; Faerdig');
                    setBar(100);
                    setStats(d.scanned, d.total, d.images_found || state.found);
                    addTimelineHeader('&#10003; Scanning faerdig - genindlaesser...');
                    scrollTimeline();
                    setTimeout(function () { window.location.reload(); }, 900);
                    return;
                }

                var page   = d.page;
                var found  = page.found || 0;
                var ms     = page.ms || 0;
                var label  = found > 0 ? found + ' billede' + (found !== 1 ? 'r' : '') : '';
                var metaMs = ms > 0 ? ms + ' ms' : '';
                var meta   = [
                    label  ? '<span class="pnp-tl-item__found">' + label + '</span>' : '',
                    metaMs
                ].filter(Boolean).join(' &middot; ');

                updateRow(scanRow, page.error ? 'is-error' : 'is-ok', page.title, page.type, meta);
                state.scanned = d.scanned;
                state.found   = d.images_found || 0;
                setBar(d.pct);
                setStats(d.scanned, d.total, state.found);
                scrollTimeline();
                setTimeout(nextPage, 80);
            })
            .fail(function () {
                setTimeout(nextPage, 2000);
            });
    }

    /* --- TIMELINE HELPERS --- */
    function addTimelineRow(status, title, type, meta) {
        var typeLabel = type ? ' <span class="pnp-card__ptype">[' + escHtml(type) + ']</span>' : '';
        var $row = $(
            '<div class="pnp-tl-item ' + status + '">' +
            '  <div class="pnp-tl-item__dot"></div>' +
            '  <div class="pnp-tl-item__title">' + escHtml(title) + typeLabel + '</div>' +
            '  <div class="pnp-tl-item__meta">' + meta + '</div>' +
            '</div>'
        );
        $('#pnp-timeline').append($row);
        return $row;
    }

    function addTimelineHeader(text) {
        $('#pnp-timeline').append(
            '<div style="padding:6px 22px;font-size:.72rem;font-weight:700;color:#94a3b8;' +
            'letter-spacing:.5px;text-transform:uppercase;">' + text + '</div>'
        );
    }

    function updateRow($row, status, title, type, meta) {
        var typeLabel = type ? ' <span class="pnp-card__ptype">[' + escHtml(type) + ']</span>' : '';
        $row.removeClass('is-scan is-ok is-error').addClass(status);
        $row.find('.pnp-tl-item__title').html(escHtml(title) + typeLabel);
        $row.find('.pnp-tl-item__meta').html(meta);
    }

    function scrollTimeline() {
        var $tl = $('#pnp-timeline');
        $tl.scrollTop($tl[0].scrollHeight);
    }

    function setBar(pct) {
        $('#pnp-bar').css('width', Math.min(pct, 100) + '%');
    }

    function setStats(scanned, total, found) {
        $('#pnp-stat-scanned').text(scanned);
        $('#pnp-stat-total').text(total === '-' ? '-' : total);
        $('#pnp-stat-found').text(found);
    }

    function showError(msg) {
        state.running = false;
        addTimelineHeader('Fejl: ' + msg);
        setTimeout(function () {
            $('#pnp-scan-overlay').hide();
            alert('Scanningsfejl: ' + msg);
        }, 1200);
    }

    function escHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /* --- CHECKBOXES --- */
    function updateCount() {
        var n = $('.pnp-cb:checked').length;
        $('#pnp-count').text(n + ' valgt');
        $('#pnp-bulk-delete').prop('disabled', n === 0);
        $('.pnp-card').each(function () {
            var $cb = $(this).find('.pnp-cb');
            if ($cb.length) $(this).toggleClass('is-selected', $cb.is(':checked'));
        });
    }
    $(document).on('change', '.pnp-cb', updateCount);

    $('#pnp-select-all').on('change', function () {
        $('.pnp-cb').prop('checked', $(this).is(':checked'));
        updateCount();
    });

    /* --- SLET ENKELT --- */
    $(document).on('click', '.pnp-del', function () {
        var id    = $(this).data('id');
        var $card = $(this).closest('.pnp-card');
        if (!confirm('Slet dette billede permanent? Dette kan ikke fortrydes.')) return;
        $card.addClass('is-deleting');
        $.post(PNP.ajax, { action: 'pnp_delete', nonce: PNP.nonce, id: id })
            .done(function (res) {
                if (res.success) {
                    $card.animate({ opacity: 0, height: 0, marginBottom: 0 }, 280, function () { $(this).remove(); });
                } else {
                    $card.removeClass('is-deleting');
                    alert('Fejl: ' + res.data);
                }
            })
            .fail(function () { $card.removeClass('is-deleting'); alert('Netvaerksfejl.'); });
    });

    /* --- BULK SLET --- */
    $('#pnp-bulk-delete').on('click', function () {
        var ids = $('.pnp-cb:checked').map(function () { return $(this).val(); }).get();
        if (!ids.length) return;
        if (!confirm('Slet ' + ids.length + ' billede(r) permanent?\nDette kan ikke fortrydes!')) return;
        $(this).prop('disabled', true);
        $('#pnp-status').text('Sletter ' + ids.length + ' billede(r)...');
        $.post(PNP.ajax, { action: 'pnp_bulk_delete', nonce: PNP.nonce, ids: ids })
            .done(function (res) {
                if (!res.success) { alert('Fejl: ' + res.data); return; }
                $.each(res.data.deleted, function (_, id) {
                    $('.pnp-card[data-id="' + id + '"]')
                        .animate({ opacity: 0, height: 0, marginBottom: 0 }, 250, function () { $(this).remove(); });
                });
                $('#pnp-status').text(res.data.message);
                $('#pnp-select-all').prop('checked', false);
                updateCount();
            })
            .fail(function () { alert('Netvaerksfejl.'); })
            .always(function () { $('#pnp-bulk-delete').prop('disabled', false); });
    });

    /* Luk overlay ved klik udenfor (kun hvis scan ikke koerer) */
    $('#pnp-scan-overlay').on('click', function (e) {
        if (!state.running && e.target === this) $(this).hide();
    });

})(jQuery);
