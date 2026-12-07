<?php
// =============================================================
// NoteSphere - Shared Professor Role Guide
// Include near the end of <body> on professor pages.
// Self-contained: scoped "pg-" classes + its own theme handling.
// =============================================================
?>
<style>
    /* Dark-mode native controls for professor pages */
    body:not(.light-mode) select,
    body:not(.light-mode) input,
    body:not(.light-mode) textarea,
    html.ns-messenger-dark select,
    html.ns-messenger-dark input,
    html.ns-messenger-dark textarea {
        color-scheme: dark;
    }

    body:not(.light-mode) select option,
    body:not(.light-mode) select optgroup,
    html.ns-messenger-dark select option,
    html.ns-messenger-dark select optgroup {
        background-color: #14112a !important;
        color: #f8f6ff !important;
    }

    body:not(.light-mode) select option:disabled,
    html.ns-messenger-dark select option:disabled {
        background-color: #14112a !important;
        color: #a7a2c3 !important;
    }

    .pg-overlay[hidden] { display: none !important; }

    .pg-overlay {
        --pg-bg: #ffffff;
        --pg-card: #f7f5ff;
        --pg-text: #1b1533;
        --pg-muted: #66617f;
        --pg-border: rgba(27, 21, 51, .12);
        --pg-gradient: linear-gradient(105deg, #ff6eb4 0%, #a06bff 50%, #4cc9ff 100%);
        --pg-glow: rgba(160, 107, 255, .35);
        --pg-shadow: 0 24px 70px rgba(4, 2, 16, .35);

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

    .pg-overlay.pg-dark {
        --pg-bg: #14112a;
        --pg-card: rgba(255, 255, 255, .035);
        --pg-text: #f8f6ff;
        --pg-muted: #a7a2c3;
        --pg-border: rgba(255, 255, 255, .10);
        --pg-shadow: 0 24px 70px rgba(0, 0, 0, .6);
    }

    .pg-modal {
        width: min(720px, 100%);
        max-height: min(86vh, 900px);
        display: flex;
        flex-direction: column;
        overflow: hidden;
        border: 1px solid var(--pg-border);
        border-radius: 22px;
        background: var(--pg-bg);
        color: var(--pg-text);
        box-shadow: var(--pg-shadow);
    }

    .pg-head {
        position: relative;
        padding: 24px 26px 20px;
        border-bottom: 1px solid var(--pg-border);
        background:
            radial-gradient(circle at 8% 0%, rgba(255, 110, 180, .16), transparent 55%),
            radial-gradient(circle at 92% 100%, rgba(76, 201, 255, .14), transparent 55%),
            var(--pg-card);
    }

    .pg-head::before {
        content: '';
        position: absolute;
        inset: 0 0 auto;
        height: 4px;
        background: var(--pg-gradient);
    }

    .pg-eyebrow {
        display: inline-block;
        margin-bottom: 8px;
        padding: 4px 10px;
        border: 1px solid rgba(160, 107, 255, .35);
        border-radius: 999px;
        background: rgba(160, 107, 255, .12);
        color: #a06bff;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: .12em;
        text-transform: uppercase;
    }

    .pg-dark .pg-eyebrow { color: #c4a5ff; }

    .pg-head h2 {
        font-size: 22px;
        font-weight: 800;
        letter-spacing: -.04em;
        line-height: 1.2;
    }

    .pg-head p {
        margin-top: 8px;
        max-width: 560px;
        color: var(--pg-muted);
        font-size: 12px;
        line-height: 1.6;
    }

    .pg-close {
        position: absolute;
        top: 18px;
        right: 18px;
        width: 34px;
        height: 34px;
        display: grid;
        place-items: center;
        border: 1px solid var(--pg-border);
        border-radius: 10px;
        background: var(--pg-bg);
        color: var(--pg-text);
        font-size: 20px;
        line-height: 1;
        cursor: pointer;
        transition: .2s ease;
    }

    .pg-close:hover {
        border-color: #a06bff;
        color: #a06bff;
        transform: rotate(90deg);
    }

    .pg-body {
        padding: 10px 26px 22px;
        overflow-y: auto;
        scrollbar-width: thin;
    }

    .pg-section {
        padding: 16px 0;
        border-bottom: 1px solid var(--pg-border);
    }

    .pg-section:last-child { border-bottom: 0; }

    .pg-section h3 {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 0 0 8px;
        font-size: 14px;
        font-weight: 800;
        letter-spacing: -.02em;
    }

    .pg-num {
        display: grid;
        place-items: center;
        width: 26px;
        height: 26px;
        flex: 0 0 26px;
        border-radius: 8px;
        background: var(--pg-gradient);
        color: #160a24;
        font-size: 11px;
        font-weight: 800;
    }

    .pg-section p,
    .pg-section li {
        color: var(--pg-muted);
        font-size: 12px;
        line-height: 1.7;
    }

    .pg-section ul {
        margin: 4px 0 0 18px;
        padding: 0;
    }

    .pg-section li + li { margin-top: 3px; }

    .pg-section strong { color: var(--pg-text); }

    .pg-tag {
        display: inline-block;
        margin: 2px 4px 2px 0;
        padding: 3px 8px;
        border: 1px solid rgba(160, 107, 255, .28);
        border-radius: 999px;
        background: rgba(160, 107, 255, .12);
        color: #a06bff;
        font-size: 10px;
        font-weight: 800;
    }

    .pg-dark .pg-tag { color: #c4a5ff; }

    .pg-foot {
        padding: 13px 26px;
        border-top: 1px solid var(--pg-border);
        background: var(--pg-card);
        color: var(--pg-muted);
        font-size: 11px;
        line-height: 1.6;
    }

    .pg-close:focus-visible {
        outline: 3px solid rgba(160, 107, 255, .55);
        outline-offset: 3px;
    }

    .pg-fab {
        position: fixed;
        right: calc(24px + env(safe-area-inset-right, 0px));
        bottom: calc(24px + env(safe-area-inset-bottom, 0px));
        z-index: 900;
        width: 54px;
        height: 54px;
        display: grid;
        place-items: center;
        border: 0;
        border-radius: 50%;
        background: linear-gradient(105deg, #ff6eb4 0%, #a06bff 50%, #4cc9ff 100%);
        color: #160a24;
        font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
        font-size: 26px;
        font-weight: 800;
        line-height: 1;
        cursor: pointer;
        box-shadow: 0 14px 34px rgba(160, 107, 255, .45);
        transition: transform .2s ease, box-shadow .2s ease;
    }

    .pg-fab:hover {
        transform: translateY(-3px) scale(1.05);
        box-shadow: 0 18px 42px rgba(160, 107, 255, .6);
    }

    .pg-fab:focus-visible {
        outline: 3px solid rgba(160, 107, 255, .55);
        outline-offset: 3px;
    }

    @media (max-width: 600px) {
        .pg-fab {
            right: calc(16px + env(safe-area-inset-right, 0px));
            bottom: calc(16px + env(safe-area-inset-bottom, 0px));
            width: 48px;
            height: 48px;
            font-size: 23px;
        }
    }

    @media (max-width: 768px) {
        .pg-overlay { padding: 10px; }
        .pg-modal { max-height: 92vh; border-radius: 18px; }
        .pg-head { padding: 20px 18px 16px; }
        .pg-head h2 { font-size: 19px; }
        .pg-body { padding: 6px 18px 18px; }
        .pg-foot { padding: 12px 18px; }
    }
</style>

<button
    type="button"
    class="pg-fab"
    id="pgGuideFab"
    aria-label="Open professor guide"
    aria-expanded="false"
    aria-controls="pgGuideOverlay"
    title="Professor Guide"
>?</button>

<div
    class="pg-overlay"
    id="pgGuideOverlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="pgGuideTitle"
    hidden
>

    <div class="pg-modal">

        <div class="pg-head">

            <span class="pg-eyebrow">Professor Role</span>

            <h2 id="pgGuideTitle">NoteSphere Professor Guide</h2>

            <p>
                A quick reference for posting announcements, handling submissions,
                sharing resources, and using the Helpboard and messages.
            </p>

            <button
                type="button"
                class="pg-close"
                id="pgGuideClose"
                aria-label="Close guide"
            >×</button>

        </div>

        <div class="pg-body">

            <section class="pg-section">
                <h3><span class="pg-num">1</span> Dashboard</h3>
                <ul>
                    <li>Shows the <strong>active school year and semester</strong> set by the administrator.</li>
                    <li>Shows your <strong>storage usage</strong> and the quota configured by the admin.</li>
                    <li>Opens your <strong>private messages</strong> with students and other professors.</li>
                    <li>Use <strong>Enable Notifications</strong> in the sidebar footer to get device alerts.</li>
                </ul>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">2</span> Add Announcement / Task</h3>
                <ul>
                    <li>Choose the <strong>Target Course</strong>, <strong>Year Level</strong>, and <strong>Section</strong> first.</li>
                    <li>
                        Click the <strong>Subject / Course Code</strong> button to open a small
                        picker card. It follows the CDM curriculum used in registration — select
                        the code there instead of typing it.
                    </li>
                    <li>
                        Optional add-ons are shown as icons:
                        <span class="pg-tag">📎 File</span>
                        <span class="pg-tag">▶️ YouTube</span>
                        <span class="pg-tag">📹 Google Meet</span>
                        <span class="pg-tag">📝 Quiz / Exam</span>
                        <span class="pg-tag">⏰ Deadline</span>
                    </li>
                    <li>A deadline is required for <strong>Activity, Quiz, and Exam</strong> posts.</li>
                    <li>New posts are automatically saved to the active semester and school year.</li>
                </ul>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">3</span> Announcement Records</h3>
                <p>
                    Use the <strong>Announcement Records</strong> card to find your posts by
                    <strong>month, last month, semester, previous semester, year, last year</strong>,
                    or a custom date range. Current and archived posts are both listed.
                    Use <strong>View Archive</strong> to restore or permanently delete old posts.
                </p>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">4</span> Upload Resource & Notes</h3>
                <p>
                    Share reviewers and lecture materials through <strong>Upload Resource</strong>.
                    Uploads count against your professor storage quota. The <strong>Notes Hub / History</strong>
                    page lists the materials you have contributed.
                </p>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">5</span> Student Submissions</h3>
                <p>
                    Open <strong>View Submissions</strong> to check files submitted by students for
                    your activities, quizzes, and exams. You can save a <strong>grade</strong> and
                    <strong>feedback</strong>, and update deadlines when needed.
                </p>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">6</span> Helpboard</h3>
                <p>
                    Read student questions on the <strong>Helpboard</strong>, reply in comments,
                    and check <strong>Help Notifications</strong> and <strong>Help History</strong>
                    for updates and past discussions. Keep replies academic and respectful.
                </p>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">7</span> Messages & Group Chat</h3>
                <p>
                    Use <strong>Messages</strong> for private academic chats. You can attach files,
                    send voice recordings, and create a <strong>Group Chat</strong> for class
                    discussions. Chat themes only change the conversation background.
                </p>
            </section>

            <section class="pg-section">
                <h3><span class="pg-num">8</span> Profile, Theme & Logout</h3>
                <p>
                    Update your details in <strong>Edit Profile</strong>. Use the sidebar footer to
                    switch between light and dark mode, and use <strong>Logout</strong> when done.
                </p>
            </section>

        </div>

        <div class="pg-foot">
            This guide follows the professor menu. If a feature is not visible on the current page,
            open it from the sidebar or go back to the professor dashboard.
        </div>

    </div>

</div>

<script>
(function () {
    var fab = document.getElementById('pgGuideFab');
    var overlay = document.getElementById('pgGuideOverlay');
    var closeBtn = document.getElementById('pgGuideClose');

    if (!fab || !overlay || !closeBtn) {
        return;
    }

    function applyGuideTheme() {
        var professorTheme = 'dark';
        var adminTheme = 'light';
        try {
            professorTheme = localStorage.getItem('notesphere_theme') || 'dark';
            adminTheme = localStorage.getItem('notesphere_admin_theme') || 'light';
        } catch (error) {}

        var isDark =
            professorTheme !== 'light' ||
            adminTheme === 'dark';

        overlay.classList.toggle('pg-dark', isDark);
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

    window.openProfessorGuide = openGuide;
    fab.addEventListener('click', openGuide);
    closeBtn.addEventListener('click', closeGuide);

    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) closeGuide();
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !overlay.hidden) closeGuide();
    });

    window.addEventListener('storage', applyGuideTheme);
})();
</script>
