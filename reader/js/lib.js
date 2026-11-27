/*
 * Audira Reader — pure helpers shared by the task pane (browser) and the Node test suite.
 * No Office.js or DOM dependencies here, so everything can be unit tested (tests/js).
 */
(function (root, factory) {
    const lib = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = lib;
    } else {
        root.AudiraReaderLib = lib;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    /** base64url without padding (RFC 7636 §3). */
    function base64UrlEncode(bytes) {
        return bytesToBase64(bytes).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    /** Standard base64 of a Uint8Array, chunked so large workbooks do not overflow the call stack. */
    function bytesToBase64(bytes) {
        const view = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
        let binary = '';
        const chunk = 0x8000;
        for (let i = 0; i < view.length; i += chunk) {
            binary += String.fromCharCode.apply(null, view.subarray(i, i + chunk));
        }
        return typeof btoa === 'function' ? btoa(binary) : Buffer.from(binary, 'binary').toString('base64');
    }

    /** 32 random bytes → 43-character PKCE verifier. `random` is injectable for tests. */
    function createVerifier(random) {
        const bytes = new Uint8Array(32);
        (random || globalThis.crypto.getRandomValues.bind(globalThis.crypto))(bytes);
        return base64UrlEncode(bytes);
    }

    async function challengeFor(verifier, subtle) {
        const s = subtle || globalThis.crypto.subtle;
        const digest = await s.digest('SHA-256', new TextEncoder().encode(verifier));
        return base64UrlEncode(new Uint8Array(digest));
    }

    /** Join Office getSliceAsync results (arrays of byte values) into one Uint8Array. */
    function joinSlices(slices) {
        const total = slices.reduce((n, s) => n + s.length, 0);
        const out = new Uint8Array(total);
        let offset = 0;
        for (const s of slices) {
            out.set(s instanceof Uint8Array ? s : Uint8Array.from(s), offset);
            offset += s.length;
        }
        return out;
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    const SECTION_ORDER = ['permanent', 'planning', 'entity_understanding', 'risk_assessment', 'materiality', 'fieldwork', 'completion', 'reporting'];

    /** Group working papers by section in audit-file order: [{section, label, papers}]. */
    function groupBySection(papers) {
        const groups = new Map();
        for (const p of papers) {
            if (!groups.has(p.section)) groups.set(p.section, { section: p.section, label: p.section_label || p.section, papers: [] });
            groups.get(p.section).papers.push(p);
        }
        const rank = (s) => { const i = SECTION_ORDER.indexOf(s); return i === -1 ? SECTION_ORDER.length : i; };
        return [...groups.values()].sort((a, b) => rank(a.section) - rank(b.section));
    }

    /** Human message for an API failure: {status, body}. */
    function describeError(status, body) {
        body = body || {};
        if (status === 422 && body.errors) {
            return Object.values(body.errors).flat().join(' ');
        }
        if (body.message) return body.message;
        switch (status) {
            case 0: return 'AUDIRA could not be reached. Check your connection and try again.';
            case 401: return 'Your AUDIRA session has ended. Sign in again.';
            case 403: return 'Your role on this engagement does not allow that action.';
            case 404: return 'That item was not found, or you no longer have access to it.';
            case 409: return 'Someone else changed this workbook. Refresh and try again.';
            case 423: return 'The file is still being scanned for malware. Try again in a moment.';
            case 429: return 'Too many requests. Wait a few seconds and try again.';
            default: return 'Something went wrong (' + status + '). Try again.';
        }
    }

    /**
     * What the pane should offer for the workbook that is open in this Excel window.
     * stamp: custom properties read from the workbook; status: GET /documents/{id} response.
     */
    function workbookState(stamp, status) {
        if (!stamp || !stamp.AudiraDocument) return { kind: 'unlinked' };
        if (!status) return { kind: 'unknown' };
        const doc = status.document;
        const current = doc.version;
        const checkout = doc.checkout;
        const stale = !!current && stamp.AudiraVersion !== current.id;
        if (status.engagement && status.engagement.locked) return { kind: 'locked', stale };
        if (!status.permissions || !status.permissions.canEditWorkbooks) return { kind: 'read_only', stale };
        if (stale) return { kind: 'stale', current: current.number, opened: Number(stamp.AudiraVersionNo || 0) };
        if (checkout && !checkout.mine) return { kind: 'locked_by_other', holder: checkout.holder, expires_at: checkout.expires_at };
        if (checkout && checkout.mine) return { kind: 'editing', expires_at: checkout.expires_at };
        return { kind: 'not_checked_out' };
    }

    /** Sign-offs a save would invalidate, as readable lines ("B2 — preparer (Aisyah)"). */
    function invalidationLines(linkedPapers) {
        const lines = [];
        for (const p of linkedPapers || []) {
            for (const s of p.active_signoffs || []) lines.push(p.reference + ' — ' + s.role + (s.by ? ' (' + s.by + ')' : ''));
        }
        return lines;
    }

    /**
     * Sign-off buttons the pane should offer for a working paper (ADR-055). Mirrors the server
     * rules for display only; the server re-checks everything.
     * wp: {status, signoffs:[{role, by_me}]}; perms: {canPrepare, canReview, canFinalReview, canReturn}
     */
    function signoffActions(wp, perms) {
        perms = perms || {};
        const mine = (role) => (wp.signoffs || []).some((s) => s.role === role && s.by_me);
        const out = [];
        if (wp.status === 'draft' && perms.canPrepare) out.push({ role: 'preparer', label: 'Mark as prepared' });
        if (wp.status === 'prepared' && perms.canReview && !mine('preparer')) out.push({ role: 'reviewer', label: 'Mark as reviewed' });
        if (wp.status === 'reviewed' && perms.canFinalReview && !mine('preparer') && !mine('reviewer')) out.push({ role: 'final_reviewer', label: 'Sign final review' });
        const canReturn = wp.status !== 'draft' && perms.canReturn && !mine('preparer');
        return { sign: out, canReturn: !!canReturn };
    }

    /** Ribbon control ids (manifest) → group ids, for Office.ribbon.requestUpdate. */
    const RIBBON = {
        'Audira.Signoff': ['Audira.Prepared', 'Audira.Reviewed', 'Audira.Final', 'Audira.Return'],
        'Audira.Notes': ['Audira.ReviewNote', 'Audira.Coaching'],
        'Audira.Workbook': ['Audira.Save', 'Audira.Release'],
    };

    /**
     * Which AUDIRA-tab buttons are usable (ADR-057). ctx: {signedIn, paper: {working_paper, permissions}|null,
     * workbook: workbookState() result|null}. Display only — the server re-checks every action.
     */
    function ribbonEnabled(ctx) {
        ctx = ctx || {};
        const on = {};
        Object.values(RIBBON).flat().forEach((id) => { on[id] = false; });
        if (!ctx.signedIn) return on;
        if (ctx.paper) {
            const acts = signoffActions(ctx.paper.working_paper, ctx.paper.permissions);
            const can = (role) => acts.sign.some((a) => a.role === role);
            on['Audira.Prepared'] = can('preparer');
            on['Audira.Reviewed'] = can('reviewer');
            on['Audira.Final'] = can('final_reviewer');
            on['Audira.Return'] = acts.canReturn;
            on['Audira.ReviewNote'] = !!ctx.paper.permissions.canRaiseNotes;
            on['Audira.Coaching'] = !!ctx.paper.permissions.canCoach;
        }
        const kind = ctx.workbook && ctx.workbook.kind;
        on['Audira.Save'] = kind === 'editing' || kind === 'not_checked_out' || kind === 'unlinked';
        on['Audira.Release'] = kind === 'editing';
        return on;
    }

    /** Office.ribbon.requestUpdate payload for the AUDIRA tab. */
    function ribbonUpdate(enabled) {
        return { tabs: [{ id: 'Audira.Tab', groups: Object.entries(RIBBON).map(([id, controls]) => ({ id, controls: controls.map((c) => ({ id: c, enabled: !!enabled[c] })) })) }] };
    }

    const LEVELS = [['preparer', 'Prepared by'], ['reviewer', 'Reviewed by'], ['final_reviewer', 'Final review by']];

    /** Three sign-off lines in order, with who signed (or null). */
    function signoffLadder(signoffs) {
        return LEVELS.map(([role, label]) => {
            const s = (signoffs || []).find((x) => x.role === role);
            return { role, label, by: s ? s.by : null, at: s ? s.at : null };
        });
    }

    function safeFileName(name) {
        let n = String(name || 'workbook').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').replace(/\s+/g, ' ').trim() || 'workbook';
        if (!/\.xlsx$/i.test(n)) n = n.replace(/\.(xls|xlsm|xlsb|csv|ods)$/i, '') + '.xlsx';
        return n.slice(-150);
    }

    function formatDateTime(iso) {
        if (!iso) return '';
        const d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        return d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    return { base64UrlEncode, bytesToBase64, createVerifier, challengeFor, joinSlices, escapeHtml, groupBySection, describeError, workbookState, invalidationLines, safeFileName, formatDateTime, signoffActions, signoffLadder, ribbonEnabled, ribbonUpdate, RIBBON };
});
