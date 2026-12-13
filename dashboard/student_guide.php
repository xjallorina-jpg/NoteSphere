<?php
// =============================================================
// NoteSphere - Shared Student Guide
// Include near the end of <body> on student dashboard pages.
// Self-contained: scoped "sg-" classes + its own theme handling.
// =============================================================
?>
<style>
    .sg-overlay[hidden] { display: none !important; }

    .sg-overlay {
        --sg-bg: #ffffff;
        --sg-card: #f5f7fb;
        --sg-text: #1f2937;
        --sg-muted: #6b7280;
        --sg-border: rgba(27, 21, 51, .12);
        --sg-gradient: linear-gradient(105deg, #a855f7 0%, #a855f7 50%, #a855f7 100%);
        --sg-shadow: 0 24px 70px rgba(4, 2, 16, .35);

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

    .sg-overlay.sg-dark {
        --sg-bg: #101716;
        --sg-card: rgba(255, 255, 255, .035);
        --sg-text: #f4fbf7;
        --sg-muted: #9bb3a9;
        --sg-border: rgba(255, 255, 255, .12);
        --sg-shadow: 0 24px 70px rgba(0, 0, 0, .6);
    }

    .sg-modal {
        width: min(720px, 100%);
        max-height: min(86vh, 900px);
        display: flex;
        flex-direction: column;
        overflow: hidden;
        border: 1px solid var(--sg-border);
        border-radius: 22px;
        background: var(--sg-bg);
        color: var(--sg-text);
        box-shadow: var(--sg-shadow);
    }

    .sg-head {
        position: relative;
        padding: 24px 26px 20px;
        border-bottom: 1px solid var(--sg-border);
        background:
            radial-gradient(circle at 8% 0%, rgba(168, 85, 247, .14), transparent 55%),
            radial-gradient(circle at 92% 100%, rgba(76, 201, 255, .12), transparent 55%),
            var(--sg-card);
    }

    .sg-head::before {
        content: '';
        position: absolute;
        inset: 0 0 auto;
        height: 4px;
        background: var(--sg-gradient);
    }

    .sg-eyebrow {
        display: inline-block;
        margin-bottom: 8px;
        padding: 4px 10px;
        border: 1px solid rgba(16, 185, 129, .35);
        border-radius: 999px;
        background: rgba(16, 185, 129, .12);
        color: #a855f7;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: .12em;
        text-transform: uppercase;
    }

    .sg-dark .sg-eyebrow { color: #6ee7b7; }

    .sg-head h2 {
        font-size: 22px;
        font-weight: 800;
        letter-spacing: -.04em;
        line-height: 1.2;
    }

    .sg-head p {
        margin-top: 8px;
        max-width: 560px;
        color: var(--sg-muted);
        font-size: 12px;
        line-height: 1.6;
    }

    .sg-close {
        position: absolute;
        top: 16px;
        right: 18px;
        width: 34px;
        height: 34px;
        display: grid;
        place-items: center;
        border: 1px solid var(--sg-border);
        border-radius: 50%;
        background: var(--sg-bg);
        color: var(--sg-text);
        font-size: 20px;
        cursor: pointer;
    }

    .sg-body {
        padding: 8px 26px 20px;
        overflow-y: auto;
    }

    .sg-section {
        padding: 16px 0;
        border-bottom: 1px solid var(--sg-border);
    }

    .sg-section:last-child { border-bottom: 0; }

    .sg-section h3 {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 8px;
        font-size: 14px;
        font-weight: 800;
    }

    .sg-num {
        display: inline-grid;
        place-items: center;
        width: 24px;
        height: 24px;
        border-radius: 8px;
        background: rgba(16, 185, 129, .16);
        color: #a855f7;
        font-size: 11px;
        font-weight: 800;
    }

    .sg-section ul {
        margin: 0;
        padding-left: 18px;
        color: var(--sg-muted);
        font-size: 12px;
        line-height: 1.7;
    }

    .sg-section p {
        margin: 0;
        color: var(--sg-muted);
        font-size: 12px;
        line-height: 1.7;
    }

    .sg-section strong { color: var(--sg-text); }

    .sg-tag {
        display: inline-block;
        margin: 2px 4px 2px 0;
        padding: 3px 8px;
        border: 1px solid var(--sg-border);
        border-radius: 999px;
        color: var(--sg-text);
        font-size: 10px;
        font-weight: 700;
    }

    .sg-foot {
        padding: 14px 26px;
        border-top: 1px solid var(--sg-border);
        color: var(--sg-muted);
        font-size: 11px;
        line-height: 1.6;
    }

    .sg-foot a {
        color: #a855f7;
        font-weight: 800;
        text-decoration: none;
    }

    .sg-close:focus-visible {
        outline: 3px solid rgba(16, 185, 129, .55);
        outline-offset: 3px;
    }

    .sg-fab {
        position: fixed;
        right: calc(24px + env(safe-area-inset-right, 0px));
        bottom: calc(24px + env(safe-area-inset-bottom, 0px));
        z-index: 1040;
        display: grid;
        place-items: center;
        width: 54px;
        height: 54px;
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

    .sg-fab:hover {
        transform: translateY(-3px) scale(1.05);
        box-shadow: 0 18px 42px rgba(168, 85, 247, .60);
    }

    .sg-fab:focus-visible {
        outline: 3px solid rgba(168, 85, 247, .55);
        outline-offset: 3px;
    }

    @media (max-width: 768px) {
        .sg-overlay { padding: 10px; }
        .sg-modal { max-height: 92vh; border-radius: 18px; }
        .sg-head { padding: 20px 18px 16px; }
        .sg-head h2 { font-size: 19px; }
        .sg-body { padding: 6px 18px 18px; }
        .sg-foot { padding: 12px 18px; }
        .sg-fab { right: 16px; bottom: 16px; width: 48px; height: 48px; font-size: 23px; }
    }
</style>

<button
    type="button"
    class="sg-fab"
    id="sgGuideOpen"
    aria-label="Open student guide"
    aria-haspopup="dialog"
    aria-expanded="false"
    aria-controls="sgGuideOverlay"
    title="Student Guide"
><span aria-hidden="true">?</span></button>

<div
    class="sg-overlay"
    id="sgGuideOverlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="sgGuideTitle"
    hidden
>

    <div class="sg-modal">

        <div class="sg-head">

            <span class="sg-eyebrow">Student Role</span>

            <h2 id="sgGuideTitle">NoteSphere Student Guide</h2>

            <p>
                A quick reference for finding notes, earning points and ranks,
                using the Help Board, messaging, and checking your history.
            </p>

            <button
                type="button"
                class="sg-close"
                id="sgGuideClose"
                aria-label="Close guide"
            >×</button>

        </div>

        <div class="sg-body">

            <section class="sg-section">
                <h3><span class="sg-num">1</span> Dashboard &amp; Your Progress</h3>
                <p>
                    The dashboard shows your <strong>Your Progress</strong> card: your current rank,
                    total points, and the six tiers from <strong>Student</strong> to
                    <strong>NoteSphere Master</strong>. Points come from helpful Help Board answers
                    (<strong>+10</strong>) and ratings on the notes you uploaded (<strong>+15</strong> per rating,
                    awarded to the note owner). Recent points appear as chips on the card.
                </p>
            </section>

            <section class="sg-section">
                <h3><span class="sg-num">2</span> View &amp; Upload Notes</h3>
                <p>
                    Browse shared notes by institute &mdash; <strong>ICS</strong> (Computing),
                    <strong>ITE</strong> (Technical), or <strong>IBE</strong> (Business).
                    Preview a note, rate it from 1 to 5 stars, or use
                    <strong>Upload / Create Note</strong> to share your own. Text, photos,
                    PDFs and Office files are checked by AI; clearly academic notes are published,
                    unclear ones go to an admin, and non-academic uploads are rejected.
                </p>
            </section>

            <section class="sg-section">
                <h3><span class="sg-num">3</span> Admin Announcement</h3>
                <p>
                    Open <strong>Admin Announcement</strong> to read the latest post from the
                    administrator. It also shows <strong>Community Recognition</strong>: the live
                    student ranking with a top-three podium, your level and medal, and the
                    <strong>Top-Rated Notes</strong> in the library.
                </p>
            </section>

            <section class="sg-section">
                <h3><span class="sg-num">4</span> Help Board (Q&amp;A)</h3>
                <p>
                    Ask academic questions and reply in the comments. When the AI judges a reply
                    as the <strong>helpful answer</strong>, the post is marked resolved, the comment
                    box closes, and the helper earns <strong>+10 points</strong>.
                    Check <strong>Help History</strong> for your previous posts.
                </p>
            </section>

            <section class="sg-section">
                <h3><span class="sg-num">5</span> Messages &amp; Group Chat</h3>
                <p>
                    Use <strong>Messages</strong> for private academic chats with professors and
                    classmates. You can attach files and join a <strong>Group Chat</strong> for class discussions.
                </p>
            </section>

            <section class="sg-section">
                <h3><span class="sg-num">6</span> History, Ratings &amp; Notifications</h3>
                <p>
                    <strong>My Upload History</strong> in each institute tracks your notes, their
                    approval status, peer ratings, and the points they earned.
                    <strong>Submission History</strong> shows the work you submitted and its
                    grade/feedback, while <strong>Notifications</strong> collects updates
                    about your notes, ratings, and Help Board activity.
                </p>
            </section>

            <section class="sg-section">
                <h3><span class="sg-num">7</span> Settings, Help &amp; Logout</h3>
                <p>
                    <strong>System Settings</strong> holds your account details, theme, and
                    notification preferences. Tap the <strong>?</strong> button any time for this guide.
                </p>
            </section>

        </div>

    </div>

</div>

<script>
(function () {
    var overlay = document.getElementById('sgGuideOverlay');
    var closeBtn = document.getElementById('sgGuideClose');
    var openBtn = document.getElementById('sgGuideOpen');

    if (!overlay || !closeBtn) {
        return;
    }

    function applyGuideTheme() {
        var studentTheme = 'light';
        var adminTheme = 'light';
        try {
            studentTheme = localStorage.getItem('notesphere_theme') || 'light';
            adminTheme = localStorage.getItem('notesphere_admin_theme') || 'light';
        } catch (error) {}

        var isDark = studentTheme !== 'light' || adminTheme === 'dark';

        overlay.classList.toggle('sg-dark', isDark);
    }

    window.openStudentGuide = function () {
        applyGuideTheme();
        overlay.hidden = false;
        if (openBtn) {
            openBtn.setAttribute('aria-expanded', 'true');
        }
        closeBtn.focus();
    };

    function closeGuide() {
        overlay.hidden = true;

        if (openBtn) {
            openBtn.setAttribute('aria-expanded', 'false');
            openBtn.focus();
        }
    }

    applyGuideTheme();

    if (openBtn) {
        openBtn.addEventListener('click', window.openStudentGuide);
    }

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
