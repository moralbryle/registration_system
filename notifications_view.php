<?php
// Participant notifications: bell with unread count, announcements for unread notices,
// and a popup shown once right after logging in. Used by index.php.
$notifs = rows("SELECT n.id, n.type, n.subject, n.message, n.is_read, n.created_at, w.title
                FROM notifications n JOIN workshops w ON w.id = n.workshop_id
                WHERE n.user_id = ? ORDER BY n.id DESC LIMIT 100", [$user_id]);
$unread = array_values(array_filter($notifs, fn($n) => !$n['is_read']));

$notif_style = function ($type) {
    if ($type === 'Workshop Cancelled') {
        return 'announce-cancel';
    }
    return $type === 'Workshop Rescheduled' ? 'announce-resched' : 'announce-update';
};

// ---------- Bell + notification history ----------
ob_start(); ?>
<div class="notif-wrap">
    <button type="button" class="bell-btn" onclick="toggleNotifPanel(event)" title="Notifications" aria-label="Notifications">
        <svg viewBox="0 0 24 24"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
        <?php if ($unread): ?><span class="bell-count"><?= count($unread) ?></span><?php endif; ?>
    </button>
    <div class="notif-panel" id="notifPanel">
        <div class="notif-panel-head">
            <strong>Notifications</strong>
            <?php if ($unread): ?>
                <form method="POST" class="inline">
                    <?= csrf_field() ?>
                    <button type="submit" name="mark_all_read" value="1" class="link-btn">Mark all as read</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if (!$notifs): ?>
            <div class="notif-row center muted">No notifications yet.</div>
        <?php endif; ?>
        <?php foreach ($notifs as $n): ?>
        <div class="notif-row<?= $n['is_read'] ? '' : ' unread' ?>">
            <div><strong><?= e($n['subject']) ?></strong></div>
            <div><?= e($n['title']) ?></div>
            <div class="when"><?= e(date("M d, Y g:i A", strtotime($n['created_at']))) ?><?= $n['is_read'] ? ' &middot; Read' : '' ?></div>
            <details>
                <summary>View message</summary>
                <div class="notif-msg"><?= e($n['message']) ?></div>
            </details>
            <?php if (!$n['is_read']): ?>
                <form method="POST" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="mark_read" value="<?= $n['id'] ?>">
                    <button type="submit" class="link-btn">Mark as read</button>
                </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php $bell_html = ob_get_clean();

// ---------- Announcements (unread notices at the top of the dashboard) ----------
ob_start();
foreach ($unread as $n): ?>
<div class="announce <?= $notif_style($n['type']) ?>">
    <h4><?= e($n['subject']) ?>: <?= e($n['title']) ?></h4>
    <div class="when"><?= e(date("M d, Y g:i A", strtotime($n['created_at']))) ?></div>
    <div class="notif-msg"><?= e($n['message']) ?></div>
    <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="mark_read" value="<?= $n['id'] ?>">
        <button type="submit" class="btn-blue btn-sm">Mark as read</button>
    </form>
</div>
<?php endforeach;
$announcements_html = ob_get_clean();

// ---------- Popup right after login ----------
$popup_html = '';
if (!empty($_SESSION['notif_popup'])) {
    unset($_SESSION['notif_popup']);
    if ($unread) {
        ob_start(); ?>
<div id="notifPopup" class="modal" style="display:flex;">
    <div class="modal-content modal-wide">
        <h3>You have <?= count($unread) ?> new notification<?= count($unread) > 1 ? 's' : '' ?></h3>
        <?php foreach (array_slice($unread, 0, 5) as $n): ?>
            <div class="announce <?= $notif_style($n['type']) ?>" style="padding:10px 12px;">
                <strong><?= e($n['subject']) ?></strong><br>
                <?= e($n['title']) ?>
            </div>
        <?php endforeach; ?>
        <p class="subtitle">The full details are shown at the top of your dashboard and under the bell icon.</p>
        <button type="button" class="btn-green" onclick="document.getElementById('notifPopup').style.display='none'">View Details</button>
    </div>
</div>
<?php   $popup_html = ob_get_clean();
    }
}

$popup_html .= '<script>
function toggleNotifPanel(ev) {
    ev.stopPropagation();
    document.getElementById("notifPanel").classList.toggle("open");
}
document.addEventListener("click", function (ev) {
    var p = document.getElementById("notifPanel");
    if (p && p.classList.contains("open") && !p.contains(ev.target)) { p.classList.remove("open"); }
});
</script>';
