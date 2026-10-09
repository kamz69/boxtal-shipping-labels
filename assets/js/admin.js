jQuery(function ($) {
    'use strict';

    var $doc = $(document);

    function getOrderId() {
        var $box = $('#bsl-metabox');
        return $box.length ? $box.data('order') : 0;
    }

    function msg(text, type) {
        $('#bsl-status').html('<div class="bsl-msg ' + type + '">' + text + '</div>');
    }

    // ── Generate label (reship only — forward/return have inline handlers) ──
    $doc.on('click', '.bsl-generate', function (e) {
        e.preventDefault();
        var $btn = $(this);
        var type = $btn.data('type');
        var orderId = getOrderId();
        if (!orderId) return;
        if (type === 'reship' && !confirm('Réexpédier un colis ?\n\nL\'ancienne expédition sera archivée. Le suivi existant sera conservé.')) return;
        if (type === 'reship-multi' && !confirm('Réexpédier en plusieurs colis ?\n\nL\'ancienne expédition sera archivée. Le suivi existant sera supprimé.')) return;

        $btn.prop('disabled', true).data('orig', $btn.html()).html('⏳…');
        $('#bsl-status').empty();

        $.post(bsl.ajax, { action: 'bsl_generate_label', nonce: bsl.nonce, order_id: orderId, type: type })
        .done(function (resp) {
            if (resp.success) {
                msg(resp.data.message, 'info');
                setTimeout(function () { location.reload(); }, 800);
            } else {
                msg(resp.data || 'Erreur', 'error');
                $btn.prop('disabled', false).html($btn.data('orig'));
            }
        })
        .fail(function () {
            msg('Erreur réseau.', 'error');
            $btn.prop('disabled', false).html($btn.data('orig'));
        });
    });

    // ── Print label: load PDF in hidden iframe and trigger print dialog ──
    $doc.on('click', '.bsl-print-label', function (e) {
        e.preventDefault();
        var url = $(this).data('url');
        if (!url) return;
        var proxyUrl = bsl.ajax + '?action=bsl_proxy_pdf&nonce=' + bsl.nonce + '&url=' + encodeURIComponent(url);
        var orderId = getOrderId();

        // Mark as printed immediately
        if (orderId) {
            $.post(bsl.ajax, { action: 'bsl_mark_printed', nonce: bsl.nonce, order_id: orderId });
        }

        var iframe = document.getElementById('bsl-print-frame');
        if (!iframe) {
            iframe = document.createElement('iframe');
            iframe.id = 'bsl-print-frame';
            iframe.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:none;';
            document.body.appendChild(iframe);
        }
        iframe.src = proxyUrl;
        iframe.onload = function () {
            iframe.contentWindow.print();
        };
    });

});
