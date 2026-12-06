/**
 * NoteSphere - professional, non-blocking top loading bar.
 *
 * Shows a slim animated progress bar at the very top of the screen while a
 * file is being uploaded or a form with a file is being submitted. The bar
 * uses pointer-events:none so the user can still tap links and use other
 * features while the upload is in progress.
 *
 * Public API:
 *   window.NSLoadingBar.show(text)      - start (indeterminate) bar
 *   window.NSLoadingBar.progress(0-100) - determinate progress
 *   window.NSLoadingBar.done(text)      - success state, then auto-hide
 *   window.NSLoadingBar.fail(text)      - error state, then auto-hide
 *   window.NSLoadingBar.hide()          - hide immediately
 */
(function () {
    'use strict';

    var BAR_ID = 'ns-top-loading-bar';
    var bar = null;
    var fill = null;
    var label = null;
    var spinner = null;
    var safetyTimer = null;
    var visible = false;

    function ensure() {
        if (bar) return;

        bar = document.createElement('div');
        bar.id = BAR_ID;
        bar.setAttribute('role', 'status');
        bar.setAttribute('aria-live', 'polite');
        bar.style.cssText =
            'position:fixed;top:0;left:0;right:0;z-index:2147483647;' +
            'pointer-events:none;display:none;font-family:inherit;';

        var track = document.createElement('div');
        track.style.cssText =
            'position:absolute;top:0;left:0;right:0;height:4px;' +
            'background:rgba(148,163,184,.25);overflow:hidden;';

        fill = document.createElement('div');
        fill.style.cssText =
            'height:100%;width:8%;border-radius:0 4px 4px 0;' +
            'background:linear-gradient(90deg,#39ff14,#a06bff,#4cc9ff);' +
            'box-shadow:0 0 12px rgba(57,255,20,.7);' +
            'transition:width .35s ease,opacity .3s ease;' +
            'animation:ns-bar-slide 1.4s ease-in-out infinite;';

        var chip = document.createElement('div');
        chip.style.cssText =
            'position:absolute;top:9px;right:14px;display:inline-flex;' +
            'align-items:center;gap:8px;padding:7px 13px;border-radius:999px;' +
            'background:rgba(12,12,12,.92);color:#f8fafc;' +
            'border:1px solid rgba(57,255,20,.45);' +
            'box-shadow:0 10px 30px rgba(0,0,0,.35);' +
            'font-size:12px;font-weight:700;line-height:1;' +
            'max-width:calc(100vw - 28px);';

        spinner = document.createElement('span');
        spinner.style.cssText =
            'display:inline-block;width:12px;height:12px;flex:0 0 12px;' +
            'border:2px solid rgba(57,255,20,.25);border-top-color:#39ff14;' +
            'border-radius:50%;animation:ns-spin .7s linear infinite;';

        label = document.createElement('span');
        label.textContent = 'Uploading…';
        label.style.cssText = 'overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';

        chip.appendChild(spinner);
        chip.appendChild(label);

        var style = document.createElement('style');
        style.textContent =
            '@keyframes ns-bar-slide{' +
            '0%{transform:translateX(-100%);width:35%}' +
            '50%{width:55%}' +
            '100%{transform:translateX(320%);width:35%}}' +
            '@keyframes ns-spin{to{transform:rotate(360deg)}}';
        document.head.appendChild(style);

        track.appendChild(fill);
        bar.appendChild(track);
        bar.appendChild(chip);
        (document.body || document.documentElement).appendChild(bar);
    }

    function startSafety() {
        clearTimeout(safetyTimer);
        // Auto-hide after a long wait so the bar can never get stuck forever.
        safetyTimer = setTimeout(hide, 120000);
    }

    function show(text) {
        ensure();
        visible = true;
        bar.style.display = 'block';
        label.textContent = text || 'Uploading…';
        fill.style.animation = '';
        fill.style.transform = '';
        fill.style.width = '8%';
        fill.style.opacity = '1';
        spinner.style.display = 'inline-block';
        spinner.style.animation = 'ns-spin .7s linear infinite';
        startSafety();
    }

    function progress(pct) {
        if (!visible) show('Uploading…');
        var value = Math.max(0, Math.min(100, Number(pct) || 0));
        fill.style.animation = 'none';
        fill.style.transform = 'none';
        fill.style.width = value + '%';
    }

    function done(text) {
        if (!visible) return;
        label.textContent = text || 'Upload complete';
        fill.style.animation = 'none';
        fill.style.transform = 'none';
        fill.style.width = '100%';
        spinner.style.display = 'none';
        clearTimeout(safetyTimer);
        safetyTimer = setTimeout(hide, 1400);
    }

    function fail(text) {
        if (!visible) return;
        label.textContent = text || 'Upload failed. Please try again.';
        fill.style.animation = 'none';
        fill.style.transform = 'none';
        fill.style.width = '100%';
        fill.style.background = '#ef4444';
        spinner.style.display = 'none';
        clearTimeout(safetyTimer);
        safetyTimer = setTimeout(hide, 2600);
    }

    function hide() {
        clearTimeout(safetyTimer);
        visible = false;
        if (bar) bar.style.display = 'none';
    }

    window.NSLoadingBar = {
        show: show,
        progress: progress,
        done: done,
        fail: fail,
        hide: hide
    };

    // Always-on: any form submission that carries a file shows the bar.
    // Capture phase so it runs before Cloudinary's submit interception.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.nsLoadingSkip === '1') return;

        var hasFiles = Array.prototype.some.call(
            form.querySelectorAll('input[type="file"]'),
            function (input) {
                return input.files && input.files.length > 0;
            }
        );

        // Cloudinary uploads replace file inputs with hidden __url fields.
        // Keep the bar visible during the final server submission (which may
        // include a slow AI review) by treating those fields as an upload too.
        var hasCloudUpload = !!form.querySelector('input[type="hidden"][name$="__url"]');

        // Turn In Work forms may be submitted with only a comment (no file).
        // Show the bar for those too so every device gets clear feedback.
        var isTaskSubmit = !!form.querySelector(
            'input[name="submit_task"], button[name="submit_task"]'
        );

        if (hasFiles || hasCloudUpload || isTaskSubmit) {
            show(hasFiles || hasCloudUpload ? 'Uploading your files…' : 'Submitting your work…');
        }
    }, true);

    // Hide if a page hides/unloads while the bar is still visible.
    window.addEventListener('pagehide', hide);
})();
