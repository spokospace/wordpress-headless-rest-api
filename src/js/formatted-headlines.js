document.addEventListener('DOMContentLoaded', function () {
    const headlineTextarea = document.getElementById('formatted_headline');
    const preview = document.getElementById('formatted_headline_preview');
    const insertTitleButton = document.getElementById('insert-title');

    // The tags the server keeps when it saves the headline (FormattedHeadlines::ALLOWED_HTML).
    const ALLOWED_TAGS = ['B', 'STRONG', 'BR', 'SPAN', 'SUB', 'SUP', 'SMALL', 'EM', 'I', 'MARK', 'NOBR'];

    // Copies of a node's children with only the allowed tags and their class; other tags leave their text.
    function copyAllowed(node) {
        return Array.from(node.childNodes).flatMap(function (child) {
            if (child.nodeType === Node.TEXT_NODE) {
                return [document.createTextNode(child.data)];
            }
            if (child.nodeType !== Node.ELEMENT_NODE) {
                return [];
            }
            const children = copyAllowed(child);
            if (!ALLOWED_TAGS.includes(child.tagName)) {
                return children;
            }
            const copy = document.createElement(child.tagName);
            if (child.className) {
                copy.className = child.className;
            }
            copy.append(...children);
            return [copy];
        });
    }

    // Shows the headline with only the tags that are kept when it is saved. DOMParser's document is inert:
    // nothing in it loads or runs.
    function renderPreview(html) {
        if (preview) {
            preview.replaceChildren(...copyAllowed(new DOMParser().parseFromString(html, 'text/html').body));
        }
    }

    // Function to wrap the selected text with HTML tags
    function wrapSelection(tag) {
        const selectedText = headlineTextarea.value.substring(headlineTextarea.selectionStart, headlineTextarea.selectionEnd);
        const before = headlineTextarea.value.substring(0, headlineTextarea.selectionStart);
        const after = headlineTextarea.value.substring(headlineTextarea.selectionEnd);

        // If text is selected, wrap it with the HTML tag
        let newText = '';
        if (selectedText) {
            newText = before + `<${tag}>` + selectedText + `</${tag}>` + after;
        } else {
            // If no text is selected, insert the tag at the cursor position
            newText = before + `<${tag}></${tag}>` + after;
        }

        // Set the new value to the textarea
        headlineTextarea.value = newText;

        // Adjust cursor position after inserting the tag
        const cursorPos = before.length + `<${tag}>`.length + selectedText.length;
        headlineTextarea.setSelectionRange(cursorPos, cursorPos);

        renderPreview(headlineTextarea.value);
    }

    // Button for inserting <b> tag
    const addBoldButton = document.getElementById('add-bold');
    if (addBoldButton) {
        addBoldButton.addEventListener('click', function () {
            wrapSelection('b');
        });
    }

    // Button for inserting <small> tag
    const addSmallButton = document.getElementById('add-small');
    if (addSmallButton) {
        addSmallButton.addEventListener('click', function () {
            wrapSelection('small');
        });
    }

    // Update the preview in real time as the user types
    if (headlineTextarea) {
        headlineTextarea.addEventListener('input', function () {
            renderPreview(headlineTextarea.value);
        });
    }

    function getPostTitle() {
        if (typeof wp !== 'undefined' && wp.data) {
            return wp.data.select("core/editor").getEditedPostAttribute("title") || '';
        }
        return '';
    }


    if (insertTitleButton && headlineTextarea) {
        insertTitleButton.addEventListener('click', function () {
            const postTitle = getPostTitle();
            if (postTitle) {
                headlineTextarea.value = postTitle;
                renderPreview(postTitle);
            }
        });
    }
});
