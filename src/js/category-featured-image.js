/* Media picker for the category featured image (add and edit category screens). */
jQuery(document).ready(function ($) {
    var labels = window.spokoCategoryFeaturedImage || {};
    var frame;
    var $imageInput = $('#category-featured-image');
    var $imagePreview = $('#category-featured-image-preview');
    var $uploadButton = $('#category-featured-image-upload');
    var $removeButton = $('#category-featured-image-remove');

    $uploadButton.on('click', function (e) {
        e.preventDefault();

        if (frame) {
            frame.open();
            return;
        }

        frame = wp.media({
            title: labels.title,
            button: {
                text: labels.button
            },
            multiple: false
        });

        frame.on('select', function () {
            var attachment = frame.state().get('selection').first().toJSON();
            var thumbnailUrl = attachment.sizes && attachment.sizes.thumbnail
                ? attachment.sizes.thumbnail.url
                : attachment.url;

            $imageInput.val(attachment.id);
            $imagePreview.attr('src', thumbnailUrl).show();
            $removeButton.show();
        });

        frame.open();
    });

    $removeButton.on('click', function (e) {
        e.preventDefault();
        $imageInput.val('');
        $imagePreview.attr('src', '').hide();
        $removeButton.hide();
    });
});
