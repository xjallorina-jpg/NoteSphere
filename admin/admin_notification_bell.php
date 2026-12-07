<?php
// =============================================================
// NoteSphere - Shared admin approval bell
// Include near the end of <body> on admin pages (not the dashboard,
// which has its own integrated version).
// =============================================================

require_once __DIR__ . '/../includes/admin_approval_notifications.php';

/** @var PDO $conn */
$anbCounts = ns_admin_approval_counts($conn);
?>
<style>
    .anb-wrap[hidden] { display: none !important; }
    .anb-panel[hidden], .anb-badge[hidden] { display: none !important; }

    .anb-wrap {
        position: fixed;
        right: 88px;
        bottom: 24px;
        z-index: 900;
        font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
    }

    .anb-bell {
        position: relative;
        width: 54px;
        height: 54px;
        display: grid;
        place-items: center;
        border: 1px solid var(--border, rgba(255,255,255,.12));
        border-radius: 50%;
        background: var(--card, #ffffff);
        color: var(--text, #1b1533);
        cursor: pointer;
        box-shadow: 0 14px 34px rgba(160, 107, 255, .28);
        transition: transform .2s ease, box-shadow .2s ease;
    }

    .anb-bell:hover {
        transform: translateY(-3px);
        box-shadow: 0 18px 40px rgba(160, 107, 255, .42);
    }

    .anb-bell svg {
        width: 22px;
        height: 22px;
        fill: none;
        stroke: #a06bff;
        stroke-width: 2;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .anb-badge {
        position: absolute;
        top: -5px;
        right: -5px;
        min-width: 20px;
        height: 20px;
        padding: 0 5px;
        border-radius: 999px;
        background: linear-gradient(105deg, #ff6eb4, #a06bff);
        color: #160a24;
        font-size: 11px;
        font-weight: 800;
        display: grid;
        place-items: center;
        box-shadow: 0 4px 12px rgba(160, 107, 255, .45);
    }

    .anb-panel {
        position: absolute;
        right: 0;
        bottom: 66px;
        width: 300px;
        max-width: calc(100vw - 32px);
        overflow: hidden;
        border: 1px solid var(--border, rgba(255,255,255,.12));
        border-radius: 16px;
        background: var(--card, #ffffff);
        box-shadow: 0 24px 60px rgba(4, 2, 16, .35);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
    }

    .anb-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 13px 16px;
        border-bottom: 1px solid var(--border, rgba(255,255,255,.12));
        color: var(--text, #1b1533);
        font-size: 13px;
        font-weight: 800;
    }

    .anb-head span {
        min-width: 22px;
        height: 22px;
        padding: 0 6px;
        border-radius: 999px;
        background: rgba(160, 107, 255, .14);
        color: #a06bff;
        font-size: 11px;
        display: inline-grid;
        place-items: center;
    }

    .anb-item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 12px 16px;
        border-bottom: 1px solid var(--border, rgba(255,255,255,.12));
        text-decoration: none;
        color: var(--text, #1b1533);
        transition: background .2s ease;
    }

    .anb-item:hover { background: rgba(160, 107, 255, .08); }

    .anb-item strong { display: block; font-size: 12px; }
    .anb-item small { display: block; margin-top: 2px; color: var(--muted, #66617f); font-size: 10px; }
    .anb-count { margin-left: auto; color: #a06bff; font-size: 13px; font-weight: 800; }

    .anb-foot {
        padding: 10px 16px;
        color: var(--muted, #66617f);
        font-size: 10px;
    }

    @media (max-width: 600px) {
        .anb-wrap { right: 74px; bottom: 16px; }
        .anb-bell { width: 48px; height: 48px; }
    }
</style>

<div class="anb-wrap">

    <button
        type="button"
        class="anb-bell"
        id="anbBell"
        aria-label="Approval notifications"
        aria-expanded="false"
        title="Pending approvals"
    >
        <svg viewBox="0 0 24 24" aria-hidden="true">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
            <path d="M10 21h4"></path>
        </svg>
        <span class="anb-badge" id="anbBadge" <?php echo $anbCounts['total'] > 0 ? '' : 'hidden'; ?>>
            <?php echo (int) $anbCounts['total']; ?>
        </span>
    </button>

    <div class="anb-panel" id="anbPanel" hidden>
        <div class="anb-head">
            <strong>Pending approvals</strong>
            <span id="anbTotal"><?php echo (int) $anbCounts['total']; ?></span>
        </div>

        <a class="anb-item" href="manage_notes.php?filter=pending">
            <strong>Shared notes</strong>
            <small>Waiting for your approval</small>
            <span class="anb-count" id="anbNotes"><?php echo (int) $anbCounts['notes']; ?></span>
        </a>

        <a class="anb-item" href="manage_helpboard.php?status=pending">
            <strong>Helpboard posts</strong>
            <small>New student questions</small>
            <span class="anb-count" id="anbHelp"><?php echo (int) $anbCounts['help']; ?></span>
        </a>

        <a class="anb-item" href="pending_registrations.php?filter=pending">
            <strong>ID approvals</strong>
            <small>Signups waiting for review</small>
            <span class="anb-count" id="anbRegistrations"><?php echo (int) $anbCounts['registrations']; ?></span>
        </a>

        <div class="anb-foot">
            <span id="anbReview"><?php echo (int) $anbCounts['review']; ?></span>
            flagged content notice(s)
        </div>
    </div>

</div>

<script>
(function () {
    var bell = document.getElementById('anbBell');
    var panel = document.getElementById('anbPanel');
    var badge = document.getElementById('anbBadge');

    if (!bell || !panel || !badge) {
        return;
    }

    var totalEl = document.getElementById('anbTotal');
    var notesEl = document.getElementById('anbNotes');
    var helpEl = document.getElementById('anbHelp');
    var reviewEl = document.getElementById('anbReview');
    var registrationsEl = document.getElementById('anbRegistrations');

    var lastTotal = parseInt(badge.textContent, 10) || 0;
    var lastLatest = <?php echo (int) $anbCounts['latest']; ?>;
    var cooldown = false;

    function markReviewRead() {
        fetch('admin_dashboard.php?approval_counts_json=1&mark_review_read=1&t=' + Date.now(), {
            cache: 'no-store',
            credentials: 'same-origin'
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data.ok && data.counts) {
                    render(data.counts);
                    lastTotal = parseInt(data.counts.total, 10) || 0;
                    lastLatest = parseInt(data.counts.latest, 10) || 0;
                }
            })
            .catch(function (error) {
                console.debug('Review notice acknowledgement unavailable.', error);
            });
    }

    bell.addEventListener('click', function (event) {
        event.stopPropagation();
        var willOpen = panel.hidden;
        panel.hidden = !willOpen;
        bell.setAttribute('aria-expanded', willOpen ? 'true' : 'false');

        if (willOpen) {
            markReviewRead();
        }
    });

    document.addEventListener('click', function (event) {
        if (!panel.hidden && !panel.contains(event.target) && event.target !== bell) {
            panel.hidden = true;
            bell.setAttribute('aria-expanded', 'false');
        }
    });

    function render(counts) {
        var total = parseInt(counts.total, 10) || 0;
        badge.textContent = total > 99 ? '99+' : String(total);
        badge.hidden = total <= 0;
        if (totalEl) totalEl.textContent = String(total);
        if (notesEl) notesEl.textContent = String(parseInt(counts.notes, 10) || 0);
        if (helpEl) helpEl.textContent = String(parseInt(counts.help, 10) || 0);
        if (reviewEl) reviewEl.textContent = String(parseInt(counts.review, 10) || 0);
        if (registrationsEl) registrationsEl.textContent = String(parseInt(counts.registrations, 10) || 0);
    }

    function toast(counts) {
        if (!window.Swal) return;

        var notes = parseInt(counts.notes, 10) || 0;
        var help = parseInt(counts.help, 10) || 0;
        var parts = [];

        if (notes > 0) parts.push(notes + ' note' + (notes === 1 ? '' : 's'));
        if (help > 0) parts.push(help + ' Helpboard post' + (help === 1 ? '' : 's'));

        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'warning',
            title: 'New item awaiting approval',
            text: parts.length ? parts.join(' and ') + ' need review.' : 'A content review notice arrived.',
            showConfirmButton: false,
            timer: 7000,
            timerProgressBar: true
        });
    }

    function poll() {
        fetch('admin_dashboard.php?approval_counts_json=1&t=' + Date.now(), {
            cache: 'no-store',
            credentials: 'same-origin'
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.ok || !data.counts) return;

                var counts = data.counts;
                var latest = parseInt(counts.latest, 10) || 0;
                var total = parseInt(counts.total, 10) || 0;

                var increased = total > lastTotal || latest > lastLatest;
                render(counts);

                if (increased && !cooldown) {
                    toast(counts);
                    cooldown = true;
                    window.setTimeout(function () { cooldown = false; }, 30000);
                }

                lastTotal = total;
                lastLatest = latest;
            })
            .catch(function (error) {
                console.debug('Approval counts polling unavailable.', error);
            });
    }

    window.setInterval(poll, 10000);
})();
</script>
