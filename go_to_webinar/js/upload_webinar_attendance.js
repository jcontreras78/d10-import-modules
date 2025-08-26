(function ($, Drupal) {
  Drupal.behaviors.goToWebinarUpload = {
    attach: function (context, settings) {
      $('#webinar-upload-form', context).once('goToWebinarUpload').each(function () {
        const $form = $(this);

        $form.on('submit', function (e) {
          e.preventDefault();

          const formData = new FormData(this);
          const $submitButton = $form.find('button[type="submit"]');

          $submitButton.prop('disabled', true).text('Uploading...');

          $.ajax({
            url: Drupal.url('go-to-webinar/upload-handler'), // define this route if needed
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function (response) {
              if (response.status === 'success') {
                Drupal.notify && Drupal.notify('Upload successful!');
              } else {
                alert('Upload failed: ' + (response.message || 'Unknown error'));
              }
            },
            error: function (xhr) {
              alert('AJAX error: ' + xhr.statusText);
            },
            complete: function () {
              $submitButton.prop('disabled', false).text('Upload');
            }
          });
        });
      });
    }
  };
})(jQuery, Drupal);