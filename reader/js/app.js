/*
 * Audira Reader — Excel task pane (Phase 14, ADR-052..054).
 *
 * Talks only to this AUDIRA deployment's /api/reader with a bearer token obtained through the
 * pairing flow. Every rule (permissions, locks, sign-off segregation, scan gate) is enforced by the
 * server; this file only decides what to show. All dynamic text goes through esc().
 */
(function () {
    'use strict';

    const L = window.AudiraReaderLib;
    const esc = L.escapeHtml;
    const TOKEN_KEY = 'audira.reader.token';
    const API = window.location.origin + '/api/reader';

    const state = {
        token: null,
        user: null,
        view: 'loading',
        engagements: [],
        engagement: null,     // GET /engagements/{id} payload
        paper: null,          // GET /working-papers/{id} payload
        stamp: null,          // AUDIRA custom properties of the workbook in this window
        current: null,        // GET /documents/{id} for the stamped workbook
        pairing: null,
        message: null,        // {type: 'ok'|'error'|'info', text}
        busy: false,
        query: '',
        returning: false,     // return-to-preparer form open
        confirmSave: null,    // {keep} while the in-pane save confirmation is shown
        focus: null,          // 'note' | 'coach' | 'return' — field to focus after the next render
        ribbonPaper: null,    // the working paper the AUDIRA-tab buttons act on
    };

    const app = () => document.getElementById('app');

    // ---- Storage -----------------------------------------------------------------------------
    function loadToken() {
        try { return window.localStorage.getItem(TOKEN_KEY); } catch (e) { return null; }
    }
    function saveToken(t) {
        try { t ? window.localStorage.setItem(TOKEN_KEY, t) : window.localStorage.removeItem(TOKEN_KEY); } catch (e) { /* storage unavailable: token lives in memory */ }
        state.token = t;
    }

    // ---- API -----------------------------------------------------------------------------------
    async function api(method, path, body, opts) {
        opts = opts || {};
        const headers = { Accept: 'application/json' };
        if (state.token) headers.Authorization = 'Bearer ' + state.token;
        let payload;
        if (body instanceof FormData) {
            payload = body;
        } else if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
            payload = JSON.stringify(body);
        }
        let res;
        try {
            res = await fetch(API + path, { method, headers, body: payload, credentials: 'omit', cache: 'no-store' });
        } catch (e) {
            throw { status: 0, body: {} };
        }
        if (opts.binary && res.ok) return { buffer: await res.arrayBuffer(), headers: res.headers };
        let data = {};
        try { data = await res.json(); } catch (e) { data = {}; }
        if (!res.ok) {
            if (res.status === 401 && state.token && !opts.noLogout) {
                saveToken(null);
                state.user = null;
                state.view = 'signin';
                flash('error', L.describeError(401, data));
                render();
            }
            throw { status: res.status, body: data };
        }
        return data;
    }

    function failed(err) {
        flash('error', L.describeError(err && err.status !== undefined ? err.status : 0, err && err.body));
    }

    function flash(type, text) {
        state.message = text ? { type, text } : null;
        render();
    }

    async function withBusy(fn) {
        if (state.busy) return;
        state.busy = true;
        render();
        try { await fn(); } catch (e) { failed(e); } finally { state.busy = false; render(); }
    }

    // ---- Office helpers ----------------------------------------------------------------------
    function hasExcel() {
        return typeof Office !== 'undefined' && Office.context && Office.context.requirements && Office.context.requirements.isSetSupported('ExcelApi', '1.8');
    }

    async function readStamp() {
        if (!hasExcel()) return null;
        try {
            return await Excel.run(async (ctx) => {
                const items = ctx.workbook.properties.custom;
                items.load('items/key,items/value');
                await ctx.sync();
                const out = {};
                for (const p of items.items) if (/^Audira/.test(p.key)) out[p.key] = String(p.value);
                return out.AudiraDocument && out.AudiraHost === window.location.origin ? out : null;
            });
        } catch (e) {
            return null;
        }
    }

    async function writeStamp(values) {
        if (!hasExcel()) return;
        await Excel.run(async (ctx) => {
            const custom = ctx.workbook.properties.custom;
            for (const [k, v] of Object.entries(values)) custom.add(k, String(v));
            await ctx.sync();
        });
        state.stamp = Object.assign({}, state.stamp || {}, values);
    }

    /** The workbook in this window as .xlsx bytes (includes unsaved edits). */
    function currentFileBytes() {
        return new Promise((resolve, reject) => {
            Office.context.document.getFileAsync(Office.FileType.Compressed, { sliceSize: 4 * 1024 * 1024 }, (result) => {
                if (result.status !== Office.AsyncResultStatus.Succeeded) return reject({ status: 0, body: { message: 'Excel could not read this workbook: ' + result.error.message } });
                const file = result.value;
                const slices = [];
                const next = (i) => {
                    if (i >= file.sliceCount) {
                        file.closeAsync();
                        return resolve(L.joinSlices(slices));
                    }
                    file.getSliceAsync(i, (r) => {
                        if (r.status !== Office.AsyncResultStatus.Succeeded) {
                            file.closeAsync();
                            return reject({ status: 0, body: { message: 'Excel could not read this workbook: ' + r.error.message } });
                        }
                        slices.push(r.value.data);
                        next(i + 1);
                    });
                };
                next(0);
            });
        });
    }

    async function openInExcel(buffer) {
        if (!hasExcel()) throw { status: 0, body: { message: 'Opening workbooks needs Excel 2019, Microsoft 365 or Excel on the web.' } };
        await Excel.createWorkbook(L.bytesToBase64(new Uint8Array(buffer)));
    }

    // ---- Sign-in (pairing) ---------------------------------------------------------------------
    async function startSignIn() {
        await withBusy(async () => {
            const verifier = L.createVerifier();
            const challenge = await L.challengeFor(verifier);
            const label = 'Excel' + (typeof Office !== 'undefined' && Office.context && Office.context.platform ? ' (' + Office.context.platform + ')' : '');
            const p = await api('POST', '/pairings', { code_challenge: challenge, device_label: label });
            state.pairing = Object.assign(p, { verifier, polling: true });
            state.view = 'pairing';
            flash(null);
            openApprovalDialog();
            schedulePoll();
        });
    }

    function openApprovalDialog() {
        const url = state.pairing && state.pairing.approve_url;
        if (!url) return;
        if (typeof Office !== 'undefined' && Office.context && Office.context.ui && Office.context.ui.displayDialogAsync) {
            Office.context.ui.displayDialogAsync(url, { height: 70, width: 35, promptBeforeOpen: false }, (res) => {
                if (res.status !== Office.AsyncResultStatus.Succeeded) {
                    window.open(url, '_blank', 'noopener');
                    return;
                }
                const dialog = res.value;
                state.pairing.dialog = dialog;
                dialog.addEventHandler(Office.EventType.DialogMessageReceived, () => { pollOnce(); });
                dialog.addEventHandler(Office.EventType.DialogEventReceived, () => { state.pairing && (state.pairing.dialog = null); });
            });
        } else {
            window.open(url, '_blank', 'noopener');
        }
    }

    let pollTimer = null;
    function schedulePoll() {
        clearTimeout(pollTimer);
        if (!state.pairing || !state.pairing.polling) return;
        pollTimer = setTimeout(pollOnce, (state.pairing.interval || 3) * 1000);
    }

    async function pollOnce() {
        const p = state.pairing;
        if (!p || !p.polling) return;
        try {
            const res = await api('POST', '/token', { pairing: p.pairing, code_verifier: p.verifier }, { noLogout: true });
            p.polling = false;
            if (p.dialog) { try { p.dialog.close(); } catch (e) { /* already closed */ } }
            saveToken(res.token);
            state.user = res.user;
            state.pairing = null;
            state.view = 'loading'; // the pairing screen needs state.pairing, which is gone now
            flash('ok', 'Signed in as ' + res.user.name + '.');
            await home();
        } catch (err) {
            const code = err && err.body && err.body.error;
            if (code === 'authorization_pending' || err.status === 429 || err.status === 0) return schedulePoll();
            p.polling = false;
            state.pairing = null;
            state.view = 'signin';
            flash('error', code === 'access_denied' ? 'The sign-in was declined in the browser.' : code === 'expired_token' ? 'The sign-in code expired. Start again.' : L.describeError(err.status, err.body));
        }
    }

    function cancelSignIn() {
        if (state.pairing) {
            state.pairing.polling = false;
            if (state.pairing.dialog) { try { state.pairing.dialog.close(); } catch (e) { /* ignore */ } }
        }
        state.pairing = null;
        state.view = 'signin';
        flash(null);
    }

    async function signOut() {
        await withBusy(async () => {
            try { await api('DELETE', '/token', undefined, { noLogout: true }); } catch (e) { /* token may already be invalid */ }
            saveToken(null);
            state.user = null;
            state.view = 'signin';
            flash('info', 'Signed out of AUDIRA.');
        });
    }

    // ---- Navigation ----------------------------------------------------------------------------
    async function home() {
        if (state.stamp) {
            await loadCurrent();
            state.view = 'current';
            const linked = state.current.linked_papers || [];
            if (linked.length === 1) {
                try {
                    state.ribbonPaper = await api('GET', '/engagements/' + encodeURIComponent(state.stamp.AudiraEngagement) + '/working-papers/' + encodeURIComponent(linked[0].id));
                } catch (e) { state.ribbonPaper = null; }
            }
        } else {
            await loadEngagements();
            state.view = 'engagements';
        }
        render();
    }

    async function loadEngagements() {
        const q = state.query ? '?q=' + encodeURIComponent(state.query) : '';
        state.engagements = (await api('GET', '/engagements' + q)).engagements;
    }

    async function showEngagement(id) {
        await withBusy(async () => {
            state.engagement = await api('GET', '/engagements/' + encodeURIComponent(id));
            state.view = 'engagement';
            state.message = null;
        });
    }

    async function showPaper(id) {
        await withBusy(async () => {
            const e = state.engagement.engagement.id;
            state.paper = await api('GET', '/engagements/' + e + '/working-papers/' + encodeURIComponent(id));
            state.returning = false;
            state.view = 'paper';
            state.message = null;
        });
    }

    async function loadCurrent() {
        state.current = await api('GET', '/engagements/' + encodeURIComponent(state.stamp.AudiraEngagement) + '/documents/' + encodeURIComponent(state.stamp.AudiraDocument));
    }

    // ---- Workbook actions ----------------------------------------------------------------------
    function docPath(engagementId, docId) {
        return '/engagements/' + encodeURIComponent(engagementId) + '/documents/' + encodeURIComponent(docId);
    }

    async function openWorkbook(engagementId, docId, edit) {
        await withBusy(async () => {
            if (edit) await api('POST', docPath(engagementId, docId) + '/checkout');
            const file = await api('GET', docPath(engagementId, docId) + '/workbook?mode=' + (edit ? 'edit' : 'read'), undefined, { binary: true });
            await openInExcel(file.buffer);
            state.message = { type: 'ok', text: edit
                ? 'Opened in a new Excel window and checked out to you. When you finish, open Audira Reader in that window and choose “Save to AUDIRA”.'
                : 'Opened a read-only copy in a new Excel window. Changes to it are not saved to AUDIRA.' };
            if (state.view === 'engagement') state.engagement = await api('GET', '/engagements/' + encodeURIComponent(engagementId));
        });
    }

    async function checkoutCurrent() {
        await withBusy(async () => {
            await api('POST', docPath(state.stamp.AudiraEngagement, state.stamp.AudiraDocument) + '/checkout');
            await loadCurrent();
            state.message = { type: 'ok', text: 'Checked out to you. Others can open it read-only until you save or release it.' };
        });
    }

    async function releaseCurrent() {
        await withBusy(async () => {
            await api('DELETE', docPath(state.stamp.AudiraEngagement, state.stamp.AudiraDocument) + '/checkout');
            await loadCurrent();
            state.message = { type: 'info', text: 'Edit lock released. Your changes in this window were not uploaded.' };
        });
    }

    /** Ask first (inside the pane — Office add-ins cannot use window.confirm) when sign-offs would be lost. */
    function requestSave(keepCheckedOut) {
        const lines = L.invalidationLines(state.current.linked_papers);
        if (lines.length) {
            state.confirmSave = { keep: keepCheckedOut, lines };
            state.view = 'current';
            return render();
        }
        return saveCurrent(keepCheckedOut);
    }

    async function saveCurrent(keepCheckedOut) {
        state.confirmSave = null;
        await withBusy(async () => {
            const bytes = await currentFileBytes();
            const form = new FormData();
            const name = L.safeFileName(state.current.document.version ? state.current.document.version.file_name : state.stamp.AudiraTitle);
            form.append('file', new Blob([bytes], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), name);
            form.append('base_version', state.stamp.AudiraVersion);
            form.append('keep_checked_out', keepCheckedOut ? '1' : '0');
            const res = await api('POST', docPath(state.stamp.AudiraEngagement, state.stamp.AudiraDocument) + '/versions', form);
            await writeStamp({ AudiraVersion: res.version.id, AudiraVersionNo: res.version.number });
            await loadCurrent();
            const inv = res.invalidated_papers.length ? ' Sign-offs on ' + res.invalidated_papers.join(', ') + ' need to be redone.' : '';
            state.message = { type: 'ok', text: 'Saved to AUDIRA as version ' + res.version.number + '.' + inv + (keepCheckedOut ? ' Still checked out to you.' : '') };
        });
    }

    async function saveAsNew(form) {
        const engagementId = form.engagement.value;
        const title = form.title.value.trim();
        const paper = form.working_paper ? form.working_paper.value : '';
        if (!engagementId || !title) return flash('error', 'Choose an engagement and enter a title.');
        await withBusy(async () => {
            const bytes = await currentFileBytes();
            const data = new FormData();
            data.append('file', new Blob([bytes], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), L.safeFileName(title));
            data.append('title', title);
            if (paper) data.append('working_paper', paper);
            const res = await api('POST', '/engagements/' + encodeURIComponent(engagementId) + '/workbooks', data);
            await writeStamp({
                AudiraHost: window.location.origin, AudiraEngagement: engagementId, AudiraDocument: res.document.id,
                AudiraVersion: res.document.version.id, AudiraVersionNo: res.document.version.number, AudiraTitle: res.document.title,
            });
            await loadCurrent();
            state.view = 'current';
            state.message = { type: 'ok', text: 'Saved to AUDIRA as “' + res.document.title + '”. Check it out from here when you want to save further changes.' };
        });
    }

    async function paperAction(kind, extra) {
        const e = state.engagement.engagement.id;
        const wp = state.paper.working_paper.id;
        const base = '/engagements/' + e + '/working-papers/' + wp;
        await withBusy(async () => {
            if (kind === 'signoff') state.paper = await api('POST', base + '/signoff', { role: extra.role });
            if (kind === 'note') state.paper = await api('POST', base + '/notes', { body: extra.body });
            if (kind === 'respond') state.paper = await api('POST', base + '/notes/' + extra.note + '/respond', { response: extra.response });
            if (kind === 'clear') state.paper = await api('POST', base + '/notes/' + extra.note + '/clear');
            if (kind === 'return') state.paper = await api('POST', base + '/return', { reason: extra.reason });
            if (kind === 'coach') state.paper = await api('POST', base + '/coaching-notes', { body: extra.body, coachee: extra.coachee || null });
            if (kind === 'read') state.paper = await api('POST', base + '/coaching-notes/' + extra.note + '/read');
            if (kind === 'return') state.returning = false;
            state.ribbonPaper = state.paper;
            const signed = { preparer: 'Marked as prepared.', reviewer: 'Marked as reviewed.', final_reviewer: 'Final review signed off.' };
            state.message = { type: 'ok', text: kind === 'signoff' ? signed[extra.role] : {
                note: 'Review note raised.', respond: 'Response saved.', clear: 'Note cleared.',
                return: 'Returned to the preparer. Your reason was added as a review note.', coach: 'Coaching note added.', read: 'Marked as read.',
            }[kind] };
        });
    }

    // ---- Rendering -----------------------------------------------------------------------------
    const STATUS_BADGE = { draft: 'neutral', prepared: 'info', reviewed: 'teal', final_reviewed: 'success', open: 'warn', responded: 'info', cleared: 'success' };
    const badge = (status, label) => '<span class="badge badge-' + (STATUS_BADGE[status] || 'neutral') + '">' + esc(label || status) + '</span>';
    const btn = (action, label, cls, data) => '<button type="button" class="btn ' + (cls || 'btn-secondary') + '" data-action="' + action + '"' +
        Object.entries(data || {}).map(([k, v]) => ' data-' + k + '="' + esc(v) + '"').join('') + (state.busy ? ' disabled' : '') + '>' + esc(label) + '</button>';

    function header() {
        const back = ['engagement', 'paper', 'save_new'].includes(state.view) || (state.view === 'engagements' && state.stamp);
        return '<header class="bar">' +
            (back ? '<button type="button" class="bar-back" data-action="back" aria-label="Back">‹</button>' : '') +
            '<div class="brand"><span class="mark">A</span><span>AUDIRA <em>Reader</em></span></div>' +
            (state.user ? '<button type="button" class="bar-user" data-action="signout" title="Sign out">' + esc(state.user.name.split(' ')[0]) + ' · Sign out</button>' : '') +
            '</header>';
    }

    function messageBox() {
        if (!state.message) return '';
        return '<div class="msg msg-' + esc(state.message.type) + '" role="status">' + esc(state.message.text) + '</div>';
    }

    function viewSignIn() {
        return '<section class="pad center">' +
            '<h1>Work on AUDIRA papers in Excel</h1>' +
            '<p class="muted">Sign in with your AUDIRA account. You will approve the sign-in in a browser window, with two-factor authentication if your firm uses it.</p>' +
            btn('signin', 'Sign in to AUDIRA', 'btn-primary btn-block') + '</section>';
    }

    function viewPairing() {
        const p = state.pairing;
        return '<section class="pad center">' +
            '<h1>Approve the sign-in</h1>' +
            '<p class="muted">In the AUDIRA window, check that this code matches, then choose <strong>Approve</strong>.</p>' +
            '<div class="code" aria-label="Sign-in code">' + esc(p.user_code) + '</div>' +
            '<p class="muted small">Waiting for approval… The code expires at ' + esc(L.formatDateTime(p.expires_at)) + '.</p>' +
            '<div class="stack">' + btn('reopen', 'Open the sign-in window again') +
            '<a class="link small" href="' + esc(p.approve_url) + '" target="_blank" rel="noopener">Or open it in your browser</a>' +
            btn('cancel_signin', 'Cancel', 'btn-ghost') + '</div></section>';
    }

    function viewEngagements() {
        const rows = state.engagements.map((e) =>
            '<li><button type="button" class="row" data-action="engagement" data-id="' + esc(e.id) + '">' +
            '<span class="row-main"><strong>' + esc(e.client || e.name) + '</strong><span class="muted small">' + esc(e.code) + ' · FYE ' + esc(e.period_end || '—') + '</span></span>' +
            badge(e.locked ? 'cleared' : 'prepared', e.status_label) + '</button></li>').join('');
        return '<section class="pad">' +
            '<form class="search" data-form="search"><input type="search" name="q" value="' + esc(state.query) + '" placeholder="Search client or engagement" aria-label="Search engagements"><button class="btn btn-secondary" type="submit">Search</button></form>' +
            (state.stamp ? '' : '<div class="hint">This workbook is not in AUDIRA yet. ' + btn('save_new', 'Save it to AUDIRA', 'btn-link') + '</div>') +
            (rows ? '<ul class="list">' + rows + '</ul>' : '<p class="muted center">No engagements found.</p>') + '</section>';
    }

    function workbookRow(engagementId, d, perms) {
        const v = d.version;
        const lock = d.checkout ? '<span class="small ' + (d.checkout.mine ? 'ok' : 'warn') + '">' + (d.checkout.mine ? 'Checked out to you' : 'Being edited by ' + esc(d.checkout.holder)) + '</span>' : '';
        const unavailable = !v || !v.available;
        return '<div class="wb"><div class="wb-main"><span class="xl">X</span><span><strong>' + esc(d.title) + '</strong>' +
            '<span class="muted small">v' + esc(v ? v.number : '?') + ' · ' + esc(v ? v.size : '') + (unavailable ? ' · scan pending' : '') + '</span>' + lock + '</span></div>' +
            '<div class="wb-actions">' +
            (unavailable ? '' : btn('open', 'Open', 'btn-secondary btn-sm', { engagement: engagementId, doc: d.id })) +
            (!unavailable && perms.canEditWorkbooks && !(d.checkout && !d.checkout.mine) ? btn('edit', 'Edit', 'btn-primary btn-sm', { engagement: engagementId, doc: d.id }) : '') +
            '</div></div>';
    }

    function viewEngagement() {
        const data = state.engagement;
        const e = data.engagement;
        const perms = data.permissions;
        const groups = L.groupBySection(data.working_papers).map((g) =>
            '<h3 class="section">' + esc(g.label) + '</h3>' + g.papers.map((p) =>
                '<div class="paper"><button type="button" class="paper-head" data-action="paper" data-id="' + esc(p.id) + '">' +
                '<span class="ref">' + esc(p.reference) + '</span><span class="paper-title">' + esc(p.title) + '</span>' + badge(p.status, p.status_label) + '</button>' +
                (p.open_notes ? '<div class="small warn pad-x">' + p.open_notes + ' open review note' + (p.open_notes > 1 ? 's' : '') + '</div>' : '') +
                p.workbooks.map((d) => workbookRow(e.id, d, perms)).join('') + '</div>').join('')).join('');
        const others = data.other_workbooks.length
            ? '<h3 class="section">Other workbooks</h3><div class="paper">' + data.other_workbooks.map((d) => workbookRow(e.id, d, perms)).join('') + '</div>' : '';
        return '<section class="pad">' +
            '<div class="title-block"><h2>' + esc(e.client) + '</h2><p class="muted small">' + esc(e.code) + ' · ' + esc(e.name) + ' · FYE ' + esc(e.period_end || '—') + '</p>' +
            (e.locked ? '<div class="msg msg-info">This engagement is signed off. Workbooks open read-only.</div>' : '') + '</div>' +
            (groups || '<p class="muted">No working papers yet.</p>') + others + '</section>';
    }

    function viewPaper() {
        const wp = state.paper.working_paper;
        const perms = state.paper.permissions;
        const acts = L.signoffActions(wp, perms);
        const ladder = L.signoffLadder(wp.signoffs).map((l, i) =>
            '<li class="level' + (l.by ? ' done' : '') + '"><span class="step">' + (i + 1) + '</span><span class="level-main"><span class="small muted">' + esc(l.label) + '</span>' +
            (l.by ? '<strong>' + esc(l.by) + '</strong><span class="small muted">' + esc(L.formatDateTime(l.at)) + '</span>' : '<span class="muted">Not yet</span>') + '</span></li>').join('');
        const signButtons = acts.sign.map((a) => btn('signoff', a.label, 'btn-primary btn-block', { role: a.role })).join('');
        const returnBlock = !acts.canReturn ? '' : (state.returning
            ? '<form data-form="return" class="stack return-form"><label>What needs to be done?<textarea name="reason" rows="3" maxlength="5000" required placeholder="e.g. Agree export receivables to confirmations received after year end."></textarea></label>' +
              '<p class="small muted">All sign-offs are withdrawn, the paper goes back to draft and your reason becomes a review note.</p>' +
              '<div class="row-actions"><button class="btn btn-danger" type="submit"' + (state.busy ? ' disabled' : '') + '>Return paper</button>' + btn('return_cancel', 'Cancel', 'btn-ghost') + '</div></form>'
            : btn('return_open', 'Return to preparer', 'btn-secondary btn-block'));
        const notes = wp.notes.map((n) =>
            '<div class="note' + (n.is_return ? ' note-return' : '') + '"><div class="note-head">' + badge(n.status, n.status) + (n.is_return ? '<span class="badge badge-warn">Returned</span>' : '') + '<span class="small muted">' + esc(n.raised_by) + ' · ' + esc(L.formatDateTime(n.raised_at)) + '</span></div>' +
            '<p>' + esc(n.body) + '</p>' +
            (n.response ? '<p class="response"><strong>' + esc(n.responded_by) + ':</strong> ' + esc(n.response) + '</p>' : '') +
            (n.status !== 'cleared' && perms.canEdit ? '<form data-form="respond" data-note="' + esc(n.id) + '"><textarea name="response" rows="2" maxlength="5000" placeholder="Respond to this note" required></textarea><button class="btn btn-secondary btn-sm" type="submit"' + (state.busy ? ' disabled' : '') + '>Respond</button></form>' : '') +
            (n.status === 'responded' && n.can_clear ? btn('clear', 'Clear note', 'btn-secondary btn-sm', { note: n.id }) : '') + '</div>').join('');
        const coaching = (wp.coaching_notes || []).map((c) =>
            '<div class="coach"><div class="note-head"><strong class="small">' + esc(c.author) + '</strong><span class="small muted">→ ' + esc(c.coachee || 'Team') + ' · ' + esc(L.formatDateTime(c.at)) + '</span>' +
            (c.read ? '<span class="badge badge-success">Read</span>' : '') + '</div><p>' + esc(c.body) + '</p>' +
            (c.can_mark_read ? btn('read', 'Mark as read', 'btn-secondary btn-sm', { note: c.id }) : '') + '</div>').join('');
        const team = (wp.team || []).map((m) => '<option value="' + esc(m.id) + '"' + (m.is_preparer ? ' selected' : '') + '>' + esc(m.name + ' (' + m.role + ')') + '</option>').join('');
        const h = wp.hierarchy || {};
        return '<section class="pad">' +
            '<div class="title-block"><h2><span class="ref">' + esc(wp.reference) + '</span> ' + esc(wp.title) + '</h2>' + badge(wp.status, wp.status_label) + '</div>' +
            (wp.objective ? '<h3 class="section">Objective</h3><p>' + esc(wp.objective) + '</p>' : '') +
            '<h3 class="section">Conclusion</h3><p class="' + (wp.conclusion ? '' : 'muted') + '">' + esc(wp.conclusion || 'No conclusion recorded. Record it in AUDIRA before marking the paper prepared.') + '</p>' +
            '<h3 class="section">Sign-off</h3><ol class="ladder">' + ladder + '</ol>' +
            (signButtons || returnBlock ? '<div class="stack">' + signButtons + returnBlock + '</div>' : '') +
            (h.review ? '<p class="small muted hier">Review: ' + esc(h.review) + ' · Final review: ' + esc(h.final_review) + '</p>' : '') +
            '<h3 class="section">Workbooks</h3>' + (wp.workbooks.length ? wp.workbooks.map((d) => workbookRow(state.engagement.engagement.id, d, perms)).join('') : '<p class="muted small">No workbooks linked.</p>') +
            '<h3 class="section">Review notes</h3>' + (notes || '<p class="muted small">No review notes.</p>') +
            (perms.canRaiseNotes ? '<form data-form="note" class="stack"><textarea name="body" rows="3" maxlength="5000" placeholder="Raise a review note" required></textarea><button class="btn btn-secondary" type="submit"' + (state.busy ? ' disabled' : '') + '>Raise note</button></form>' : '') +
            '<h3 class="section">Coaching notes <span class="muted small">· don\'t block sign-off</span></h3>' + (coaching || '<p class="muted small">No coaching notes yet.</p>') +
            (perms.canCoach ? '<form data-form="coach" class="stack"><textarea name="body" rows="3" maxlength="5000" placeholder="Tips for next time…" required></textarea>' +
              '<label>For<select name="coachee"><option value="">Whole team</option>' + team + '</select></label>' +
              '<button class="btn btn-secondary" type="submit"' + (state.busy ? ' disabled' : '') + '>Add coaching note</button><p class="small muted">Kept in the audit file; can\'t be edited or deleted.</p></form>' : '') +
            '</section>';
    }

    function viewCurrent() {
        const c = state.current;
        const s = L.workbookState(state.stamp, c);
        const d = c.document;
        const lines = L.invalidationLines(c.linked_papers);
        let body = '';
        switch (s.kind) {
            case 'editing':
                body = '<div class="msg msg-ok">Checked out to you until ' + esc(L.formatDateTime(s.expires_at)) + '.</div>' +
                    (state.confirmSave
                        ? '<div class="confirm"><strong>Saving will withdraw these sign-offs:</strong><ul class="plain">' + state.confirmSave.lines.map((l) => '<li>• ' + esc(l) + '</li>').join('') + '</ul>' +
                          '<p class="small">The papers go back to draft and must be signed off again.</p><div class="row-actions">' +
                          btn('save_confirm', 'Save anyway', 'btn-primary') + btn('save_cancel', 'Cancel', 'btn-ghost') + '</div></div>'
                        : (lines.length ? '<p class="small warn">Saving will invalidate: ' + esc(lines.join('; ')) + '</p>' : '') +
                          '<div class="stack">' + btn('save', 'Save to AUDIRA', 'btn-primary btn-block') + btn('save_keep', 'Save and keep editing', 'btn-secondary btn-block') +
                          btn('release', 'Release without saving', 'btn-ghost') + '</div>');
                break;
            case 'not_checked_out':
                body = '<p class="muted">Check the workbook out to save your changes back to AUDIRA.</p>' + btn('checkout', 'Check out to edit', 'btn-primary btn-block');
                break;
            case 'locked_by_other':
                body = '<div class="msg msg-warn">' + esc(s.holder) + ' is editing this workbook (lock ends ' + esc(L.formatDateTime(s.expires_at)) + '). Your copy cannot be saved to AUDIRA.</div>';
                break;
            case 'stale':
                body = '<div class="msg msg-warn">You opened v' + esc(s.opened) + ', but AUDIRA now has v' + esc(s.current) + '. Saving would overwrite newer work, so it is blocked. Save this copy on your computer and open the latest version from AUDIRA.</div>';
                break;
            case 'locked':
                body = '<div class="msg msg-info">The engagement is signed off. This copy is read-only.</div>';
                break;
            default:
                body = '<div class="msg msg-info">You can view this workbook, but your role on the engagement cannot save changes.</div>';
        }
        const papers = c.linked_papers.map((p) => '<li><span class="ref">' + esc(p.reference) + '</span> ' + esc(p.title) + ' ' + badge(p.status, p.status) + '</li>').join('');
        return '<section class="pad">' +
            '<div class="title-block"><p class="muted small">' + esc(c.engagement.client) + ' · ' + esc(c.engagement.code) + '</p><h2>' + esc(d.title) + '</h2>' +
            '<p class="muted small">AUDIRA version ' + esc(d.version ? d.version.number : '?') + ' · opened from v' + esc(state.stamp.AudiraVersionNo || '?') + '</p></div>' +
            body + (papers ? '<h3 class="section">Evidence for</h3><ul class="plain">' + papers + '</ul>' : '') +
            '<div class="stack">' + btn('refresh', 'Refresh status', 'btn-ghost') + btn('browse', 'Browse engagements', 'btn-ghost') + '</div></section>';
    }

    function viewSaveNew() {
        const opts = state.engagements.filter((e) => !e.locked).map((e) => '<option value="' + esc(e.id) + '"' + (state.engagement && state.engagement.engagement.id === e.id ? ' selected' : '') + '>' + esc((e.client || e.name) + ' — ' + e.code) + '</option>').join('');
        const papers = state.engagement ? state.engagement.working_papers.map((p) => '<option value="' + esc(p.id) + '">' + esc(p.reference + ' ' + p.title) + '</option>').join('') : '';
        return '<section class="pad"><h2>Save this workbook to AUDIRA</h2>' +
            '<form data-form="save_new" class="stack">' +
            '<label>Engagement<select name="engagement" data-change="pick_engagement" required><option value="">Choose…</option>' + opts + '</select></label>' +
            (state.engagement ? '<label>Evidence for working paper (optional)<select name="working_paper"><option value="">Not linked</option>' + papers + '</select></label>' : '') +
            '<label>Title<input name="title" maxlength="200" required placeholder="e.g. Trade receivables lead schedule"></label>' +
            '<p class="small muted">The workbook is scanned for malware before anyone can open it. Linking it to a working paper returns that paper to draft.</p>' +
            '<button class="btn btn-primary btn-block" type="submit"' + (state.busy ? ' disabled' : '') + '>Save to AUDIRA</button></form></section>';
    }

    function render() {
        const root = app();
        if (!root) return;
        let body;
        switch (state.view) {
            case 'loading': body = '<section class="pad center muted">Loading…</section>'; break;
            case 'signin': body = viewSignIn(); break;
            case 'pairing': body = viewPairing(); break;
            case 'engagements': body = viewEngagements(); break;
            case 'engagement': body = viewEngagement(); break;
            case 'paper': body = viewPaper(); break;
            case 'current': body = viewCurrent(); break;
            case 'save_new': body = viewSaveNew(); break;
            default: body = '';
        }
        root.innerHTML = header() + messageBox() + body + (state.busy ? '<div class="busy" aria-hidden="true"></div>' : '');
        if (state.focus && !state.busy) {
            const target = { note: 'form[data-form="note"] textarea', coach: 'form[data-form="coach"] textarea', return: 'form[data-form="return"] textarea' }[state.focus];
            const el = target && root.querySelector(target);
            state.focus = null;
            if (el) { el.scrollIntoView({ block: 'center' }); el.focus(); }
        }
        updateRibbon();
    }

    // ---- Events --------------------------------------------------------------------------------
    document.addEventListener('click', (ev) => {
        const el = ev.target.closest('[data-action]');
        if (!el || el.disabled) return;
        const a = el.dataset;
        switch (a.action) {
            case 'signin': return startSignIn();
            case 'reopen': return openApprovalDialog();
            case 'cancel_signin': return cancelSignIn();
            case 'signout': return signOut();
            case 'engagement': return showEngagement(a.id);
            case 'paper': return showPaper(a.id);
            case 'open': return openWorkbook(a.engagement, a.doc, false);
            case 'edit': return openWorkbook(a.engagement, a.doc, true);
            case 'checkout': return checkoutCurrent();
            case 'release': return releaseCurrent();
            case 'save': return requestSave(false);
            case 'save_keep': return requestSave(true);
            case 'save_confirm': return saveCurrent(state.confirmSave ? state.confirmSave.keep : false);
            case 'save_cancel': state.confirmSave = null; return render();
            case 'signoff': return paperAction('signoff', { role: a.role });
            case 'clear': return paperAction('clear', { note: a.note });
            case 'read': return paperAction('read', { note: a.note });
            case 'return_open': state.returning = true; return render();
            case 'return_cancel': state.returning = false; return render();
            case 'refresh': return withBusy(async () => { await loadCurrent(); state.message = null; });
            case 'browse': return withBusy(async () => { await loadEngagements(); state.view = 'engagements'; });
            case 'save_new': return withBusy(async () => { await loadEngagements(); state.view = 'save_new'; state.message = null; });
            case 'back':
                state.message = null;
                if (state.view === 'paper') { state.view = 'engagement'; return render(); }
                if (state.view === 'save_new' || state.view === 'engagement') return withBusy(async () => { await loadEngagements(); state.view = 'engagements'; });
                if (state.view === 'engagements' && state.stamp) return withBusy(async () => { await loadCurrent(); state.view = 'current'; });
        }
    });

    document.addEventListener('submit', (ev) => {
        const form = ev.target.closest('form[data-form]');
        if (!form) return;
        ev.preventDefault();
        switch (form.dataset.form) {
            case 'search':
                state.query = form.q.value.trim();
                return withBusy(loadEngagements);
            case 'note': return paperAction('note', { body: form.body.value.trim() });
            case 'respond': return paperAction('respond', { note: form.dataset.note, response: form.response.value.trim() });
            case 'return': return paperAction('return', { reason: form.reason.value.trim() });
            case 'coach': return paperAction('coach', { body: form.body.value.trim(), coachee: form.coachee.value });
            case 'save_new': return saveAsNew(form);
        }
    });

    document.addEventListener('change', (ev) => {
        if (ev.target.dataset && ev.target.dataset.change === 'pick_engagement') {
            const id = ev.target.value;
            if (!id) { state.engagement = null; return render(); }
            withBusy(async () => { state.engagement = await api('GET', '/engagements/' + encodeURIComponent(id)); state.view = 'save_new'; });
        }
    });

    // ---- AUDIRA ribbon tab (ADR-057) ------------------------------------------------------------
    // Buttons on Excel's AUDIRA tab run these functions in this (shared-runtime) page. Each acts on
    // the working paper linked to the workbook open in this window, then shows the panel with the
    // result. Older Excel without a shared runtime only gets the Home-tab button (manifest V1_0).

    function ribbonSupported() {
        return typeof Office !== 'undefined' && Office.ribbon && Office.context && Office.context.requirements && Office.context.requirements.isSetSupported('RibbonApi', '1.1');
    }

    let lastRibbon = '';
    function updateRibbon() {
        if (!ribbonSupported()) return;
        const enabled = L.ribbonEnabled({
            signedIn: !!state.token,
            paper: state.ribbonPaper,
            workbook: state.stamp ? (state.current ? L.workbookState(state.stamp, state.current) : null) : { kind: 'unlinked' },
        });
        const key = JSON.stringify(enabled);
        if (key === lastRibbon) return;
        lastRibbon = key;
        Office.ribbon.requestUpdate(L.ribbonUpdate(enabled)).catch(() => { lastRibbon = ''; });
    }

    async function showPanel() {
        try { await Office.addin.showAsTaskpane(); } catch (e) { /* host without shared runtime */ }
    }

    /** Resolve the paper for this workbook; leaves the pane on it. Throws {status, body} with a message. */
    async function ribbonPaperContext() {
        const stop = (text) => { throw { status: 0, body: { message: text } }; };
        if (!state.token) { state.view = 'signin'; stop('Sign in to AUDIRA first.'); }
        if (!state.stamp) state.stamp = await readStamp();
        if (!state.stamp) stop('This workbook is not linked to AUDIRA. Open it from the panel (Open or Edit), or use Save to AUDIRA first.');
        await loadCurrent();
        const linked = state.current.linked_papers || [];
        if (linked.length === 0) { state.view = 'current'; stop('This workbook is not evidence for any working paper yet. Link it to a paper in AUDIRA.'); }
        state.engagement = await api('GET', '/engagements/' + encodeURIComponent(state.stamp.AudiraEngagement));
        if (linked.length > 1) {
            state.view = 'engagement';
            stop('This workbook supports ' + linked.map((p) => p.reference).join(', ') + '. Choose the working paper below.');
        }
        state.paper = await api('GET', '/engagements/' + encodeURIComponent(state.stamp.AudiraEngagement) + '/working-papers/' + encodeURIComponent(linked[0].id));
        state.ribbonPaper = state.paper;
        state.view = 'paper';
        state.returning = false;
    }

    function ribbonCommand(name, fn) {
        if (typeof Office === 'undefined' || !Office.actions || !Office.actions.associate) return;
        Office.actions.associate(name, async (event) => {
            try {
                await fn();
            } catch (e) {
                failed(e);
            } finally {
                render();
                await showPanel();
                event.completed();
            }
        });
    }

    const sign = (role) => async () => {
        await ribbonPaperContext();
        const allowed = L.signoffActions(state.paper.working_paper, state.paper.permissions).sign.some((a) => a.role === role);
        if (!allowed) {
            const what = { preparer: 'mark this paper prepared', reviewer: 'mark this paper reviewed', final_reviewer: 'sign the final review' }[role];
            throw { status: 0, body: { message: 'You can’t ' + what + ' now (' + state.paper.working_paper.reference + ' is ' + state.paper.working_paper.status_label.toLowerCase() + '). The panel shows who signs each level.' } };
        }
        await paperAction('signoff', { role });
    };

    ribbonCommand('markPrepared', sign('preparer'));
    ribbonCommand('markReviewed', sign('reviewer'));
    ribbonCommand('markFinalReviewed', sign('final_reviewer'));
    ribbonCommand('returnToPreparer', async () => { await ribbonPaperContext(); state.returning = true; state.focus = 'return'; state.message = null; });
    ribbonCommand('reviewNote', async () => { await ribbonPaperContext(); state.focus = 'note'; state.message = null; });
    ribbonCommand('coachingNote', async () => { await ribbonPaperContext(); state.focus = 'coach'; state.message = null; });
    ribbonCommand('saveToAudira', async () => {
        if (!state.token) { state.view = 'signin'; throw { status: 0, body: { message: 'Sign in to AUDIRA first.' } }; }
        if (!state.stamp) state.stamp = await readStamp();
        if (!state.stamp) { await loadEngagements(); state.view = 'save_new'; state.message = null; return; }
        await loadCurrent();
        const wb = L.workbookState(state.stamp, state.current);
        state.view = 'current';
        if (wb.kind === 'not_checked_out') {
            await api('POST', docPath(state.stamp.AudiraEngagement, state.stamp.AudiraDocument) + '/checkout');
            await loadCurrent();
        } else if (wb.kind !== 'editing') {
            state.message = null;
            return; // the panel explains why (stale, locked by someone else, read-only)
        }
        await requestSave(false);
    });
    ribbonCommand('releaseLock', async () => {
        if (!state.stamp) state.stamp = await readStamp();
        if (!state.token || !state.stamp) throw { status: 0, body: { message: 'This workbook has no AUDIRA edit lock to release.' } };
        state.view = 'current';
        await releaseCurrent();
    });
    ribbonCommand('account', async () => {
        if (state.token) { state.view = state.view === 'loading' ? 'engagements' : state.view; state.message = { type: 'info', text: 'Signed in as ' + (state.user ? state.user.name : 'you') + '. Use “Sign out” at the top of the panel to end this Excel session.' }; }
        else { state.view = 'signin'; state.message = null; }
    });

    // ---- Start ---------------------------------------------------------------------------------
    async function start() {
        state.token = loadToken();
        state.stamp = await readStamp();
        if (!state.token) { state.view = 'signin'; return render(); }
        try {
            state.user = (await api('GET', '/me')).user;
            await home();
        } catch (e) {
            if (!state.user) { state.view = 'signin'; render(); } else { failed(e); }
        }
    }

    render();
    if (typeof Office !== 'undefined' && Office.onReady) {
        Office.onReady(() => start());
    } else {
        start();
    }
})();
