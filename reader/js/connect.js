// Demo sign-in dialog: remembers the chosen person and tells the task pane (best effort).
(function () {
    'use strict';
    function choose(role) {
        try { localStorage.setItem('audira.demo.role', role); } catch (e) { /* storage blocked: message below still works */ }
        var send = function () {
            try {
                if (Office.context && Office.context.ui && Office.context.ui.messageParent) {
                    Office.context.ui.messageParent(JSON.stringify({ role: role }));
                }
            } catch (e) { /* opened in a normal browser tab */ }
        };
        if (typeof Office !== 'undefined' && Office.onReady) Office.onReady().then(send, function () {});
        document.getElementById('roles').hidden = true;
        document.getElementById('done').hidden = false;
    }
    document.getElementById('roles').addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-role]');
        if (b) choose(b.getAttribute('data-role'));
    });
    if (typeof Office !== 'undefined' && Office.onReady) Office.onReady(function () {});
})();
