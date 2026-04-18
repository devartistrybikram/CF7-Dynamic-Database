(function ($) {
    'use strict';

    function renderDetails(items) {
        return items.map(function (item) {
            return '<div class="cf7dbm-detail-row"><span class="cf7dbm-detail-label">' +
                item.label +
                '</span><div class="cf7dbm-detail-value">' +
                item.value +
                '</div></div>';
        }).join('');
    }

    $(function () {
        var $modal = $('.cf7dbm-modal');
        var $modalBody = $modal.find('.cf7dbm-modal-body');
        var $bulkAction = $('.cf7dbm-bulk-action');
        var $bulkBar = $('.cf7dbm-bulk-bar');
        var activeRequest = null;

        $(document).on('click', '.cf7dbm-view-entry', function () {
            var $button = $(this);
            var formId = $button.data('formId');
            var entryId = $button.data('entryId');

            if (!formId || !entryId) {
                return;
            }

            if (activeRequest) {
                activeRequest.abort();
            }

            $button.prop('disabled', true).addClass('is-busy');
            $modalBody.html('<p class="cf7dbm-loading-text">' + cf7dbmAdmin.loadingText + '</p>');
            $modal.removeAttr('hidden');

            activeRequest = $.post(cf7dbmAdmin.ajaxUrl, {
                action: 'cf7dbm_get_entry_details',
                nonce: cf7dbmAdmin.detailsNonce,
                form_id: formId,
                entry_id: entryId
            }).done(function (response) {
                if (!response || !response.success || !response.data || !response.data.items) {
                    $modalBody.html('<p class="cf7dbm-error-text">' + cf7dbmAdmin.errorText + '</p>');
                    return;
                }

                $modalBody.html(renderDetails(response.data.items));
            }).fail(function () {
                $modalBody.html('<p class="cf7dbm-error-text">' + cf7dbmAdmin.errorText + '</p>');
            }).always(function () {
                activeRequest = null;
                $button.prop('disabled', false).removeClass('is-busy');
            });
        });

        $(document).on('click', '.cf7dbm-modal-close, .cf7dbm-modal-backdrop', function () {
            if (activeRequest) {
                activeRequest.abort();
                activeRequest = null;
            }

            $modal.attr('hidden', 'hidden');
            $modalBody.empty();
        });

        $(document).on('change', '.cf7dbm-check-all', function () {
            var checked = $(this).is(':checked');
            $(this).closest('table').find('tbody input[type="checkbox"]').prop('checked', checked);
        });

        $(document).on('click', '.cf7dbm-delete-entry', function () {
            return window.confirm(cf7dbmAdmin.confirmEntry);
        });

        $bulkAction.on('change', function () {
            if ($(this).val() === 'update') {
                $bulkBar.addClass('is-update');
                return;
            }

            $bulkBar.removeClass('is-update');
        });

        $(document).on('submit', 'form', function () {
            if ($(this).find('input[name="action"][value="cf7dbm_bulk_action"]').length === 0) {
                return true;
            }

            if ($bulkAction.val() === 'delete') {
                return window.confirm(cf7dbmAdmin.confirmDelete);
            }

            return true;
        });
    });
}(jQuery));
