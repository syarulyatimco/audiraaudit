// Audira Reader task-pane helpers. Run: npm run test:js  (node --test tests/js/*.test.js)
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const L = require('../../public/reader/js/lib.js');

test('PKCE verifier and challenge match RFC 7636 and the server check', async () => {
    const verifier = L.createVerifier((b) => crypto.randomFillSync(b));
    assert.match(verifier, /^[A-Za-z0-9_-]{43}$/);
    const challenge = await L.challengeFor(verifier, crypto.webcrypto.subtle);
    const expected = crypto.createHash('sha256').update(verifier).digest('base64url');
    assert.equal(challenge, expected);
    // RFC 7636 appendix B test vector
    assert.equal(await L.challengeFor('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', crypto.webcrypto.subtle), 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
});

test('bytesToBase64 handles large buffers in chunks', () => {
    const big = crypto.randomBytes(300000);
    assert.equal(L.bytesToBase64(new Uint8Array(big)), big.toString('base64'));
});

test('joinSlices concatenates Office slice arrays in order', () => {
    const out = L.joinSlices([[1, 2], new Uint8Array([3]), [4, 5, 6]]);
    assert.deepEqual([...out], [1, 2, 3, 4, 5, 6]);
});

test('escapeHtml neutralises markup', () => {
    assert.equal(L.escapeHtml('<img src=x onerror="a">&\''), '&lt;img src=x onerror=&quot;a&quot;&gt;&amp;&#39;');
    assert.equal(L.escapeHtml(null), '');
});

test('groupBySection follows audit-file order', () => {
    const g = L.groupBySection([
        { section: 'fieldwork', section_label: 'Fieldwork', reference: 'F1' },
        { section: 'planning', section_label: 'Planning', reference: 'A1' },
        { section: 'fieldwork', section_label: 'Fieldwork', reference: 'F2' },
    ]);
    assert.deepEqual(g.map((x) => x.section), ['planning', 'fieldwork']);
    assert.equal(g[1].papers.length, 2);
});

test('describeError prefers server messages and joins validation errors', () => {
    assert.equal(L.describeError(422, { errors: { file: ['Bad file.'], title: ['Required.'] } }), 'Bad file. Required.');
    assert.equal(L.describeError(409, { message: 'Aisyah is editing this workbook.' }), 'Aisyah is editing this workbook.');
    assert.match(L.describeError(0), /could not be reached/);
    assert.match(L.describeError(423), /scanned/);
});

test('workbookState decides what the pane offers', () => {
    const stamp = { AudiraDocument: 'd', AudiraVersion: 'v1', AudiraVersionNo: '1' };
    const status = (over) => Object.assign({
        engagement: { locked: false },
        permissions: { canEditWorkbooks: true },
        document: { version: { id: 'v1', number: 1 }, checkout: null },
    }, over);
    assert.equal(L.workbookState(null, null).kind, 'unlinked');
    assert.equal(L.workbookState(stamp, status()).kind, 'not_checked_out');
    assert.equal(L.workbookState(stamp, status({ document: { version: { id: 'v1', number: 1 }, checkout: { mine: true, expires_at: 'x' } } })).kind, 'editing');
    assert.equal(L.workbookState(stamp, status({ document: { version: { id: 'v1', number: 1 }, checkout: { mine: false, holder: 'Aisyah' } } })).holder, 'Aisyah');
    const stale = L.workbookState(stamp, status({ document: { version: { id: 'v2', number: 2 }, checkout: null } }));
    assert.deepEqual(stale, { kind: 'stale', current: 2, opened: 1 });
    assert.equal(L.workbookState(stamp, status({ permissions: { canEditWorkbooks: false } })).kind, 'read_only');
    assert.equal(L.workbookState(stamp, status({ engagement: { locked: true } })).kind, 'locked');
});

test('invalidationLines lists sign-offs a save would void', () => {
    assert.deepEqual(L.invalidationLines([{ reference: 'F2', active_signoffs: [{ role: 'preparer', by: 'Ali' }, { role: 'reviewer', by: 'Mei' }] }]),
        ['F2 — preparer (Ali)', 'F2 — reviewer (Mei)']);
    assert.deepEqual(L.invalidationLines(undefined), []);
});

test('safeFileName forces a clean .xlsx name', () => {
    assert.equal(L.safeFileName('AR/ageing: FY2026'), 'AR ageing FY2026.xlsx');
    assert.equal(L.safeFileName('lead.xlsm'), 'lead.xlsx');
    assert.equal(L.safeFileName('Lead.XLSX'), 'Lead.XLSX');
    assert.equal(L.safeFileName(''), 'workbook.xlsx');
    assert.equal(L.safeFileName('Rev. analysis'), 'Rev. analysis.xlsx');
});

test('signoffActions follows the three-level flow and segregation', () => {
    const all = { canPrepare: true, canReview: true, canFinalReview: true, canReturn: true };
    assert.deepEqual(L.signoffActions({ status: 'draft', signoffs: [] }, all), { sign: [{ role: 'preparer', label: 'Mark as prepared' }], canReturn: false });
    // The preparer cannot review or return their own paper.
    const prepByMe = { status: 'prepared', signoffs: [{ role: 'preparer', by_me: true }] };
    assert.deepEqual(L.signoffActions(prepByMe, all), { sign: [], canReturn: false });
    const prepared = { status: 'prepared', signoffs: [{ role: 'preparer', by_me: false }] };
    assert.equal(L.signoffActions(prepared, all).sign[0].role, 'reviewer');
    assert.equal(L.signoffActions(prepared, all).canReturn, true);
    // The reviewer cannot also do the final review.
    const reviewedByMe = { status: 'reviewed', signoffs: [{ role: 'preparer', by_me: false }, { role: 'reviewer', by_me: true }] };
    assert.deepEqual(L.signoffActions(reviewedByMe, all).sign, []);
    const reviewed = { status: 'reviewed', signoffs: [{ role: 'preparer', by_me: false }, { role: 'reviewer', by_me: false }] };
    assert.equal(L.signoffActions(reviewed, all).sign[0].role, 'final_reviewer');
    assert.deepEqual(L.signoffActions(reviewed, { canFinalReview: false }).sign, []);
    assert.equal(L.signoffActions({ status: 'final_reviewed', signoffs: [] }, all).canReturn, true);
});

test('signoffLadder lists the three levels in order', () => {
    const l = L.signoffLadder([{ role: 'reviewer', by: 'Mei', at: 'x' }, { role: 'preparer', by: 'Ali', at: 'y' }]);
    assert.deepEqual(l.map((x) => [x.role, x.by]), [['preparer', 'Ali'], ['reviewer', 'Mei'], ['final_reviewer', null]]);
});

test('ribbonEnabled greys out buttons that do not apply', () => {
    const ids = Object.values(L.RIBBON).flat();
    assert.ok(ids.every((id) => L.ribbonEnabled({ signedIn: false })[id] === false), 'everything off when signed out');

    const paper = (status, signoffs, perms) => ({ working_paper: { status, signoffs }, permissions: perms });
    const manager = { canReview: true, canReturn: true, canRaiseNotes: true, canCoach: true };
    const on = L.ribbonEnabled({ signedIn: true, paper: paper('prepared', [{ role: 'preparer', by_me: false }], manager), workbook: { kind: 'not_checked_out' } });
    assert.equal(on['Audira.Reviewed'], true);
    assert.equal(on['Audira.Prepared'], false);
    assert.equal(on['Audira.Final'], false);
    assert.equal(on['Audira.Return'], true);
    assert.equal(on['Audira.Coaching'], true);
    assert.equal(on['Audira.Save'], true);
    assert.equal(on['Audira.Release'], false);

    const staff = { canPrepare: true, canEdit: true };
    const s = L.ribbonEnabled({ signedIn: true, paper: paper('draft', [], staff), workbook: { kind: 'editing' } });
    assert.deepEqual([s['Audira.Prepared'], s['Audira.Reviewed'], s['Audira.Return'], s['Audira.Coaching'], s['Audira.Release']], [true, false, false, false, true]);
    assert.equal(L.ribbonEnabled({ signedIn: true, paper: null, workbook: { kind: 'stale' } })['Audira.Save'], false);
});

test('ribbonUpdate builds the Office.ribbon.requestUpdate payload', () => {
    const p = L.ribbonUpdate({ 'Audira.Prepared': true });
    assert.equal(p.tabs[0].id, 'Audira.Tab');
    const signoff = p.tabs[0].groups.find((g) => g.id === 'Audira.Signoff');
    assert.deepEqual(signoff.controls[0], { id: 'Audira.Prepared', enabled: true });
    assert.equal(signoff.controls[1].enabled, false);
});
