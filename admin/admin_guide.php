<?php
// =============================================================
// NoteSphere - Shared Admin Role Guide
// Include near the end of <body> on admin pages.
// Self-contained: scoped "ag-" classes, its own theme handling.
// =============================================================
?>
<style>
    .ag-overlay[hidden] {
        display: none !important;
    }

    .ag-overlay {
        --ag-bg: #ffffff;
        --ag-card: #f5f7fb;
        --ag-text: #1f2937;
        --ag-muted: #6b7280;
        --ag-border: rgba(27, 21, 51, .12);
        --ag-gradient: linear-gradient(120deg,#8b5cf6 0%,#ec4899 52%,#3b82f6 100%);
        --ag-glow: rgba(168, 85, 247, .35);
        --ag-shadow: 0 24px 70px rgba(4, 2, 16, .35);

        position: fixed;
        inset: 0;
        z-index: 1050;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 16px;
        background: rgba(8, 7, 19, .58);
        backdrop-filter: blur(6px);
        -webkit-backdrop-filter: blur(6px);
        font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
    }

    .ag-overlay.ag-dark {
        --ag-bg: #1f2937;
        --ag-card: rgba(255, 255, 255, .035);
        --ag-text: #f9fafb;
        --ag-muted: #9ca3af;
        --ag-border: rgba(255, 255, 255, .10);
        --ag-shadow: 0 24px 70px rgba(0, 0, 0, .6);
    }

    .ag-modal {
        width: min(720px, 100%);
        max-height: min(86vh, 900px);
        display: flex;
        flex-direction: column;
        overflow: hidden;
        border: 1px solid var(--ag-border);
        border-radius: 22px;
        background: var(--ag-bg);
        color: var(--ag-text);
        box-shadow: var(--ag-shadow);
    }

    .ag-head {
        position: relative;
        padding: 24px 26px 20px;
        border-bottom: 1px solid var(--ag-border);
        background:
            radial-gradient(circle at 8% 0%, rgba(168, 85, 247, .16), transparent 55%),
            radial-gradient(circle at 92% 100%, rgba(76, 201, 255, .14), transparent 55%),
            var(--ag-card);
    }

    .ag-head::before {
        content: '';
        position: absolute;
        inset: 0 0 auto;
        height: 4px;
        background: var(--ag-gradient);
    }

    .ag-eyebrow {
        display: inline-block;
        margin-bottom: 8px;
        padding: 4px 10px;
        border: 1px solid rgba(168, 85, 247, .35);
        border-radius: 999px;
        background: rgba(168, 85, 247, .12);
        color: #a855f7;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: .12em;
        text-transform: uppercase;
    }

    .ag-dark .ag-eyebrow {
        color: #a855f7;
    }

    .ag-head h2 {
        font-size: 22px;
        font-weight: 800;
        letter-spacing: -.04em;
        line-height: 1.2;
    }

    .ag-head p {
        margin-top: 8px;
        max-width: 560px;
        color: var(--ag-muted);
        font-size: 12px;
        line-height: 1.6;
    }

    .ag-close {
        position: absolute;
        top: 18px;
        right: 18px;
        width: 34px;
        height: 34px;
        display: grid;
        place-items: center;
        border: 1px solid var(--ag-border);
        border-radius: 10px;
        background: var(--ag-bg);
        color: var(--ag-text);
        font-size: 20px;
        line-height: 1;
        cursor: pointer;
        transition: .2s ease;
    }

    .ag-close:hover {
        border-color: #a855f7;
        color: #a855f7;
        transform: rotate(90deg);
    }

    .ag-body {
        padding: 10px 26px 22px;
        overflow-y: auto;
        scrollbar-width: thin;
    }

    .ag-section {
        padding: 16px 0;
        border-bottom: 1px solid var(--ag-border);
    }

    .ag-section:last-child {
        border-bottom: 0;
    }

    .ag-section h3 {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 0 0 8px;
        font-size: 14px;
        font-weight: 800;
        letter-spacing: -.02em;
    }

    .ag-num {
        display: grid;
        place-items: center;
        width: 26px;
        height: 26px;
        flex: 0 0 26px;
        border-radius: 8px;
        background: var(--ag-gradient);
        color: #ffffff;
        font-size: 11px;
        font-weight: 800;
    }

    .ag-section p,
    .ag-section li {
        color: var(--ag-muted);
        font-size: 12px;
        line-height: 1.7;
    }

    .ag-section ul {
        margin: 4px 0 0 18px;
        padding: 0;
    }

    .ag-section li + li {
        margin-top: 3px;
    }

    .ag-section strong {
        color: var(--ag-text);
    }

    .ag-tag {
        display: inline-block;
        margin: 2px 4px 2px 0;
        padding: 3px 8px;
        border: 1px solid rgba(168, 85, 247, .28);
        border-radius: 999px;
        background: rgba(168, 85, 247, .10);
        color: #a855f7;
        font-size: 10px;
        font-weight: 800;
    }

    .ag-dark .ag-tag {
        color: #a855f7;
    }

    .ag-foot {
        padding: 13px 26px;
        border-top: 1px solid var(--ag-border);
        background: var(--ag-card);
        color: var(--ag-muted);
        font-size: 11px;
        line-height: 1.6;
    }

    .ag-fab {
        position: fixed;
        right: 24px;
        bottom: 24px;
        z-index: 900;
        width: 54px;
        height: 54px;
        display: grid;
        place-items: center;
        border: 0;
        border-radius: 50%;
        background: #a855f7;
        color: #ffffff;
        font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
        font-size: 26px;
        font-weight: 800;
        line-height: 1;
        cursor: pointer;
        box-shadow: 0 14px 34px rgba(168, 85, 247, .45);
        transition: transform .2s ease, box-shadow .2s ease;
    }

    .ag-fab:hover {
        transform: translateY(-3px) scale(1.05);
        box-shadow: 0 18px 42px rgba(168, 85, 247, .6);
    }

    .ag-fab:focus-visible,
    .ag-close:focus-visible {
        outline: 3px solid rgba(168, 85, 247, .55);
        outline-offset: 3px;
    }

    @media (max-width: 600px) {
        .ag-overlay { padding: 10px; }
        .ag-modal { max-height: 92vh; border-radius: 18px; }
        .ag-head { padding: 20px 18px 16px; }
        .ag-head h2 { font-size: 19px; }
        .ag-body { padding: 6px 18px 18px; }
        .ag-foot { padding: 12px 18px; }
        .ag-fab { right: 16px; bottom: 16px; width: 48px; height: 48px; font-size: 23px; }
    }
</style>

<button
    type="button"
    class="ag-fab"
    id="agGuideFab"
    aria-label="Open admin role guide"
    aria-expanded="false"
    aria-controls="agGuideOverlay"
    title="Admin Guide"
>?</button>

<div
    class="ag-overlay"
    id="agGuideOverlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="agGuideTitle"
    hidden
>

    <div class="ag-modal">

        <div class="ag-head">

            <span class="ag-eyebrow">Admin Role</span>

            <h2 id="agGuideTitle">NoteSphere Admin Guide</h2>

            <p>
                A quick reference for the actions an administrator can perform:
                accounts, content moderation, security, and academic settings.
            </p>

            <button
                type="button"
                class="ag-close"
                id="agGuideClose"
                aria-label="Close guide"
            >×</button>

        </div>

        <div class="ag-body">

            <section class="ag-section">
                <h3><span class="ag-num">1</span> Dashboard overview</h3>
                <ul>
                    <li><strong>Total Users</strong> — everyone registered in NoteSphere.</li>
                    <li><strong>Approved Notes</strong> — study materials available to users.</li>
                    <li><strong>Pending Notes</strong> — uploads waiting for your approval.</li>
                </ul>
            </section>

            <section class="ag-section">
                <h3><span class="ag-num">2</span> System settings</h3>
                <p>
                    Set the total system storage (TB), the storage limit per student (GB),
                    and the maximum number of users.
                </p>
            </section>

            <section class="ag-section">
                <h3><span class="ag-num">3</span> Manage users</h3>
                <ul>
                    <li>Accounts use one of two roles:
                        <span class="ag-tag">Student</span>
                        <span class="ag-tag">Admin</span>
                    </li>
                    <li>Search or filter the list by role, then edit or delete an account.</li>
                    <li>You cannot delete your own administrator account.</li>
                </ul>
            </section>

            <section class="ag-section">
                <h3><span class="ag-num">4</span> Manage notes</h3>
                <p>
                    Filter notes as <strong>All / Pending / Approved</strong>. You can view the
                    file, approve a pending note, or delete a note. When a note is deleted, its
                    uploaded file is removed only if no other record still uses it.
                </p>
            </section>

            <section class="ag-section">
                <h3><span class="ag-num">5</span> Helpboard</h3>
                <p>
                    Review student questions, search or filter by status, and
                    <strong>Approve</strong>, <strong>Reject</strong>, or
                    <strong>Delete</strong> posts. The
                    <strong>Student Posting</strong> control turns the
                    <em>Post Question</em> button off for students; existing posts stay visible.
                </p>
            </section>

            <section class="ag-section">
                <h3><span class="ag-num">6</span> Good practice</h3>
                <ul>
                    <li>Open a note or post before approving it.</li>
                    <li>Unlock the login page once the suspicious attempts stop.</li>
                    <li>Keep your own admin account intact — it is your way back in.</li>
                    <li>Use <strong>Logout</strong> in the sidebar when you are done.</li>
                </ul>
            </section>

        </div>

        <div class="ag-foot">
            This guide follows the current admin menu. If a control is not visible on this page,
            open it from the sidebar on the left.
        </div>

    </div>

</div>

<script>
(function () {
    var fab = document.getElementById('agGuideFab');
    var overlay = document.getElementById('agGuideOverlay');
    var closeBtn = document.getElementById('agGuideClose');

    if (!fab || !overlay || !closeBtn) {
        return;
    }

    function applyGuideTheme() {
        var saved = 'light';
        try {
            saved = localStorage.getItem('notesphere_admin_theme') || 'light';
        } catch (error) {}
        overlay.classList.toggle('ag-dark', saved === 'dark');
    }

    function openGuide() {
        applyGuideTheme();
        overlay.hidden = false;
        fab.setAttribute('aria-expanded', 'true');
        closeBtn.focus();
    }

    function closeGuide() {
        overlay.hidden = true;
        fab.setAttribute('aria-expanded', 'false');
        fab.focus();
    }

    applyGuideTheme();

    fab.addEventListener('click', openGuide);
    closeBtn.addEventListener('click', closeGuide);

    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) {
            closeGuide();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !overlay.hidden) {
            closeGuide();
        }
    });

    window.addEventListener('storage', function (event) {
        if (event.key === 'notesphere_admin_theme') {
            applyGuideTheme();
        }
    });
})();
</script>
