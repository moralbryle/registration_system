<?php $portal_part = $portal_part ?? 'all'; ?>
<?php if ($portal_part !== 'rest'): ?>
    <div class="box">
        <h3>Register for a Workshop</h3>
        <form method="POST">
            <?= csrf_field() ?>
            <label>Choose Workshop</label>
            <select name="workshop_id" required>
                <option value="">-- Select a Workshop --</option>
                <?php foreach ($catalog as $w):
                    // Only open workshops: not cancelled, not done, and the date has not passed.
                    if (in_array($w['status'], ['Cancelled', 'Done'], true) || $w['event_date'] < date('Y-m-d')) { continue; }
                    $open  = $w['max_slots'] - $w['taken'];
                    $price = $w['fee'] > 0 ? "₱" . number_format($w['fee'], 2) : "FREE";
                    $slots = $open > 0 ? "$open slots left" : "Full - waitlist";
                ?>
                    <option value="<?= $w['id'] ?>"><?= e($w['title']) ?> (<?= $price ?> - <?= $slots ?>)</option>
                <?php endforeach; ?>
            </select>
            <button type="submit" name="register_workshop" class="btn-green">Confirm Registration</button>
        </form>
    </div>

<?php endif; ?>
<?php if ($portal_part !== 'register'): ?>
    <div class="box">
        <h3>My Registrations</h3>
        <table>
            <tr>
                <th>Workshop</th>
                <th>Date & Venue</th>
                <th>Status</th>
                <th>Payment</th>
                <th>Certificate</th>
                <th>Action</th>
            </tr>
            <?php if (!$my_regs): ?>
                <tr><td colspan="6" class="center">No registrations yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($my_regs as $r): ?>
            <tr>
                <td>
                    <strong><?= e($r['title']) ?></strong><br>
                    <small>Fee: ₱<?= number_format($r['fee'], 2) ?></small>
                </td>
                <td>
                    <?php if ($r['rescheduled_date']): ?>
                        <s><?= e($r['original_date']) ?></s> &rarr; <strong><?= e(fmt_schedule($r['rescheduled_date'])) ?></strong><br>
                    <?php else: ?>
                        <?= e(fmt_schedule($r['event_date'], $r['event_time'])) ?><br>
                    <?php endif; ?>
                    <small><?= e($r['venue_name']) ?><br><?= e($r['building']) ?>, <?= e($r['floor']) ?>, <?= e($r['room']) ?></small>
                </td>
                <td>
                    <span class="badge <?= status_class($r['status']) ?>"><?= e($r['status']) ?></span>
                    <?php if ($r['ws_status'] === 'Cancelled'): ?><br><small>This workshop was cancelled</small>
                    <?php elseif ($r['ws_status'] === 'Done'): ?><br><small>Workshop done</small>
                    <?php elseif ($r['status'] === 'Rescheduled'): ?><br><small>New schedule: <?= e($r['rescheduled_date'] ? fmt_schedule($r['rescheduled_date']) : fmt_schedule($r['event_date'], $r['event_time'])) ?></small><?php endif; ?>
                </td>
                <td>
                    <?php if ($r['payment_status'] === 'Paid'): ?>
                        <span class="badge badge-paid">Paid</span><br>
                        <small><?= e($r['payment_method']) ?> (<?= e($r['reference_number']) ?>)</small>
                    <?php elseif ($r['payment_status'] === 'Pending' && is_active($r['status'])): ?>
                        <span class="badge badge-pending">Pending verification</span><br>
                        <small><?= e($r['payment_method']) ?> (<?= e($r['reference_number']) ?>)</small><br>
                        <small>Waiting for the admin to verify your payment</small>
                    <?php elseif (is_active($r['status'])): ?>
                        <span class="badge badge-unpaid">Unpaid</span><br>
                        <button type="button" class="btn-blue" data-id="<?= $r['reg_id'] ?>" data-title="<?= e($r['title']) ?>" data-amount="<?= number_format($r['fee'], 2) ?>" onclick="openPayBox(this)">Pay Now</button>
                    <?php elseif ($r['status'] === 'Waitlisted'): ?>
                        <small>Payment opens once a slot is available</small>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (certificate_ready($r['status'], $r['payment_status'], $r['event_date'], $r['attended'])): ?>
                        <a href="certificate.php?id=<?= $r['reg_id'] ?>" target="_blank" class="btn-blue">View Certificate</a>
                    <?php elseif (is_active($r['status']) && $r['payment_status'] === 'Paid' && $r['event_date'] > date('Y-m-d')): ?>
                        <small>Available after the workshop (<?= e($r['event_date']) ?>) once attendance is verified</small>
                    <?php elseif (is_active($r['status']) && $r['payment_status'] === 'Paid'): ?>
                        <small>Waiting for admin to verify your attendance</small>
                    <?php else: ?>
                        <small>Not available</small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($r['status'] !== 'Cancelled' && $r['ws_status'] !== 'Done'): ?>
                        <form method="POST" class="inline" onsubmit="return confirm('Cancel this registration?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="cancel_id" value="<?= $r['reg_id'] ?>">
                            <button type="submit" class="btn-red">Cancel</button>
                        </form>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <div class="box">
        <h3>Available Workshops</h3>
        <table>
            <tr>
                <th>Title</th>
                <th>Instructor</th>
                <th>Venue</th>
                <th>Date</th>
                <th>Fee</th>
                <th>Slots</th>
            </tr>
            <?php foreach ($catalog as $w): ?>
            <tr>
                <td>
                    <strong><?= e($w['title']) ?></strong>
                    <?php if ($w['status'] !== 'Confirmed'): ?><span class="badge <?= status_class($w['status']) ?>"><?= e($w['status']) ?></span><?php endif; ?><br>
                    <small><?= e($w['category']) ?> - <?= e($w['description']) ?></small>
                </td>
                <td><?= e($w['instructor']) ?></td>
                <td>
                    <?= e($w['venue_name']) ?><br>
                    <small><?= e($w['building']) ?>, <?= e($w['floor']) ?>, <?= e($w['room']) ?></small>
                </td>
                <td><?= e(fmt_schedule($w['event_date'], $w['event_time'])) ?></td>
                <td><?= $w['fee'] > 0 ? "₱" . number_format($w['fee'], 2) : "FREE" ?></td>
                <td><?= (in_array($w['status'], ['Cancelled', 'Done'], true) || $w['event_date'] < date('Y-m-d'))
                        ? '<small>Closed</small>' : max(0, $w['max_slots'] - $w['taken']) . ' / ' . $w['max_slots'] ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
<div id="payBox" class="modal">
    <div class="modal-content">
        <h3>Pay Workshop Fee</h3>
        <p>Workshop: <strong id="payTitle"></strong></p>
        <p>Amount to Pay: <strong>₱<span id="payAmount"></span></strong></p>

        <?php if (online_payments_enabled()): ?>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="reg_id" class="pay-reg-id">
            <button type="submit" name="pay_online" value="1" class="btn-green pay-online-btn">Pay Online &mdash; GCash, Maya or Card</button>
            <?php if (payment_demo_enabled()): ?>
                <p class="pay-online-note">You'll go to the payment page. Your registration is marked Paid automatically &mdash; no need to wait for the admin.</p>
            <?php else: ?>
                <p class="pay-online-note">You'll go to PayMongo's secure checkout page. Your payment is confirmed automatically &mdash; no need to wait for the admin.</p>
            <?php endif; ?>
        </form>

        <div class="pay-divider"><span>or pay in cash</span></div>

        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="reg_id" class="pay-reg-id">
            <input type="hidden" name="payment_method" value="Cash">
            <div class="msg-success pay-details"><strong>Pay in Person at:</strong><br>Cashier / Registrar Window<br>Admin Building, Ground Floor (Mon&ndash;Fri, 8:00 AM &ndash; 5:00 PM)</div>
            <label>Official Receipt (OR) Number</label>
            <input type="text" name="reference_number" placeholder="Enter the OR number from the cashier" required>
            <button type="submit" name="submit_payment" class="btn-blue btn-full">Submit Cash Payment</button>
            <button type="button" class="btn-red btn-full" onclick="closePayBox()">Close</button>
        </form>
        <?php else: ?>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="reg_id" id="payRegId" class="pay-reg-id">

            <label>Payment Method</label>
            <select name="payment_method" id="payMethod" onchange="showPaymentInfo()" required>
                <option value="GCash">GCash</option>
                <option value="Bank Transfer">Bank Transfer</option>
                <option value="Cash">Cash (On-Site)</option>
            </select>

            <div id="payDetails" class="msg-success pay-details"></div>

            <label>Reference / Receipt Number</label>
            <input type="text" name="reference_number" placeholder="Enter reference or OR number" required>

            <button type="submit" name="submit_payment" class="btn-green">Submit Payment</button>
            <button type="button" class="btn-red btn-full" onclick="closePayBox()">Close</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<script>
var paymentInfo = {
    'GCash': "<strong>Send GCash Payment to:</strong><br>Account Name: Workshop Secretariat<br>GCash Number: <strong>0917-555-0199</strong>",
    'Bank Transfer': "<strong>Deposit / Transfer to:</strong><br>Bank: BDO Unibank<br>Account Name: Workshop Secretariat<br>Account Number: <strong>0045-8821-9012</strong>",
    'Cash': "<strong>Pay in Person at:</strong><br>Cashier / Registrar Window<br>Admin Building, Ground Floor (Mon–Fri, 8:00 AM – 5:00 PM)"
};

function openPayBox(btn) {
    document.querySelectorAll('.pay-reg-id').forEach(function (el) { el.value = btn.dataset.id; });
    document.getElementById('payTitle').innerText = btn.dataset.title;
    document.getElementById('payAmount').innerText = btn.dataset.amount;
    if (document.getElementById('payMethod')) {
        document.getElementById('payMethod').value = 'GCash';
        showPaymentInfo();
    }
    document.getElementById('payBox').style.display = 'flex';
}

function closePayBox() {
    document.getElementById('payBox').style.display = 'none';
}

function showPaymentInfo() {
    document.getElementById('payDetails').innerHTML = paymentInfo[document.getElementById('payMethod').value];
}
</script>
<?php endif; ?>
