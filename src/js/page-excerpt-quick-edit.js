/* Pages list: fill the quick edit excerpt field from the row's excerpt column. */
jQuery(document).ready(function ($) {
    var wpInlineEdit = inlineEditPost.edit;

    inlineEditPost.edit = function (id) {
        wpInlineEdit.apply(this, arguments);

        var postId = 0;
        if (typeof id === 'object') {
            postId = parseInt(this.getId(id), 10);
        }

        if (postId > 0) {
            var $row = $('#post-' + postId);
            // attr(), not data(): data() turns "false", "123" or "[...]" into other types.
            var excerpt = $('#excerpt-' + postId, $row).attr('data-excerpt') || '';
            $('textarea[name="excerpt"]', '.inline-edit-row').val(excerpt).trigger('change');
        }
    };
});
