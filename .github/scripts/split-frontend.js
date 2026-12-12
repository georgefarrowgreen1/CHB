// Compile on-demand classic scripts without a transpiler or a module runtime.
// Only async boundaries can defer a call. Move synchronous helpers solely if
// every reference is inside that feature. The original files still run as-is.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const root = path.resolve(process.argv[2]);
const read = (name) => fs.readFileSync(path.join(root, name), 'utf8');
if (!read('app.js').includes('function chbFeature(')) process.exit(0); // rollback to an earlier build
const ts = require(require.resolve('typescript', { paths: [root, __dirname, ...(module.paths || [])] }));
const parse = (file, code) => {
    const ast = ts.createSourceFile(file, code, ts.ScriptTarget.Latest, true, ts.ScriptKind.JS);
    if (ast.parseDiagnostics.length) throw new Error('Could not parse ' + file);
    return ast;
};
const sources = Object.fromEntries(['app.js', 'admin.js', 'admin-status.js', 'guest-app.js'].map((file) => [file, read(file)]));
const groups = {
    'app.js': {
        checkout: /^(pay(TurnOff|UpdateCard|CheckAgain|Beat|CardAttach|WithToken)|openPayView|submitPayment)$/,
        chat: /^(loadChat|chatPoll|chatUploadImage|chatAvailRun|sendChat)$/,
        'owner-payments': /^refundPayment$/,
        'owner-website': /^(accomSavePhotos|accomMovePhoto|accomRemovePhoto|loadGuestPhotosAdmin|moderatePhoto|savePropertyImages)$/,
        'guest-stays': /^ga(StaysLoad|OpenStay|OpenStays)$/,
    },
    'admin.js': {
        calendar: /^(cal(Load|Sync|Copy|Link|Field|Remove)|settingsOpenCalendar|copyIcal|loadCalendarSync|saveSyncFeeds|runSync|openBlockDates|prApply|prSetShortFee|prBackToUsual)/,
        bookings: /^(openBookingHub|openEnquiryHub|cancelBooking|approveEnquiry|declineEnquiry|undoDeclineEnquiry|setEnquiry|enquiryTerms|restoreDeclined|hubRefund|openArrivalReview|gbSave|gbRemove)/,
        payments: /^(pm[A-Z]|openAccounts|addExpense|repeatExpense|deleteExpense|returnDeposit|renderMoneyFeed|downloadYearStatement|recordPayment|requestPayment|editPaymentPlan|sendPaymentReminder|keepDeposit|captureHold|releaseHold|recordSquareOrphan|splitLoad)/,
        inbox: /^(openInbox|inboxTab|ib[A-Z]|loadAdminMessages|markAllMessagesRead|gc[A-Z]|loadMailbox|mailbox[A-Z]|mbx[A-Z]|cmpDeliver|composeRenderPreview|previewComposedEmail|loadBookingEmailLogs)/,
        guests: /^(loadGuestList|gst[A-Z]|loadWaitlist|loadNewsletter|sendBroadcast|notifyWaitlist|deleteWaitlist|saveLeadRating|setLeadStatus|deleteLead|loadLeadModeration)/,
        analytics: /^(loadAnalytics|sendWeeklyEmailNow)$/,
        website: /^(saveHostText|contentEditSave|accom[A-Z]|acw[A-Z]|acr[A-Z]|saveOccupancy|saveFaqs|saveWelcome|loadGuestReviewModeration|setReviewStatus|deleteGuestReview|loadExperiencesAdmin|exp[A-Z]|refreshHeroStatus|optimizeHeroNow|saveSeasonGrid|saveGoogleReviewUrl|addAccommodation|archiveAccommodation|restoreAccommodation|setAccommodationPrivate)/,
        settings: /^(openSettings|loadDiagnostics|runSelfRepair|runMigrations|runFilesBackupNow|verifyBackupNow|saveBackupPass|runBackupNow|refreshBackupStatus|saveSmsSettings|sendSmsTest|saveApiKey|saveBacsDetails|saveSquareLocation|saveNotifyPref|saveDepositPct|diagnoseReplyEmail|addNotifyEmail|removeNotifyEmail|oaPeople|oaPerson|oaPerm|oaTwoStep|oaMeEdit|oaEdit|oaSplit|oaRole|oaPw|oaDev|oaPhoto|renderSms|loadPeople|sendSampleEmails|sendTestEmail)/,
        search: /^(cmdkAct|cmdkSemanticHistory|chbHistoryIndexBuild|chbEncLoad|cmdkFieldSave|cmdkApplyPriceOverride|chbBulkRun|chbBulkConfirm)$/,
    },
};
// These presentation helpers have synchronous callers in the owner UI only.
const owner = new Set(['paymentStatusLabel', 'payDirPill', 'payIsWait', 'payEta', 'paymentStatusMeta', 'hubLedgerRowHtml']);
const adminExtras = [];
const functions = new Map();
const refs = new Map();
const roots = new Map();
for (const [file, code] of Object.entries(sources)) {
    const ast = parse(file, code);
    for (const node of ast.statements) {
        let caller = null;
        if (groups[file] && ts.isFunctionDeclaration(node) && node.name && node.name.text !== 'chbReducedMotion') {
            caller = node.name.text;
            if (functions.has(caller)) throw new Error('Duplicate function ' + caller);
            functions.set(caller, { file, node, ast });
            if (node.modifiers?.some((m) => m.kind === ts.SyntaxKind.AsyncKeyword)) {
                for (const [key, re] of Object.entries(groups[file])) {
                    if (re.test(caller)) {
                        roots.set(caller, key);
                        break;
                    }
                }
            }
        }
        const visit = (n) => {
            if (ts.isIdentifier(n) && n !== node.name || ts.isStringLiteral(n)) {
                if (!refs.has(n.text)) refs.set(n.text, new Set());
                refs.get(n.text).add(caller);
            }
            ts.forEachChild(n, visit);
        };
        visit(node);
    }
}
for (const name of owner) {
    const deps = refs.get(name) || [];
    for (const caller of deps) {
        if (!caller || (functions.get(caller)?.file === 'app.js' && !owner.has(caller))) {
            throw new Error('Owner-only helper referenced in public code: ' + name);
        }
    }
}
const assignment = new Map(roots);
let changed = true;
while (changed) {
    changed = false;
    for (const [name, f] of functions) {
        if (assignment.has(name) || owner.has(name)) continue;
        const callers = [...(refs.get(name) || [])].filter((c) => c !== name);
        const group = assignment.get(callers[0]);
        if (!group || !callers.every((c) => assignment.get(c) === group && functions.get(c).file === f.file)) continue;
        assignment.set(name, group);
        changed = true;
    }
}
const edits = { 'app.js': [], 'admin.js': [] };
for (const [file, features] of Object.entries(groups)) {
    for (const key of Object.keys(features)) {
        const names = [...assignment.keys()].filter((n) => assignment.get(n) === key && functions.get(n).file === file);
        if (!names.length) throw new Error('Empty feature ' + key);
        const exports = names.filter((n) => roots.has(n));
        const body = names.map((name) => functions.get(name).node.getText()).join('\n');
        // Once loaded, classic-script declarations replace their async stubs.
        // A captured reference to an earlier stub still resolves via the map.
        const content = body + '\nchbFeatureExports.set("CHB_ASSET_URL", {' + exports.join(',') + '});\n';
        const hash = crypto.createHash('sha256').update(content).digest('hex').slice(0, 20);
        const url = 'assets/releases/' + hash + '/' + key + '.js';
        const code = content.replace('CHB_ASSET_URL', url);
        parse(url, code);
        fs.mkdirSync(path.dirname(path.join(root, url)), { recursive: true });
        fs.writeFileSync(path.join(root, url), code);
        for (const name of names) {
            const { node } = functions.get(name);
            const stub = roots.has(name) ? 'async function ' + name + '(){return chbFeature("' + url + '","' + name + '",this,arguments)}' : '';
            edits[file].push([node, stub]);
        }
        console.log(key, names.length, 'functions', Buffer.byteLength(code), 'bytes');
    }
}
for (const name of owner) {
    const { node } = functions.get(name);
    adminExtras.push(node.getText());
    edits['app.js'].push([node, '']);
}
for (const [file, changes] of Object.entries(edits)) {
    let code = sources[file];
    for (const [node, replacement] of changes.sort(([a], [b]) => b.pos - a.pos)) {
        const lines = node.getText().split('\n').length - 1;
        code = code.slice(0, node.getStart()) + replacement + '\n'.repeat(lines) + code.slice(node.end);
    }
    if (file === 'admin.js') code += '\n' + adminExtras.join('\n') + '\n';
    parse(file, code);
    console.log(file, Buffer.byteLength(sources[file]), '→', Buffer.byteLength(code));
    fs.writeFileSync(path.join(root, file), code);
}
