(function ($) {
  "use strict";

  function renderDetails(items) {
    return items
      .map(function (item) {
        return (
          '<div class="cf7dbm-detail-row">' +
            '<strong class="cf7dbm-detail-label">' + item.label + "</strong>" +
            '<span class="cf7dbm-detail-value">' + item.value + "</span>" +
          "</div>"
        );
      })
      .join("");
  }

  $(function () {
    var $modal = $(".cf7dbm-modal");
    var $modalBody = $modal.find(".cf7dbm-modal-body");
    var $bulkAction = $(".cf7dbm-bulk-action");
    var activeRequest = null;

    /* =========================
       VIEW ENTRY MODAL
    ========================== */
    $(document).on("click", ".cf7dbm-view-entry", function () {
      var $button = $(this);
      var formId = $button.data("formId");
      var entryId = $button.data("entryId");

      if (!formId || !entryId) return;

      if (activeRequest) activeRequest.abort();

      $button.prop("disabled", true).addClass("is-busy");
      $modalBody.html(
        '<p class="cf7dbm-loading-text">' + cf7dbmAdmin.loadingText + "</p>"
      );
      $modal.removeAttr("hidden");

      activeRequest = $.post(cf7dbmAdmin.ajaxUrl, {
        action: "cf7dbm_get_entry_details",
        nonce: cf7dbmAdmin.detailsNonce,
        form_id: formId,
        entry_id: entryId,
      })
        .done(function (response) {
          if (!response || !response.success || !response.data) {
            $modalBody.html(
              '<p class="cf7dbm-error-text">' + cf7dbmAdmin.errorText + "</p>"
            );
            return;
          }
          console.table(response.data.items);
          $modalBody.html(renderDetails(response.data.items));
        })
        .fail(function () {
          $modalBody.html(
            '<p class="cf7dbm-error-text">' + cf7dbmAdmin.errorText + "</p>"
          );
        })
        .always(function () {
          activeRequest = null;
          $button.prop("disabled", false).removeClass("is-busy");
        });
    });

    $(document).on("click", ".cf7dbm-modal-close, .cf7dbm-modal-backdrop", function () {
      if (activeRequest) activeRequest.abort();
      $modal.attr("hidden", "hidden");
      $modalBody.empty();
    });

    /* =========================
       SELECT ALL
    ========================== */
    $(document).on("change", ".cf7dbm-check-all", function () {
      var checked = $(this).is(":checked");
      $(this)
        .closest("table")
        .find('tbody input[type="checkbox"]')
        .prop("checked", checked);
    });

    /* =========================
       DELETE CONFIRM (ROW)
    ========================== */
    $(document).on("click", ".cf7dbm-delete-entry", function () {
      return confirm(cf7dbmAdmin.confirmEntry);
    });

    $(document).on("click", ".cf7dbm-delete-permanent", function () {
      return confirm("Delete permanently? This cannot be undone.");
    });

    /* =========================
       BULK ACTION CHANGE
    ========================== */
    $(document).on("change", ".cf7dbm-bulk-action", function () {
      if ($(this).val() === "update") {
        openBulkEditor();

        // reset dropdown to prevent accidental submit
        $(this).val("");
      }
    });

    /* =========================
       OPEN BULK EDIT PANEL
    ========================== */
    function openBulkEditor() {
      var selected = $('tbody input[type="checkbox"]:checked');

      if (!selected.length) {
        alert("Select entries first");
        return;
      }

      var itemsHtml = "";

      selected.each(function () {
        var row = $(this).closest("tr");
        var title = row.find("td:nth-child(3)").text();

        itemsHtml +=
          '<div class="ntdelbutton"><span>' + title + "</span></div>";
      });

      $(".cf7dbm-selected-items").html(itemsHtml);
      $(".cf7dbm-bulk-edit-row").show();

      $("html, body").animate(
        {
          scrollTop: $(".cf7dbm-bulk-edit-row").offset().top - 100,
        },
        200
      );
    }

    /* =========================
       BULK UPDATE (FIXED)
    ========================== */
    $(document).on("click", ".cf7dbm-bulk-update", function () {

      var $form = $('form input[name="action"][value="cf7dbm_bulk_action"]').closest('form');

      if (!$form.length) {
        alert("Bulk form not found");
        return;
      }

      var field = $(".cf7dbm-bulk-field").val();
      var value = $(".cf7dbm-bulk-value").val();

      if (!field) {
        alert("Select a field");
        return;
      }

      // 🔥 set values in existing form
      $form.find('select[name="bulk_action"]').val("update");
      $form.find('input[name="bulk_field"]').val(field);
      $form.find('input[name="bulk_value"]').val(value);

      $form.submit();
    });

    /* =========================
       BULK CANCEL
    ========================== */
    $(document).on("click", ".cf7dbm-bulk-cancel", function () {
      $(".cf7dbm-bulk-edit-row").hide();
    });

    /* =========================
       BULK FORM SUBMIT CONFIRM
    ========================== */
    $(document).on("submit", "form", function () {

      if (
        $(this).find('input[name="action"][value="cf7dbm_bulk_action"]').length === 0
      ) {
        return true;
      }

      var action = $(".cf7dbm-bulk-action").val();

      if (action === "delete") {
        return confirm(cf7dbmAdmin.confirmDelete);
      }

      if (action === "delete_permanently") {
        return confirm("Delete permanently? This cannot be undone.");
      }

      return true;
    });

    /* =========================
         SEARCH ON HIT ENTER
    ========================== */
    $(document).on("keypress", ".current-page", function (e) {
      if (e.which === 13) {
        e.preventDefault();
        var page = parseInt($(this).val(), 10);
        if (!page || page < 1) return;
        var url = new URL(window.location.href);
        url.searchParams.set("paged", page);
        window.location.href = url.toString();
      }
    });

    /* =========================
     FILE UPLOAD & FILE PREVIEW
    ========================== */
    $(document).on("click", ".cf7dbm-media-upload", function (e) {
      e.preventDefault();
      var button = $(this);
      var container = button.closest(".cf7dbm-media-field");
      var input = container.find(".cf7dbm-media-input");
      var preview = container.find(".cf7dbm-file-preview");
      var frame = wp.media({
        title: "Select File",
        button: { text: "Use this file" },
        multiple: true,
      });
      frame.on("select", function () {
        var attachments = frame.state().get("selection").toJSON();
        var urls = [];
        var previewHtml = "";
        attachments.forEach(function (file) {
          urls.push(file.url);
          var thumb = "";
          if (file.type === "image") {
            thumb = file.url;
          } else if (file.subtype === "pdf") {
            thumb = "http://localhost/mahasutechverse/wp-content/uploads/2026/04/pdf-file.png";
          } else if (file.type === "video") {
            thumb = "http://localhost/mahasutechverse/wp-content/uploads/2026/04/video-camera.png";
          } else if (file.type === "audio") {
            thumb = "http://localhost/mahasutechverse/wp-content/uploads/2026/04/mic.png";
          } else {
            thumb = "http://localhost/mahasutechverse/wp-content/uploads/2026/04/google-docs.png";
          }
          previewHtml += `<div class="cf7dbm-file-item"><img src="${thumb}" /><br/><a href="${file.url}" target="_blank">${file.filename}</a><br/><br/></div>`;
        });
        input.val(urls.join(", "));
        preview.html(previewHtml);
      });
      frame.open();
    });

  });
})(jQuery);