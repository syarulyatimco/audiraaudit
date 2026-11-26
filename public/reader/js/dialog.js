/*
 * Audira Reader — last page of the sign-in dialog. Tells the task pane to check for its token right
 * away (best effort). The pane also polls, so this is not required for sign-in to complete — e.g.
 * when the user approved in a normal browser tab or the dialog lost its link to Excel after login.
 */
(function () {
    'use strict';
    var result = document.body.getAttribute('data-result') || 'denied';
    function notify() {
        try {
            if (typeof Office !== 'undefined' && Office.context && Office.context.ui && Office.context.ui.messageParent) {
                Office.context.ui.messageParent(result);
            }
        } catch (e) { /* not inside an Office dialog */ }
    }
    if (typeof Office !== 'undefined' && Office.onReady) {
        Office.onReady(notify);
    }
})();
