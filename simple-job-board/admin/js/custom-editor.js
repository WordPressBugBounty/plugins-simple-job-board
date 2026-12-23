document.addEventListener("DOMContentLoaded", () => {
    // Check if block editor exists before running the script
    if (
        typeof wp === "undefined" ||
        !wp.data ||
        typeof wp.data.select !== "function" ||
        (!wp.data.select("core/editor") && !wp.data.select("core/edit-post"))
    ) {
        return;
    }

    let previousTab = ""; // Store the last active tab
    let wasInserterOpen = false; // Track if inserter was previously open
    const reinitTimers = {};

    // Collect only meta-box wp_editor instances (never Gutenberg's own Classic blocks).
    function getMetaboxEditorIDs() {
        const editors = document.querySelectorAll(
            ".edit-post-meta-boxes-area .wp-editor-container, .editor-meta-boxes-area .wp-editor-container, #poststuff .wp-editor-container"
        );
        const ids = [];

        editors.forEach((editor) => {
            if (editor.closest && editor.closest(".block-editor-block-list__layout")) {
                return;
            }
            const textarea = editor.querySelector("textarea");
            if (textarea && textarea.id && ids.indexOf(textarea.id) === -1) {
                ids.push(textarea.id);
            }
        });

        return ids;
    }

    function getIsInserterOpened() {
        const editorStore = wp.data.select("core/editor");
        if (editorStore && typeof editorStore.isInserterOpened === "function") {
            return Boolean(editorStore.isInserterOpened());
        }

        const editPostStore = wp.data.select("core/edit-post");
        if (editPostStore && typeof editPostStore.isInserterOpened === "function") {
            return Boolean(editPostStore.isInserterOpened());
        }

        return false;
    }

    function removeWpEditor(editorID) {
        if (!editorID) return;

        if (typeof tinyMCE !== "undefined" && tinyMCE && typeof tinyMCE.get === "function" && tinyMCE.get(editorID)) {
            tinyMCE.remove(tinyMCE.get(editorID));
        }

        if (typeof QTags !== "undefined" && QTags && QTags.instances && QTags.instances[editorID]) {
            delete QTags.instances[editorID];
        }

        if (typeof wp.editor !== "undefined" && typeof wp.editor.remove === "function") {
            wp.editor.remove(editorID);
        }

        if (typeof jQuery !== "undefined") {
            jQuery("#" + editorID + "-wrap").remove();
            jQuery("#" + editorID).show();
        }
    }

    function reinitializeWpEditor(editorID) {
        if (!editorID || typeof wp.editor === "undefined" || typeof wp.editor.initialize !== "function") {
            return;
        }

        if (reinitTimers[editorID]) {
            clearTimeout(reinitTimers[editorID]);
        }

        reinitTimers[editorID] = setTimeout(() => {
            delete reinitTimers[editorID];
            removeWpEditor(editorID);

            wp.editor.initialize(editorID, {
                tinymce: {
                    wpautop: true,
                    toolbar1: "formatselect | bold italic underline | bullist numlist blockquote | alignleft aligncenter alignright | link unlink | wp_more | spellchecker | fullscreen | wp_adv",
                    toolbar2: "strikethrough forecolor backcolor | pastetext removeformat | charmap | undo redo",
                    plugins: "wordpress, fullscreen, link, lists, textcolor, wpautoresize, wpeditimage, wpemoji, wpgallery, wplink, wpview",
                    menubar: false,
                    setup: function (editor) {
                        editor.on("change", function () {
                            if (typeof tinymce !== "undefined" && tinymce && typeof tinymce.triggerSave === "function") {
                                tinymce.triggerSave();
                            } else if (typeof tinyMCE !== "undefined" && tinyMCE && typeof tinyMCE.triggerSave === "function") {
                                tinyMCE.triggerSave();
                            }
                        });
                    },
                },
                quicktags: true,
                mediaButtons: true,
            });
        }, 500);
    }

    function checkInserterState() {
        const editorIDs = getMetaboxEditorIDs();
        if (editorIDs.length === 0) {
            return;
        }

        const isInserterOpened = getIsInserterOpened();
        const activeTabEl = document.querySelector('.block-editor-tabbed-sidebar__tab[aria-selected="true"]');
        const activeTab = activeTabEl && activeTabEl.textContent ? activeTabEl.textContent.trim() : "";

        if (!isInserterOpened && wasInserterOpen) {
            editorIDs.forEach(reinitializeWpEditor);
        }

        if (
            isInserterOpened &&
            (activeTab === "Patterns" ||
                activeTab === "Media" ||
                (activeTab === "Blocks" && (previousTab === "Patterns" || previousTab === "Media"))) &&
            activeTab !== previousTab
        ) {
            editorIDs.forEach(reinitializeWpEditor);
        }

        previousTab = activeTab;
        wasInserterOpen = isInserterOpened;
    }

    function initMetaboxEditors() {
        const editorIDs = getMetaboxEditorIDs();
        if (editorIDs.length === 0) {
            return;
        }

        wasInserterOpen = getIsInserterOpened();
        document.addEventListener("click", checkInserterState);

        let attempts = 0;
        const maxAttempts = 25;

        function waitForTinyMCE(callback) {
            if (
                typeof wp.editor !== "undefined" &&
                typeof tinyMCE !== "undefined" &&
                tinyMCE &&
                typeof tinyMCE.get === "function" &&
                editorIDs.some((id) => tinyMCE.get(id))
            ) {
                callback();
            } else if (attempts < maxAttempts) {
                attempts++;
                setTimeout(() => waitForTinyMCE(callback), 400);
            }
        }

        waitForTinyMCE(() => {
            editorIDs.forEach(reinitializeWpEditor);
        });
    }

    if (typeof wp.domReady === "function") {
        wp.domReady(initMetaboxEditors);
    } else {
        initMetaboxEditors();
    }
});
