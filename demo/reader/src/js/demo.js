/*
 * Audira Reader DEMO — an in-browser stand-in for AUDIRA's /api/reader, used only by the
 * GitHub Pages demo build (demo/reader). It is NOT part of the AUDIRA application and never
 * talks to a server: sample data lives in this browser's localStorage. It mirrors the server's
 * sign-off rules (ADR-055/056) so the panel and the AUDIRA ribbon tab behave as they will for real.
 */
(function () {
    'use strict';

    const STATE_KEY = 'audira.demo.state.v1';
    const ROLE_KEY = 'audira.demo.role';
    const realFetch = window.fetch.bind(window);
    const base = new URL('.', document.currentScript ? document.currentScript.src : location.href); // .../reader/js/
    const files = new URL('../files/', base);

    const USERS = {
        staff: { id: 'u-staff', name: 'Aisyah Rahman', email: 'aisyah@demo.audira.my', role: 'staff', label: 'Staff' },
        manager: { id: 'u-manager', name: 'Mei Ling Tan', email: 'meiling@demo.audira.my', role: 'manager', label: 'Manager' },
        partner: { id: 'u-partner', name: 'Farid Hassan', email: 'farid@demo.audira.my', role: 'engagement_partner', label: 'Engagement partner' },
    };
    const HIERARCHY = { prepare: ['engagement_partner', 'manager', 'senior', 'staff'], review: ['engagement_partner', 'manager'], final_review: ['engagement_partner'] };
    const ROLE_LABEL = { engagement_partner: 'Engagement partner', manager: 'Manager', senior: 'Senior', staff: 'Staff' };
    const STATUS_LABEL = { draft: 'Draft', prepared: 'Prepared', reviewed: 'Reviewed', final_reviewed: 'Final reviewed' };
    const SECTION_LABEL = { planning: 'Planning', fieldwork: 'Fieldwork', completion: 'Completion' };

    const iso = (d) => new Date(d).toISOString();
    const days = (n) => iso(Date.now() - n * 864e5);

    function seed() {
        return {
            engagement: { id: 'e1', code: 'ENG-2026-014', name: 'Statutory audit FY2026 (demo)', client: 'Syarikat Maju Jaya Sdn Bhd', period_end: '2026-06-30', status: 'fieldwork', status_label: 'Fieldwork', locked: false },
            papers: [
                { id: 'w1', reference: 'A1', title: 'Materiality', section: 'planning', status: 'final_reviewed', created_by: 'u-staff',
                  objective: 'Determine overall, performance and specific materiality and the clearly trivial threshold.',
                  conclusion: 'Overall materiality RM120,000 (1% of revenue); performance materiality RM90,000.',
                  signoffs: [{ role: 'preparer', user: 'u-staff', at: days(9) }, { role: 'reviewer', user: 'u-manager', at: days(8) }, { role: 'final_reviewer', user: 'u-partner', at: days(7) }],
                  notes: [], coaching: [], docs: ['d1'] },
                { id: 'w2', reference: 'F2', title: 'Trade receivables', section: 'fieldwork', status: 'prepared', created_by: 'u-staff',
                  objective: 'Trade receivables exist, are complete and are stated at recoverable amounts.',
                  conclusion: 'Receivables of RM1,540,278 are fairly stated. No exceptions noted.',
                  signoffs: [{ role: 'preparer', user: 'u-staff', at: days(2) }],
                  notes: [], coaching: [], docs: ['d2', 'd3'] },
                { id: 'w3', reference: 'F5', title: 'Cash and bank', section: 'fieldwork', status: 'draft', created_by: 'u-staff',
                  objective: 'Cash and bank balances exist and are complete.',
                  conclusion: 'Bank balances agreed to confirmations and reconciliations.',
                  signoffs: [], notes: [], coaching: [], docs: ['d5'] },
            ],
            docs: {
                d1: { id: 'd1', title: 'Materiality calculation', file: 'materiality.xlsx', version: 1, checkout: null, at: days(9) },
                d2: { id: 'd2', title: 'Receivables lead schedule', file: 'receivables-lead.xlsx', version: 1, checkout: null, at: days(3) },
                d3: { id: 'd3', title: 'Receivables ageing', file: 'receivables-ageing.xlsx', version: 1, checkout: { user: 'u-manager', since: days(0.1), expires: iso(Date.now() + 6 * 36e5) }, at: days(3) },
                d5: { id: 'd5', title: 'Bank reconciliations', file: 'bank-recs.xlsx', version: 1, checkout: null, at: days(1) },
            },
            seq: 100,
        };
    }

    function load() {
        try { const s = JSON.parse(localStorage.getItem(STATE_KEY)); if (s && s.engagement) return s; } catch (e) { /* fresh */ }
        const s = seed(); save(s); return s;
    }
    function save(s) { try { localStorage.setItem(STATE_KEY, JSON.stringify(s)); } catch (e) { /* memory only */ } }

    window.AudiraDemo = {
        setRole(role) { if (USERS[role]) try { localStorage.setItem(ROLE_KEY, role); } catch (e) { /* ignore */ } },
        reset() { try { localStorage.removeItem(STATE_KEY); } catch (e) { /* ignore */ } },
    };

    // ---- helpers ---------------------------------------------------------------------------
    class Fail { constructor(status, message, extra) { this.status = status; this.body = Object.assign({ message }, extra || {}); } }
    const forbid = (m) => { throw new Fail(403, m); };
    const invalid = (m) => { throw new Fail(422, m, { errors: { demo: [m] } }); };
    const userById = (id) => Object.values(USERS).find((u) => u.id === id);
    const nameOf = (id) => (userById(id) || {}).name || 'Someone';
    const nextId = (s, p) => p + (++s.seq);

    function allows(user, level) { return HIERARCHY[level].includes(user.role); }
    function reviewerLevel(user) { return allows(user, 'review') || allows(user, 'final_review'); }
    function signer(wp, role) { const x = wp.signoffs.find((s) => s.role === role); return x ? x.user : null; }
    function openNotes(wp) { return wp.notes.filter((n) => n.status !== 'cleared').length; }

    function permissions(user, eng) {
        const locked = eng.locked;
        const isMgr = ['engagement_partner', 'manager'].includes(user.role);
        return {
            canEdit: !locked, canPrepare: !locked && allows(user, 'prepare'), canReview: !locked && allows(user, 'review'),
            canFinalReview: !locked && allows(user, 'final_review'), canReturn: !locked && reviewerLevel(user),
            canCoach: !locked && isMgr, canRaiseNotes: !locked && (isMgr || reviewerLevel(user)),
            canEditWorkbooks: !locked, canReleaseCheckouts: !locked && isMgr,
        };
    }

    function docJson(s, d, user) {
        const c = d.checkout && new Date(d.checkout.expires) > new Date() ? d.checkout : null;
        return {
            id: d.id, title: d.title,
            version: { id: d.id + '-latest', number: d.version, file_name: d.title + '.xlsx', size: '24 KB', uploaded_at: d.at, scan_status: 'clean', available: true },
            checkout: c ? { id: 'co-' + d.id, holder: nameOf(c.user), mine: c.user === user.id, since: c.since, expires_at: c.expires, base_version: d.id + '-latest' } : null,
        };
    }

    function summary(s, wp, user) {
        return {
            id: wp.id, reference: wp.reference, title: wp.title, section: wp.section, section_label: SECTION_LABEL[wp.section] || wp.section,
            status: wp.status, status_label: STATUS_LABEL[wp.status],
            signoffs: wp.signoffs.map((x) => ({ role: x.role, by: nameOf(x.user), by_me: x.user === user.id, at: x.at })),
            open_notes: openNotes(wp),
            workbooks: wp.docs.map((id) => docJson(s, s.docs[id], user)),
        };
    }

    function paperJson(s, wp, user) {
        const preparer = signer(wp, 'preparer') || wp.created_by;
        return {
            working_paper: Object.assign(summary(s, wp, user), {
                objective: wp.objective, conclusion: wp.conclusion,
                hierarchy: { prepare: HIERARCHY.prepare.map((r) => ROLE_LABEL[r]).join(', '), review: HIERARCHY.review.map((r) => ROLE_LABEL[r]).join(', '), final_review: HIERARCHY.final_review.map((r) => ROLE_LABEL[r]).join(', ') },
                notes: wp.notes.map((n) => ({ id: n.id, body: n.body, status: n.status, raised_by: nameOf(n.by), raised_at: n.at, response: n.response || null, responded_by: n.responder ? nameOf(n.responder) : null, can_clear: n.by === user.id || user.role === 'engagement_partner', is_return: !!n.is_return })),
                coaching_notes: wp.coaching.map((c) => ({ id: c.id, body: c.body, author: nameOf(c.by), coachee: c.coachee ? nameOf(c.coachee) : null, at: c.at, read: !!c.read, read_by: c.read ? nameOf(c.read) : null,
                    can_mark_read: !c.read && (c.coachee ? c.coachee === user.id : c.by !== user.id) })),
                team: Object.values(USERS).filter((u) => u.id !== user.id).map((u) => ({ id: u.id, name: u.name, role: u.label, is_preparer: u.id === preparer })),
            }),
            permissions: permissions(user, s.engagement),
        };
    }

    // ---- request handling --------------------------------------------------------------------
    function currentUser(headers) {
        const auth = (headers && (headers.Authorization || headers.authorization)) || '';
        const role = auth.replace('Bearer ar_demo_', '');
        if (!auth.startsWith('Bearer ar_demo_') || !USERS[role]) throw new Fail(401, 'Your demo session has ended. Sign in again.');
        return USERS[role];
    }

    function readBody(opts) {
        const b = opts && opts.body;
        if (!b) return {};
        if (typeof b === 'string') { try { return JSON.parse(b); } catch (e) { return {}; } }
        if (b instanceof FormData) { const o = {}; b.forEach((v, k) => { o[k] = v; }); return o; }
        return {};
    }

    async function handle(method, path, query, opts) {
        if (method === 'POST' && path === '/pairings') {
            try { localStorage.removeItem(ROLE_KEY); } catch (e) { /* ignore */ }
            return [201, { pairing: 'demo-pairing', user_code: 'DEMO-2026', approve_url: new URL('../connect.html', base).href, expires_at: iso(Date.now() + 6e5), interval: 2 }];
        }
        if (method === 'POST' && path === '/token') {
            let role = null;
            try { role = localStorage.getItem(ROLE_KEY); } catch (e) { /* ignore */ }
            if (!role || !USERS[role]) return [428, { error: 'authorization_pending' }];
            const u = USERS[role];
            return [200, { token: 'ar_demo_' + role, token_type: 'Bearer', expires_at: iso(Date.now() + 12 * 36e5), user: { name: u.name, email: u.email, firm: 'Demo Audit Firm', role: u.label } }];
        }

        const user = currentUser(opts.headers);
        const s = load();
        const eng = s.engagement;
        let m;

        if (method === 'GET' && path === '/me') return [200, { user: { name: user.name, email: user.email, firm: 'Demo Audit Firm', role: user.label }, expires_at: iso(Date.now() + 12 * 36e5) }];
        if (method === 'DELETE' && path === '/token') return [200, { ok: true }];
        if (method === 'GET' && path === '/engagements') return [200, { engagements: [eng] }];
        if (method === 'GET' && path === '/engagements/e1') {
            return [200, { engagement: eng, permissions: permissions(user, eng), working_papers: s.papers.map((wp) => summary(s, wp, user)), other_workbooks: [] }];
        }

        // ---- working papers
        if ((m = path.match(/^\/engagements\/e1\/working-papers\/([\w-]+)(\/.*)?$/))) {
            const wp = s.papers.find((p) => p.id === m[1]);
            if (!wp) throw new Fail(404, 'Working paper not found.');
            const action = m[2] || '';
            const body = readBody(opts);
            const now = iso(Date.now());

            if (method === 'GET' && action === '') return [200, paperJson(s, wp, user)];
            if (method === 'POST' && action === '/signoff') {
                const role = body.role;
                if (role === 'preparer') {
                    if (!allows(user, 'prepare')) forbid('Your role on this engagement cannot prepare working papers.');
                    if (wp.status !== 'draft') invalid('This paper is already prepared.');
                    wp.signoffs = [{ role, user: user.id, at: now }]; wp.status = 'prepared';
                } else if (role === 'reviewer') {
                    if (!allows(user, 'review')) forbid('Your role on this engagement cannot review working papers.');
                    if (wp.status !== 'prepared') invalid('Only prepared working papers can be reviewed.');
                    if (signer(wp, 'preparer') === user.id) forbid('The reviewer must be someone other than the preparer.');
                    if (openNotes(wp)) invalid('Clear all review notes before signing off the review.');
                    wp.signoffs.push({ role, user: user.id, at: now }); wp.status = 'reviewed';
                } else if (role === 'final_reviewer') {
                    if (!allows(user, 'final_review')) forbid('Your role on this engagement cannot final review working papers.');
                    if (wp.status !== 'reviewed') invalid('Only reviewed working papers can be final reviewed.');
                    if ([signer(wp, 'preparer'), signer(wp, 'reviewer')].includes(user.id)) forbid('The final review must be done by someone who did not prepare or review this working paper.');
                    if (openNotes(wp)) invalid('Clear all review notes before the final review.');
                    wp.signoffs.push({ role, user: user.id, at: now }); wp.status = 'final_reviewed';
                } else invalid('Unknown sign-off.');
                save(s); return [200, paperJson(s, wp, user)];
            }
            if (method === 'POST' && action === '/return') {
                if (!reviewerLevel(user)) forbid('Only a reviewer or final reviewer on this engagement can return a working paper.');
                if (wp.status === 'draft') invalid('This working paper is still in draft.');
                if (signer(wp, 'preparer') === user.id) forbid('You prepared this working paper; edit it instead of returning it.');
                if (!(body.reason || '').trim()) invalid('Say what needs to be done before the paper is signed again.');
                wp.signoffs = []; wp.status = 'draft';
                wp.notes.push({ id: nextId(s, 'n'), body: body.reason.trim(), status: 'open', by: user.id, at: now, is_return: true });
                save(s); return [200, paperJson(s, wp, user)];
            }
            if (method === 'POST' && action === '/notes') {
                if (!permissions(user, eng).canRaiseNotes) forbid('Your role on this engagement cannot raise review notes.');
                wp.notes.push({ id: nextId(s, 'n'), body: (body.body || '').trim(), status: 'open', by: user.id, at: now });
                if (wp.status === 'reviewed' || wp.status === 'final_reviewed') { wp.signoffs = wp.signoffs.filter((x) => x.role === 'preparer'); wp.status = 'prepared'; }
                save(s); return [201, paperJson(s, wp, user)];
            }
            let n;
            if ((n = action.match(/^\/notes\/([\w-]+)\/(respond|clear)$/))) {
                const note = wp.notes.find((x) => x.id === n[1]);
                if (!note) throw new Fail(404, 'Review note not found.');
                if (n[2] === 'respond') {
                    if (note.status === 'cleared') invalid('This note is already cleared.');
                    note.response = (body.response || '').trim(); note.responder = user.id; note.status = 'responded';
                } else {
                    if (note.by !== user.id && user.role !== 'engagement_partner') forbid('Only the person who raised the note (or the engagement partner) can clear it.');
                    if (note.status !== 'responded') invalid('The note needs a response before it can be cleared.');
                    note.status = 'cleared';
                }
                save(s); return [200, paperJson(s, wp, user)];
            }
            if (method === 'POST' && action === '/coaching-notes') {
                if (!permissions(user, eng).canCoach) forbid('Your role cannot write coaching notes.');
                if (!(body.body || '').trim()) invalid('Write the coaching note.');
                wp.coaching.push({ id: nextId(s, 'c'), body: body.body.trim(), by: user.id, coachee: body.coachee || null, at: now, read: null });
                save(s); return [201, paperJson(s, wp, user)];
            }
            if ((n = action.match(/^\/coaching-notes\/([\w-]+)\/read$/))) {
                const c = wp.coaching.find((x) => x.id === n[1]);
                if (!c) throw new Fail(404, 'Coaching note not found.');
                if (c.coachee ? c.coachee !== user.id : c.by === user.id) forbid('Only the person being coached can mark this note as read.');
                c.read = c.read || user.id;
                save(s); return [200, paperJson(s, wp, user)];
            }
            throw new Fail(404, 'Not available in the demo.');
        }

        // ---- documents
        if ((m = path.match(/^\/engagements\/e1\/documents\/([\w-]+)(\/.*)?$/))) {
            const d = s.docs[m[1]];
            if (!d) throw new Fail(404, 'Document not found.');
            const action = m[2] || '';
            const linked = s.papers.filter((p) => p.docs.includes(d.id));
            const lockedByOther = d.checkout && new Date(d.checkout.expires) > new Date() && d.checkout.user !== user.id;

            if (method === 'GET' && action === '') {
                return [200, { document: docJson(s, d, user), engagement: eng, permissions: permissions(user, eng),
                    linked_papers: linked.map((p) => ({ id: p.id, reference: p.reference, title: p.title, status: p.status, active_signoffs: p.signoffs.map((x) => ({ role: x.role, by: nameOf(x.user) })) })) }];
            }
            if (method === 'GET' && action === '/workbook') {
                const res = await realFetch(new URL(d.file, files).href, { cache: 'no-store' });
                if (!res.ok) throw new Fail(404, 'Sample workbook missing from the demo.');
                return ['binary', await res.arrayBuffer()];
            }
            if (method === 'POST' && action === '/checkout') {
                if (lockedByOther) throw new Fail(409, nameOf(d.checkout.user) + ' is editing this workbook in Excel.', { error: 'checked_out', holder: nameOf(d.checkout.user) });
                d.checkout = { user: user.id, since: iso(Date.now()), expires: iso(Date.now() + 8 * 36e5) };
                save(s); return [201, { checkout: docJson(s, d, user).checkout }];
            }
            if (method === 'DELETE' && action === '/checkout') {
                if (lockedByOther && !permissions(user, eng).canReleaseCheckouts) forbid('Only the person editing the workbook, the manager or the engagement partner can release it.');
                d.checkout = null; save(s); return [200, { ok: true }];
            }
            if (method === 'POST' && action === '/versions') {
                const body = readBody(opts);
                if (!d.checkout || d.checkout.user !== user.id) throw new Fail(409, 'Check the workbook out before saving it to AUDIRA.', { error: 'not_checked_out' });
                const signed = linked.filter((p) => p.signoffs.length).map((p) => p.reference);
                linked.forEach((p) => { p.signoffs = []; p.status = 'draft'; });
                d.version += 1; d.at = iso(Date.now());
                const keep = body.keep_checked_out === '1';
                if (!keep) d.checkout = null;
                save(s);
                return [201, { document: docJson(s, d, user), version: { id: d.id + '-latest', number: d.version, scan_status: 'clean' }, checkout: keep ? docJson(s, d, user).checkout : null, invalidated_papers: signed }];
            }
            throw new Fail(404, 'Not available in the demo.');
        }

        if (method === 'POST' && path === '/engagements/e1/workbooks') {
            const body = readBody(opts);
            if (!(body.title || '').trim()) invalid('Enter a title.');
            const id = nextId(s, 'x');
            s.docs[id] = { id, title: body.title.trim(), file: 'blank.xlsx', version: 1, checkout: null, at: iso(Date.now()) };
            const wp = body.working_paper && s.papers.find((p) => p.id === body.working_paper);
            if (wp) { wp.docs.push(id); wp.signoffs = []; wp.status = 'draft'; }
            save(s);
            return [201, { document: docJson(s, s.docs[id], user) }];
        }

        throw new Fail(404, 'Not available in the demo.');
    }

    // Only AUDIRA API calls are answered here; everything else goes to the network as normal.
    window.fetch = async function (input, opts) {
        const url = typeof input === 'string' ? input : input.url;
        const marker = '/api/reader';
        const at = url.indexOf(marker);
        if (at === -1) return realFetch(input, opts);
        opts = opts || {};
        const u = new URL(url.slice(at + marker.length) || '/', 'https://demo.invalid');
        await new Promise((r) => setTimeout(r, 120));
        try {
            const [status, body] = await handle((opts.method || 'GET').toUpperCase(), u.pathname.replace(/\/$/, '') || '/', u.searchParams, opts);
            if (status === 'binary') {
                return { ok: true, status: 200, headers: new Headers(), arrayBuffer: async () => body, json: async () => ({}) };
            }
            return { ok: status < 400, status, headers: new Headers(), json: async () => body, arrayBuffer: async () => new ArrayBuffer(0) };
        } catch (e) {
            const f = e instanceof Fail ? e : new Fail(500, 'Demo error: ' + (e && e.message));
            return { ok: false, status: f.status, headers: new Headers(), json: async () => f.body, arrayBuffer: async () => new ArrayBuffer(0) };
        }
    };

    // If the sign-in dialog cannot share this page's storage, take the chosen role from its message.
    if (typeof Office !== 'undefined' && Office.onReady) {
        Office.onReady(() => {
            try {
                const ui = Office.context.ui;
                const original = ui.displayDialogAsync.bind(ui);
                ui.displayDialogAsync = (url, options, cb) => original(url, options, (res) => {
                    if (res.status === Office.AsyncResultStatus.Succeeded) {
                        res.value.addEventHandler(Office.EventType.DialogMessageReceived, (arg) => {
                            try { const msg = JSON.parse(arg.message); if (msg && msg.role) window.AudiraDemo.setRole(msg.role); } catch (e) { /* plain message */ }
                        });
                    }
                    cb(res);
                });
            } catch (e) { /* host without dialogs: the page polls storage instead */ }
        });
    }

    // Banner so nobody mistakes the demo for the real system.
    document.addEventListener('DOMContentLoaded', () => {
        const b = document.createElement('div');
        b.className = 'demo-banner';
        b.innerHTML = 'DEMO — sample data in this browser only. Nothing is saved to AUDIRA. <button type="button" id="demo-reset">Reset demo</button>';
        document.body.prepend(b);
        document.getElementById('demo-reset').addEventListener('click', () => { window.AudiraDemo.reset(); location.reload(); });
    });
})();
