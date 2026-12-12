<?php
// Booking payment, deposit and ledger rules. No route dispatch on include.
// Reconcile a deposit amount against a chosen status + total. Returns float or null(invalid).
// $withDeposit: the agreed damages deposit when the owner says they collected it
// in cash/bank alongside the rental (the cash rail's version of pay.php bundling
// it into the first card payment). Only ever added on 'paid' — the one state
// where "everything, including the deposit" is unambiguous — and only the exact
// agreed figure, never an arbitrary overpayment. Before this there was NO way to
// record a cash-collected deposit at all: 'paid' clamped to the rental total and
// a deposit-inclusive partial was refused, so the £50 in the drawer was invisible
// to the deposits-to-return queue, the duties list and the return flow — while
// every DISPLAY of the state was already consistent (displayGrand, the
// confirmation, damages_collected all read paid-above-rental as the deposit).
function reconcile_deposit($status, $total, $currentDep, $proposedDep, $withDeposit = 0.0)
{
    if ($status === 'paid') {
        return round($total + max(0.0, (float) $withDeposit), 2);
    }
    if ($status === 'unpaid') {
        return 0.0;
    }
    // 'deposit' — needs a partial amount strictly between 0 and total
    $dep = $proposedDep !== null ? (float) $proposedDep : (float) $currentDep;
    if ($dep <= 0 || $dep >= $total) {
        return null;
    }
    return round($dep, 2);
}
function snapshot_fields($rate, $b, $depositOverride = null)
{
    $p = price_breakdown($rate, $b['adults'], $b['children'], $b['check_in'], $b['check_out'], $depositOverride);
    return [
        'agreed_total' => $p['total'],
        'agreed_per_night' => $p['perNight'],
        'agreed_nights' => $p['nights'],
        'agreed_nightly' => $p['nightly'],
        // booking_fee column is repurposed to store the refundable damages deposit
        'agreed_booking_fee' => $p['damagesDeposit'],
        'agreed_txn_pct' => $p['transactionPct'],
        'agreed_txn_fee' => $p['txFee'],
        'agreed_on' => date('Y-m-d'),
    ];
}

// ---- Square refund + ledger helpers (shared by refund / return_deposit / cancel) ----
// Insert a payments ledger row, tolerating an un-migrated schema (no note/snapshot cols).
function insert_payment_row($bookingId, $sqId, $kind, $amount, $status, $gName, $gProp, $note)
{
    try {
        // A manual receipt has a unique new reference. Any failure to
        // insert it must abort the enclosing balance update.
        $insert = $kind === 'manual' && db()->inTransaction() ? 'INSERT' : 'INSERT IGNORE';
        db()
            ->prepare(
                $insert . ' INTO payments (booking_id, square_payment_id, kind, amount, status, guest_name, prop_key, note, created_at)
                       VALUES (?,?,?,?,?,?,?,?,NOW())',
            )
            ->execute([$bookingId, $sqId, $kind, $amount, payment_status_norm($status), $gName, $gProp, $note !== '' ? $note : null]);
    } catch (\Throwable $e) {
        if (db()->inTransaction()) {
            throw $e;
        }
        try {
            db()
                ->prepare(
                    'INSERT IGNORE INTO payments (booking_id, square_payment_id, kind, amount, status, created_at) VALUES (?,?,?,?,?,NOW())',
                )
                ->execute([$bookingId, $sqId, $kind, $amount, payment_status_norm($status)]);
        } catch (\Throwable $e2) {
            // A money movement that the ledger could not record must never be
            // silent — the owner reconciles from this ledger.
            try {
                log_activity('payment', 'ledger.write_fail', 'Payments ledger write FAILED — ' . $kind . ' £' . number_format((float) $amount, 2) . ' (booking #' . (int) $bookingId . ')', [
                    'actor' => 'system',
                    'severity' => 'action',
                    'meta' => ['detail' => mb_substr($e2->getMessage(), 0, 160)],
                ]);
            } catch (\Throwable $e3) {
            }
        }
    }
}
// The rental money on the ledger for a booking: card charges and hand-recorded rows
// in, rental refunds out — the same rows the books date income by.
function ledger_rental_net(int $bookingId): float
{
    try {
        $q = db()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN (kind IN ('deposit','balance') AND UPPER(status) IN ('COMPLETED','APPROVED','CAPTURED')) OR (kind = 'manual' AND UPPER(status) = 'MANUAL') THEN amount ELSE 0 END),0)
                  - COALESCE(SUM(CASE WHEN kind = 'refund' AND (status IS NULL OR UPPER(status) NOT IN ('FAILED','REJECTED')) THEN amount ELSE 0 END),0)
               FROM payments WHERE booking_id = ?",
        );
        $q->execute([$bookingId]);
        return round((float) $q->fetchColumn(), 2);
    } catch (\Throwable $e) {
        if (db()->inTransaction()) {
            throw $e;
        }
        return 0.0;
    }
}
// One hand-recorded receipt on the ledger, dated the day the money arrived (the books
// read income by these dates). Propagate errors during a transaction.
function insert_manual_row(int $bookingId, float $amount, string $date, array $b, string $method): void
{
    try {
        $mid = 'manual-' . bin2hex(random_bytes(8));
        insert_payment_row($bookingId, $mid, 'manual', round($amount, 2), 'MANUAL', $b['name'] ?? '', $b['prop_key'] ?? '', $method);
        db()->prepare('UPDATE payments SET created_at = ? WHERE square_payment_id = ?')->execute([$date . ' 12:00:00', $mid]);
    } catch (\Throwable $e) {
        if (db()->inTransaction()) {
            throw $e;
        }
    }
}
// A completed Square charge (deposit/balance) for a booking large enough to refund $need.
function find_charge_for_refund($bookingId, $need)
{
    try {
        $s = db()->prepare("SELECT square_payment_id, amount FROM payments
            WHERE booking_id = ? AND kind IN ('deposit','balance') AND UPPER(status) IN ('COMPLETED','APPROVED')
            ORDER BY amount DESC");
        $s->execute([$bookingId]);
        foreach ($s->fetchAll() as $r) {
            if ((float) $r['amount'] + 0.001 >= $need) {
                return $r['square_payment_id'];
            }
        }
    } catch (\Throwable $e) {
    }
    return null;
}
// Issue a Square refund against $sqId and record a ledger row of $kind. Returns
// ['ok'=>bool,'status'=>..,'error'=>..]. $kind is 'refund' or 'damages_return'.
function record_square_refund($bookingId, $sqId, $amount, $kind, $note, $gName, $gProp)
{
    // DETERMINISTIC idempotency key: a retry after a mid-operation crash (Square
    // succeeded, ledger row lost) reuses the same key, so Square returns the
    // original refund instead of paying out twice. The refunded-so-far ledger
    // sum keeps the key stable across retries of the SAME intent but distinct
    // for a genuine second refund of the same amount later.
    $priorCents = 0;
    try {
        $q = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE booking_id = ? AND kind = ?');
        $q->execute([(int) $bookingId, $kind]);
        $priorCents = (int) round(((float) $q->fetchColumn()) * 100);
    } catch (\Throwable $e) {
    }
    $idemKey = 'chb-r-' . (int) $bookingId . '-' . substr(hash('sha256', $sqId), 0, 8) . '-' . (int) round($amount * 100) . '-' . ($kind === 'damages_return' ? 'd' : 'r') . '-' . $priorCents;
    $res = square_api('POST', '/v2/refunds', [
        'idempotency_key' => $idemKey,
        'payment_id' => $sqId,
        'amount_money' => ['amount' => (int) round($amount * 100), 'currency' => 'GBP'],
        'reason' =>
            $note !== ''
                ? mb_substr($note, 0, 190)
                : ($kind === 'damages_return'
                    ? 'Damage deposit return'
                    : 'Booking refund'),
    ]);
    $refund = $res['body']['refund'] ?? null;
    $ok =
        in_array($res['status'], [200, 201], true) &&
        $refund &&
        in_array($refund['status'] ?? '', ['PENDING', 'COMPLETED', 'APPROVED'], true);
    if (!$ok) {
        return ['ok' => false, 'error' => $res['body']['errors'][0]['detail'] ?? 'Refund failed at Square.'];
    }
    insert_payment_row($bookingId, (string) $refund['id'], $kind, $amount, $refund['status'], $gName, $gProp, $note);
    return ['ok' => true, 'status' => $refund['status'], 'refund_id' => (string) $refund['id']];
}
// reconcile_pending_refunds() + reconcile_missing_fees() moved to the shared
// payments-reconcile.php (required at the top of this file) so cron.php can run
// the same settlement back-fill daily, not only on the recent_payments view.

// Re-derive the booking's rental payment status from the ledger (charges − rental
// refunds). NOTE: 'damages_return' is deliberately excluded — returning a held
// deposit must never make a booking look unpaid.
function reconcile_booking_payment($bookingId, $b = null, $refundJustIssued = 0)
{
    if ($b === null) {
        $b = booking_by_id($bookingId);
    }
    $total = $b && $b['agreed_total'] !== null ? booking_agreed_total($b) : 0.0;
    $ledgerNet = booking_ledger_net($bookingId);
    // The booking's recorded deposit_paid can include MANUALLY entered cash/bank
    // payments that have NO ledger rows (set_payment). Recomputing paid purely from
    // the ledger would wipe that money the moment a card refund is issued. A refund
    // reduces paid by exactly the refunded amount, so floor the figure at
    // priorPaid − thisRefund; the ledger net is only used when it's HIGHER (a card
    // payment that settled). With no refund passed, paid never drops.
    $prior = round((float) ($b['deposit_paid'] ?? 0), 2);
    $paid = round(max(0, max($ledgerNet, $prior - (float) $refundJustIssued)), 2);
    if ($total > 0) {
        // The cap allows the CASH-collected damages deposit on top of the rental
        // (hold_status 'none' — the card rail records its deposit on hold_*, so
        // its cap stays the rental). Without the headroom, the first card event
        // on a booking whose owner had recorded rental + deposit clamped
        // deposit_paid back to the rental — silently erasing the deposit from
        // the deposits-to-return queue it had just joined.
        $cap =
            ($b['hold_status'] ?? 'none') === 'none'
                ? round($total + max(0.0, (float) ($b['agreed_booking_fee'] ?? 0)), 2)
                : $total;
        $paid = min($cap, $paid);
    }
    $status = derive_payment_status($total, $paid);
    // Do NOT restamp payment_date on a refund — accounts.php allocates the WHOLE
    // booking's income to the year of payment_date, so moving it to the refund date
    // would shift all its income into the wrong UK tax year. And do NOT advance it
    // on an increase either: card money is dated by its own ledger row, while
    // payment_date is the only date the manual cash/bank remainder carries, so
    // advancing it moved earlier manual income forward (the pay.php fix, mirrored).
    // Stamp today only when no date is recorded yet; keep an existing one; null at zero.
    $existingDate = trim((string) ($b['payment_date'] ?? ''));
    $newDate = $paid <= 0 ? null : ($existingDate !== '' ? $existingDate : date('Y-m-d'));
    db()
        ->prepare('UPDATE bookings SET payment=?, deposit_paid=?, payment_date=? WHERE id=?')
        ->execute([$status, $paid, $newDate, $bookingId]);
    return ['paid' => $paid, 'status' => $status];
}
// Refundable damage deposit actually RECEIVED for a booking (rental paid first).
function damages_collected($b)
{
    $hs = $b['hold_status'] ?? 'none';
    // The full deposit amount is actual money the business now holds and can hand
    // back in two cases: 'charged' (charge-upfront model — taken with the booking)
    // and 'captured' (card-hold model — the authorisation was completed, which
    // inserts a 'damages' ledger row for the full hold_amount). This is keyed on
    // hold_amount — the sum ACTUALLY taken — not agreed_booking_fee, so a deposit
    // that was charged is never stranded even if the per-booking fee reads £0 (a
    // waived deposit that was nonetheless collected). damages_returned() then
    // shrinks this as returns are made, so repeated refunds can't exceed what was taken.
    if ($hs === 'charged' || $hs === 'captured') {
        return round((float) ($b['hold_amount'] ?? ($b['agreed_booking_fee'] ?? 0)), 2);
    }
    // Already settled (refunded to the guest, or kept for damage) → nothing to return.
    if (in_array($hs, ['returned', 'kept'], true)) {
        return 0.0;
    }
    // Uncaptured card-hold states took nothing into the ledger — an authorisation
    // that's still pending, was released, or expired holds no money to hand back.
    if (in_array($hs, ['authorized', 'released', 'expired'], true)) {
        return 0.0;
    }
    // hold_status 'none' (charge-upfront model, deposit bundled into the first
    // payment): the returnable deposit is whatever was paid ABOVE the pure rental,
    // capped at the agreed deposit. A £0/absent agreed deposit → nothing to return.
    $held = (float) ($b['agreed_booking_fee'] ?? 0);
    if ($held <= 0) {
        return 0.0;
    }
    // Pure rental (deposit EXCLUDED) — the same in both eras: legacy folded the
    // deposit into agreed_total, the current model does not. A price override is a
    // deliberate rental figure, so it raises the rental floor. Anything paid ABOVE
    // this is deposit money genuinely sitting in the ledger. Erring low here can
    // only under-return (safe); the old `total - held` over-returned rental income
    // as a phantom deposit for every fully-paid modern booking.
    $rental = booking_rental_price($b);
    $paid = (float) ($b['deposit_paid'] ?? 0);
    return round(max(0.0, min($held, $paid - $rental)), 2);
}
function damages_returned($bookingId)
{
    // Delegates so there is ONE query shape for "what has actually gone back" — the
    // three display sites had drifted into an unfiltered copy of it.
    return damages_returned_map([(int) $bookingId])[(int) $bookingId] ?? 0.0;
}

// Build the email payload from a saved booking row and send the confirmation +
// owner notification. Uses the booking's locked (agreed) figures so the email
// always matches what's on the booking. Never throws — returns the mailer result
// array (or an ['error'=>...] note) so callers can surface it without failing.
// $guestOnly = true suppresses the owner "new booking" notification — used when
// RE-sending after a payment is recorded, so the owner isn't re-pinged each time.
// $deferOwner = true sends the guest copy now (its result is what the UI shows)
// but moves the owner copy to after the response is flushed (mail_after_response).
// WHY A PRICE IS CUSTOM, for the owner only (migration-138). Written on its own,
// after the booking, so an install that has not run the migration still saves the
// booking — the reason is the one thing it loses. Absent = leave it alone; '' clears.
function booking_price_reason_store(int $id, array $in): void
{
    if ($id <= 0 || !array_key_exists('price_reason', $in)) {
        return;
    }
    $why = mb_substr(trim(strip_tags((string) $in['price_reason'])), 0, 40);
    try {
        db()->prepare('UPDATE bookings SET price_reason = ? WHERE id = ?')->execute([$why !== '' ? $why : null, $id]);
    } catch (\Throwable $e) {
    }
}

// send_booking_confirmation() lives in booking-confirm-lib.php so the enquiry
// approval sends the SAME confirmation (plan, invoice and register links).
