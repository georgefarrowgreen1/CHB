<?php
// ============================================================
//  enquiry-actions.php — the approve / decline logic, as functions.
//
//  Extracted verbatim from enquiries.php so the SAME code path serves both
//  the admin inbox (enquiries.php, admin session) and the one-tap links in
//  the owner's notification email (enquiry-action.php, signed token). This
//  is booking-creation code — keep one copy, never fork it.
//
//  Include after db.php + pricing.php. Functions return arrays:
//    ['ok'=>true, ...]  or  ['error'=>'…', 'code'=>4xx]
// ============================================================
if (!function_exists('db')) {
    http_response_code(404);
    exit();
} // library, not an endpoint

// The HMAC that authorises an email action link for one enquiry, one action and ONE
// PERSON. Each copy of the new-enquiry email is built for the person it goes to, and
// only someone who may approve gets the links; enquiry-action.php then asks again
// whether that person still may, because a link outlives a permission. A link from
// before the person was part of it no longer verifies.
function enquiry_action_token($id, $action, $personId)
{
    return hash_hmac('sha256', 'enq-action|' . (int) $id . '|' . $action . '|' . (int) $personId, APP_SECRET);
}
function enquiry_action_url($base, $id, $action, $personId)
{
    return $base . 'enquiry-action.php?id=' . (int) $id . '&a=' . rawurlencode((string) $action) . '&p=' . (int) $personId .
        '&t=' . enquiry_action_token($id, $action, $personId);
}

function enquiry_decline($id)
{
    // SOFT delete — stamp declined_at so the enquiry drops out of every admin
    // list but the row survives for an Undo / restore. (Older databases without
    // the column fall back to a hard delete so decline still works pre-migration.)
    try {
        db()
            ->prepare('UPDATE enquiries SET declined_at = NOW() WHERE id = ?')
            ->execute([(int) $id]);
    } catch (\Throwable $e) {
        db()
            ->prepare('DELETE FROM enquiries WHERE id = ?')
            ->execute([(int) $id]);
    }
    return ['ok' => true];
}

// Undo a decline — clear the timestamp so the enquiry returns to the inbox.
function enquiry_undecline($id)
{
    try {
        db()
            ->prepare('UPDATE enquiries SET declined_at = NULL WHERE id = ?')
            ->execute([(int) $id]);
        return ['ok' => true];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'This enquiry can no longer be restored.'];
    }
}

// Render the confirmation email an approval WOULD send, from the enquiry's data,
// WITHOUT creating the booking or sending anything — so the owner can review it
// before tapping Approve. Mirrors the payload enquiry_approve() builds, captured
// via mail_preview. Returns { ok, subject, html, text } or { ok:false, error }.
function enquiry_confirmation_preview($id, $priceOverride = null)
{
    $id = (int) $id;
    $priceOverride =
        $priceOverride !== null && $priceOverride !== '' && (float) $priceOverride > 0
            ? round((float) $priceOverride, 2)
            : null;
    $stmt = db()->prepare('SELECT * FROM enquiries WHERE id = ?');
    $stmt->execute([$id]);
    $e = $stmt->fetch();
    if (!$e) {
        return ['ok' => false, 'error' => 'Enquiry not found'];
    }
    if (empty($e['email'])) {
        return ['ok' => false, 'error' => 'This enquiry has no email address, so no confirmation would be sent.'];
    }
    $rate = get_rate($e['prop_key']);
    if (!$rate) {
        return ['ok' => false, 'error' => 'Property not found'];
    }
    require_once __DIR__ . '/mailer.php';
    if (!function_exists('mail_preview_start')) {
        return ['ok' => false, 'error' => 'Preview isn’t available on this version.'];
    }
    $p = price_breakdown($rate, $e['adults'], $e['children'], $e['check_in'], $e['check_out']);
    $agreedTotal = $priceOverride !== null ? $priceOverride : $p['total'];
    // A realistic reference for the preview (the real one is minted on approval).
    $nextId = 0;
    try {
        $nextId = (int) db()->query('SELECT COALESCE(MAX(id),0)+1 FROM bookings')->fetchColumn();
    } catch (\Throwable $ex) {
    }
    $ref = 'CHB-' . str_pad(substr(preg_replace('/\D/', '', (string) $nextId), -6), 6, '0', STR_PAD_LEFT);
    mail_preview_start();
    try {
        send_booking_emails([
            'name' => $e['name'],
            'email' => $e['email'],
            'phone' => $e['phone'] ?? '',
            'prop_key' => $e['prop_key'],
            'prop_name' => $rate['name'] ?? $e['prop_key'],
            'address' => $rate['address'] ?? '',
            'check_in' => $e['check_in'],
            'check_out' => $e['check_out'],
            'check_in_time' => $e['check_in_time'] ?? '15:00',
            'check_out_time' => $e['check_out_time'] ?? '10:00',
            'nights' => $p['nights'],
            'per_night' => $p['perNight'],
            'nightly' => $p['nightly'],
            'tx_pct' => $p['transactionPct'],
            'tx_fee' => $p['txFee'],
            'adults' => $e['adults'],
            'children' => $e['children'],
            'total' => $agreedTotal,
            'damages_deposit' => $p['damagesDeposit'] ?? 0,
            'payment' => 'unpaid',
            'ref' => $ref,
            // The preview renders the GUEST copy only. defer_owner still queued the
            // owner's "New booking" email to send after the response, so every
            // preview (even of an approval then cancelled) emailed the owner.
            'skip_owner' => true,
        ]);
    } catch (\Throwable $ex) {
        // fall through to the empty-capture handling below
    }
    $caps = function_exists('mail_preview_take') ? mail_preview_take() : [];
    $pick = null;
    foreach ($caps as $c) {
        if (strcasecmp($c['to'], (string) $e['email']) === 0) {
            $pick = $c;
            break;
        }
    }
    if (!$pick && $caps) {
        $pick = $caps[0];
    }
    if (!$pick) {
        return ['ok' => false, 'error' => 'That confirmation can’t be previewed right now.'];
    }
    return ['ok' => true, 'subject' => $pick['subject'], 'html' => $pick['html'], 'text' => $pick['text']];
}

// $priceOverride: optional agreed total (£) negotiated with the guest — parity
// with the manual Add Booking's "Override total price". Null/blank/≤0 = standard.
// $plan carries the SAME three fields the Add-Booking form and the hub's
// Edit-plan dialog send (deposit_pct | deposit_amount, balance_due_date), and is
// validated by the SAME payment_plan_parse. Approval used to create the booking
// with no plan at all and then immediately email a request derived from the site
// standard — so agreeing 50% with an enquirer meant they received an email for
// 25% before the plan could be set, and the hub then said one thing while the
// guest held an email saying another. The plan is now part of the approval.
function enquiry_approve($id, $priceOverride = null, $plan = [])
{
    $id = (int) $id;
    $priceOverride =
        $priceOverride !== null && $priceOverride !== '' && (float) $priceOverride > 0
            ? round((float) $priceOverride, 2)
            : null;
    $stmt = db()->prepare('SELECT * FROM enquiries WHERE id = ?');
    $stmt->execute([$id]);
    $e = $stmt->fetch();
    if (!$e) {
        return ['error' => 'Enquiry not found', 'code' => 404];
    }
    // Decline is a SOFT delete (declined_at stamped, row kept for Undo) — a stale
    // one-tap Approve link in an old owner email must not book a stay the owner
    // explicitly turned down.
    if (!empty($e['declined_at'])) {
        return ['error' => 'This enquiry was declined — restore it from the Inbox first.', 'code' => 409];
    }
    // What the caller does not carry, the enquiry's STORED terms supply
    // (migration-128). Here, not in the route, so the in-app Approve and the
    // one-tap email link cannot disagree about the agreed price or plan.
    if ($priceOverride === null && isset($e['agreed_price']) && (float) $e['agreed_price'] > 0) {
        $priceOverride = round((float) $e['agreed_price'], 2);
    }
    $plan = is_array($plan) ? $plan : [];
    if (trim((string) ($plan['deposit_pct'] ?? '')) === '' && trim((string) ($plan['deposit_amount'] ?? '')) === ''
        && isset($e['plan_pct']) && $e['plan_pct'] !== null && $e['plan_pct'] !== '') {
        $plan['deposit_pct'] = $e['plan_pct'];
    }
    if (trim((string) ($plan['balance_due_date'] ?? '')) === '' && !empty($e['plan_due'])) {
        $plan['balance_due_date'] = $e['plan_due'];
    }

    $rate = get_rate($e['prop_key']);
    if (!$rate) {
        return ['error' => 'Property not found', 'code' => 404];
    }
    // get_rate() happily returns archived cottages — the public form rejects
    // them, so approval must too (restore the cottage first).
    if (function_exists('prop_is_archived') && prop_is_archived($e['prop_key'])) {
        return ['error' => 'That cottage has been removed from the site — restore it (Manage → Removed cottages) before approving.', 'code' => 400];
    }
    // THE PLAN IS PARSED BEFORE THE LOCK. payment_plan_parse answers a bad plan
    // with json_out(), which EXITS — so parsing it after book_lock() would leave
    // the cottage locked behind a refusal. Same reason bookings.php only fetches
    // a total when a £ amount actually needs capping.
    $planPct = $planAmt = $planDue = null;
    if (is_array($plan) && (trim((string) ($plan['deposit_pct'] ?? '')) !== ''
        || trim((string) ($plan['deposit_amount'] ?? '')) !== ''
        || trim((string) ($plan['balance_due_date'] ?? '')) !== '')) {
        $planTotal = 0.0;
        if (trim((string) ($plan['deposit_amount'] ?? '')) !== '') {
            $pForCap = price_breakdown($rate, $e['adults'], $e['children'], $e['check_in'], $e['check_out']);
            $planTotal = $priceOverride !== null ? $priceOverride : (float) $pForCap['total'];
        }
        [$planPct, $planAmt, $planDue] = payment_plan_parse($plan, (string) $e['check_in'], $planTotal);
    }
    if (!book_lock($e['prop_key'])) {
        // Genuine lock timeout — proceeding would skip the concurrent-approval
        // protection, so refuse rather than risk a double booking.
        return ['error' => 'The calendar is busy with another booking for this cottage — please try again in a moment.', 'code' => 409];
    }
    // Don't approve onto dates that have since been taken (a confirmed booking or an
    // imported Airbnb/Vrbo block).
    if (dates_clash($e['prop_key'], $e['check_in'], $e['check_out'])) {
        book_unlock($e['prop_key']);
        return [
            'error' =>
                'Those dates are no longer available — another booking now overlaps them. Please decline or adjust this enquiry.',
            'code' => 409,
        ];
    }
    $p = price_breakdown($rate, $e['adults'], $e['children'], $e['check_in'], $e['check_out']);
    // Agreed-price parity with the manual add: the override becomes the agreed
    // total AND is stored in price_override, so confirmation emails, the payment
    // request (booking_amount_due) and the money views all follow the same figure.
    $agreedTotal = $priceOverride !== null ? $priceOverride : $p['total'];
    $today = date('Y-m-d');

    try {
        $bookingId = db_transaction(static function () use ($e, $agreedTotal, $p, $today, $priceOverride, $planPct, $planAmt, $planDue, $id) {
            db()
                ->prepare(
                    'INSERT INTO bookings
                (prop_key,name,email,phone,address,postcode,check_in,check_out,check_in_time,check_out_time,adults,children,notes,payment,
                 agreed_total,agreed_per_night,agreed_nights,agreed_nightly,agreed_booking_fee,agreed_txn_pct,agreed_txn_fee,agreed_on,
                 terms_accepted_at,terms_version,sms_opt_in,price_override,no_dogs_at,
                 deposit_pct_override,deposit_amount_override,balance_due_date)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                )
                ->execute([
                    $e['prop_key'],
                    $e['name'],
                    $e['email'],
                    $e['phone'],
                    $e['address'] ?? '',
                    $e['postcode'] ?? '',
                    $e['check_in'],
                    $e['check_out'],
                    $e['check_in_time'],
                    $e['check_out_time'],
                    $e['adults'],
                    $e['children'],
                    $e['message'] ?: 'Approved from enquiry inbox.',
                    'unpaid',
                    $agreedTotal,
                    $p['perNight'],
                    $p['nights'],
                    $p['nightly'],
                    $p['damagesDeposit'],
                    $p['transactionPct'],
                    $p['txFee'],
                    $today,
                    $e['terms_accepted_at'] ?? null,
                    $e['terms_version'] ?? null,
                    $e['sms_opt_in'] ?? 0,
                    $priceOverride,
                    // Approval DELETES the enquiry, so this is the only chance to keep the
                    // declaration — by arrival, when it matters, there would be nowhere left
                    // to look it up.
                    $e['no_dogs_at'] ?? null,
                    // The plan agreed with the enquirer, so the payment request that
                    // goes out moments later is derived from IT and not the site
                    // standard. Nulls = standard, exactly as the Add form stores it.
                    $planPct,
                    $planAmt,
                    $planDue,
                ]);
            $bookingId = db()->lastInsertId();
            $delete = db()->prepare('DELETE FROM enquiries WHERE id = ?');
            $delete->execute([$id]);
            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('This enquiry has already been dealt with.');
            }
            return $bookingId;
        });
    } finally {
        book_unlock($e['prop_key']);
    }

    // A booking was born — record it like the manual-add path does, so the
    // audit trail covers bookings however they're created.
    log_activity(
        'booking',
        'booking.add',
        'Booking created from enquiry — ' .
            ($e['name'] ?? '') .
            ($priceOverride !== null ? ' (agreed price £' . number_format($priceOverride, 2) . ')' : ''),
        [
            'prop_key' => $e['prop_key'] ?? '',
            'entity' => 'booking',
            'entity_id' => (string) $bookingId,
        ],
    );

    // Heads-up (non-blocking): enquiry emails are validated at submit NOW, but
    // older enquiries weren't — flag an undeliverable-looking address so the
    // owner knows the confirmation may not arrive, without blocking approval.
    $emailCheck = null;
    if (!empty($e['email']) && function_exists('email_deliverability')) {
        try {
            $chk = email_deliverability($e['email']);
            if (empty($chk['ok'])) {
                $emailCheck =
                    '“' . $e['email'] . '” may not receive email' .
                    (!empty($chk['suggest']) ? ' — did they mean ' . $chk['suggest'] . '?' : '') .
                    ' Check the address on the booking.';
            }
        } catch (\Throwable $ex) {
        }
    }

    // Send confirmation emails (guest + owner). Wrapped so an email problem
    // never breaks the approval — the booking is already saved above.
    $emailResult = null;
    try {
        require_once __DIR__ . '/mailer.php';
        require_once __DIR__ . '/booking-confirm-lib.php';
        // THE confirmation (booking-confirm-lib.php) — the plan's balance date,
        // the invoice link and the guest-register link ride it. This route used
        // to compose its own payload without them. Owner copy deferred.
        $emailResult = send_booking_confirmation((int) $bookingId, false, true);
    } catch (\Throwable $ex) {
        $emailResult = ['error' => 'Mail step skipped: ' . $ex->getMessage()];
    }
    // Visible in the per-booking email log (the approval's confirmation was
    // previously invisible there — only the manual re-send button logged).
    if (is_array($emailResult) && !empty($emailResult['guest']['ok'])) {
        log_activity('comms', 'email.confirmation', 'Booking confirmation emailed — ' . ($e['name'] ?? ''), [
            'prop_key' => $e['prop_key'] ?? '',
            'entity' => 'booking',
            'entity_id' => (string) $bookingId,
        ]);
    }

    // Best-effort: push the guest "booking confirmed" if they have an account +
    // a subscribed device. Never blocks the approval (no-op without either).
    try {
        require_once __DIR__ . '/webpush.php';
        notify_guest_email(
            $e['email'],
            'Booking confirmed 🎉',
            ($rate['name'] ?? 'Your cottage') . ' · ' . $e['check_in'] . ' to ' . $e['check_out'],
            './?open=stay', // their stay, not the homepage (the guest emails' "Open my booking")
        );
    } catch (\Throwable $ex) {
    }

    // Auto payment request (Square): on approval ask the guest for the deposit
    // (the site's percentage — a fresh approval has no per-booking plan yet) —
    // or, if check-in is already inside the balance window (default 30 days), ask
    // for the full amount upfront. The scheduled job (payments-due.php) chases the
    // balance when it falls due for the staged bookings. Never blocks the approval.
    $paymentRequest = null;
    if (square_enabled() && !empty($e['email'])) {
        try {
            require_once __DIR__ . '/mailer.php';
            $nb = db()->prepare('SELECT * FROM bookings WHERE id = ?');
            $nb->execute([(int) $bookingId]);
            $bk = $nb->fetch();
            if ($bk) {
                // booking_within_balance_window() (pricing.php) IS this calculation,
                // lifted out so bookings.php's request_payment applies the identical
                // rule — it used to trust the client's `kind` and email a deposit
                // request for a booking whose full amount was already due.
                $withinWindow = booking_within_balance_window($bk);
                $kind = booking_payment_kind($bk);
                $paymentRequest = request_booking_payment($bk, $kind);
                if (!empty($paymentRequest['ok'])) {
                    // Visible in the per-booking email log.
                    log_activity('payment', 'payment.request', ucfirst($kind) . ' payment request emailed — ' . ($e['name'] ?? ''), [
                        'prop_key' => $e['prop_key'] ?? '',
                        'entity' => 'booking',
                        'entity_id' => (string) $bookingId,
                    ]);
                }
                // If we asked for everything now, mark the balance as already requested
                // so the scheduled job never double-asks.
                if (!empty($paymentRequest['ok']) && $withinWindow) {
                    try {
                        db()
                            ->prepare('UPDATE bookings SET balance_requested_at = NOW() WHERE id = ?')
                            ->execute([(int) $bookingId]);
                    } catch (\Throwable $e2) {
                    }
                }
                // Deposit asked for now (check-in still far off): record when, so the
                // abandoned-payment recovery in payments-due.php can chase it once if it
                // goes unpaid. Harmless if the column isn't migrated yet.
                if (!empty($paymentRequest['ok']) && !$withinWindow) {
                    try {
                        db()
                            ->prepare('UPDATE bookings SET deposit_requested_at = NOW() WHERE id = ?')
                            ->execute([(int) $bookingId]);
                    } catch (\Throwable $e2) {
                    }
                }
            }
        } catch (\Throwable $ex) {
            $paymentRequest = ['ok' => false, 'error' => $ex->getMessage()];
        }
    }

    return [
        'ok' => true,
        'booking_id' => (int) $bookingId,
        'email' => $emailResult,
        'payment_request' => $paymentRequest,
        // Non-blocking deliverability heads-up (null when the address looks fine).
        'email_check' => $emailCheck,
    ];
}
