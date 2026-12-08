/**
 * NoteSphere - direct-to-Cloudinary uploads
 *
 * Vercel Functions reject request bodies over ~4.5 MB and cannot persist local
 * files. This helper uploads file inputs straight to Cloudinary from the
 * browser, then submits only small hidden URL fields to PHP.
 *
 * When Cloudinary is not configured the helper does nothing, so local XAMPP
 * development keeps using normal $_FILES uploads.
 */
(function () {
    'use strict';

    var scriptUrl = document.currentScript ? document.currentScript.src : '';
    var configUrl = scriptUrl
        ? new URL('../api/cloudinary_config.php', scriptUrl).href
        : '/api/cloudinary_config.php';

    var configPromise = null;
    var busy = false;

    // Capture the native fetch BEFORE we override window.fetch below.
    // uploadFile() must use this native reference; if it used the overridden
    // window.fetch, the FormData would be intercepted again and again
    // (prepareFormData -> uploadFile -> fetch -> override -> ...), causing an
    // infinite loop that makes every upload hang.
    var nativeFetch = typeof window.fetch === 'function'
        ? window.fetch.bind(window)
        : null;

    // Max 1 GB per file - matches the server-side limit on uploads.
    var MAX_FILE_BYTES = 1024 * 1024 * 1024;
    var CONFIG_TIMEOUT_MS = 8000;

    function formatBytes(bytes) {
        if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(2) + ' GB';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(2) + ' MB';
        if (bytes >= 1024) return (bytes / 1024).toFixed(2) + ' KB';
        return bytes + ' bytes';
    }

    function checkFileSize(file) {
        if (file && typeof file.size === 'number' && file.size > MAX_FILE_BYTES) {
            throw new Error(
                'The file "' + (file.name || 'upload') + '" is '
                + formatBytes(file.size) + '. The maximum allowed size is 1 GB.'
            );
        }
    }

    function getConfig() {
        if (!configPromise) {
            configPromise = new Promise(function (resolve) {
                var settled = false;
                var timer = setTimeout(function () {
                    if (!settled) { settled = true; resolve(null); }
                }, CONFIG_TIMEOUT_MS);

                fetch(configUrl, { credentials: 'same-origin' })
                    .then(function (response) { return response.ok ? response.json() : null; })
                    .catch(function () { return null; })
                    .then(function (config) {
                        if (!settled) { settled = true; clearTimeout(timer); resolve(config); }
                    });
            });
        }

        return configPromise;
    }

    function folderForPage() {
        var path = window.location.pathname.replace(/\/[^/]*$/, '');
        var segment = path.split('/').filter(Boolean).pop() || 'uploads';
        return segment.replace(/[^A-Za-z0-9_-]/g, '') || 'uploads';
    }

    function loadingBar() {
        return window.NSLoadingBar || null;
    }

    function showBusy(text) {
        // Single upload indicator: reuse the top loading bar (window.NSLoadingBar).
        // Do NOT create a second popup; only one progress UI should appear.
        var bar = loadingBar();
        if (bar) {
            bar.show(text);
        }

        // Remove any legacy bottom popup left over from older versions.
        var el = document.getElementById('ns-upload-busy');
        if (el && el.parentNode) {
            el.parentNode.removeChild(el);
        }
    }

    function hideBusy() {
        var bar = loadingBar();
        if (bar) {
            bar.hide();
        }

        // Remove any legacy bottom popup left over from older versions.
        var el = document.getElementById('ns-upload-busy');
        if (el && el.parentNode) {
            el.parentNode.removeChild(el);
        }
    }

    var MAX_UPLOAD_ATTEMPTS = 3;

    function uploadRetryDelay(attempt) {
        var ms = Math.min(4000, 500 * Math.pow(2, attempt));
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    function uploadTimeoutMs(file) {
        var sizeMb = file && typeof file.size === 'number' ? file.size / 1048576 : 0;
        // Large voice recordings, documents, and videos need more time. Do not
        // reject merely because a slow connection is still transferring data.
        return Math.max(120000, Math.min(600000, 60000 + sizeMb * 3000));
    }

    function uploadFile(file, config) {
        // Reject oversized files before uploading so the page never hangs.
        checkFileSize(file);

        var form = new FormData();
        form.append('file', file, file.name || 'upload');
        form.append('upload_preset', config.uploadPreset);

        if (config.folder) {
            form.append('folder', config.folder + '/' + folderForPage());
        }

        // Unsigned Cloudinary upload presets reject `use_filename` and
        // `unique_filename` ("parameter is not allowed when using unsigned
        // upload; only upload_preset..."). Omit them; Cloudinary generates
        // a safe unique public id. The original name is still sent to PHP
        // separately as `<field>__name`, so previews keep the real filename.

        var endpoint = 'https://api.cloudinary.com/v1_1/'
            + encodeURIComponent(config.cloudName)
            + '/auto/upload';

        if (!nativeFetch) {
            return Promise.reject(new Error('This browser does not support uploads.'));
        }

        // Use the NATIVE fetch so our own window.fetch override does not
        // intercept this Cloudinary request and recurse infinitely.
        // Retry only transient network/server/rate-limit failures. Invalid file
        // type, oversized files, and other permanent rejections return at once.
        var timeoutMs = uploadTimeoutMs(file);

        function attempt(attemptNumber) {
            var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            var timer = null;
            var timedOut = false;

            if (controller) {
                timer = setTimeout(function () {
                    timedOut = true;
                    controller.abort();
                }, timeoutMs);
            }

            var request = {
                method: 'POST',
                body: form
            };
            if (controller) request.signal = controller.signal;

            function clearTimer() {
                if (timer) clearTimeout(timer);
            }

            return nativeFetch(endpoint, request)
                .then(function (response) {
                    return response.json().then(function (data) {
                        if (!response.ok || !data.secure_url) {
                            var message = data && data.error && data.error.message
                                ? data.error.message
                                : 'Cloud upload failed.';
                            var error = new Error(message);
                            error.transient = response.status === 408
                                || response.status === 429
                                || response.status >= 500;
                            error.permanent = !error.transient;
                            throw error;
                        }

                        return data.secure_url;
                    }, function (parseError) {
                        var error = new Error('The upload server returned an unreadable response. Please try again.');
                        error.transient = true;
                        error.cause = parseError;
                        throw error;
                    });
                }, function (networkError) {
                    var error = networkError instanceof Error ? networkError : new Error(String(networkError));
                    error.transient = true;
                    if (timedOut) error.message = 'Upload timed out. Check your connection/signal and try again.';
                    throw error;
                })
                .catch(function (error) {
                    clearTimer();

                    if (attemptNumber + 1 < MAX_UPLOAD_ATTEMPTS && error.transient && !error.permanent) {
                        showBusy('Upload was interrupted. Retrying…');
                        return uploadRetryDelay(attemptNumber).then(function () {
                            return attempt(attemptNumber + 1);
                        });
                    }

                    if (timedOut) {
                        error.message = 'Upload timed out. Check your connection/signal and try again.';
                    }
                    throw error;
                })
                .then(function (result) {
                    clearTimer();
                    return result;
                }, function (error) {
                    clearTimer();
                    throw error;
                });
        }

        return attempt(0);
    }

    function baseFieldName(name) {
        return String(name || 'file').replace(/\[\]$/, '');
    }

    function appendHidden(container, name, value) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;

        if (container && typeof container.appendChild === 'function') {
            container.appendChild(input);
        }

        return input;
    }

    /**
     * Upload every file input in a form and replace it with hidden URL fields.
     */
    function prepareForm(form, config) {
        var inputs = Array.prototype.slice.call(
            form.querySelectorAll('input[type="file"]')
        ).filter(function (input) {
            return input.files && input.files.length > 0;
        });

        if (!inputs.length) {
            return Promise.resolve(false);
        }

        var queue = [];
        var total = 0;

        inputs.forEach(function (input) {
            total += input.files.length;
        });

        var done = 0;

        inputs.forEach(function (input) {
            var multiple = input.multiple || /\[\]$/.test(input.name || '');
            var base = baseFieldName(input.name);

            Array.prototype.forEach.call(input.files, function (file) {
                queue.push(function () {
                    return uploadFile(file, config).then(function (url) {
                        done += 1;
                        showBusy('Uploading file ' + done + ' of ' + total + '...');
                        var bar = loadingBar();
                        if (bar) bar.progress(Math.round((done / total) * 100));

                        if (multiple) {
                            appendHidden(form, base + '__urls[]', url);
                            appendHidden(form, base + '__names[]', file.name || 'file');
                            appendHidden(form, base + '__sizes[]', String(file.size || 0));
                            appendHidden(form, base + '__types[]', file.type || '');
                        } else {
                            appendHidden(form, base + '__url', url);
                            appendHidden(form, base + '__name', file.name || 'file');
                            appendHidden(form, base + '__size', String(file.size || 0));
                            appendHidden(form, base + '__type', file.type || '');
                        }
                    });
                });
            });

            // Prevent the (now uploaded) files from being sent through Vercel.
            // Also drop the HTML "required" flag so the browser does not block
            // the second submission after the file input has been cleared.
            input.required = false;
            input.removeAttribute('required');
            input.value = '';
        });

        return queue.reduce(function (promise, task) {
            return promise.then(task);
        }, Promise.resolve()).then(function () {
            return true;
        });
    }

    /**
     * Convert a FormData instance used by fetch/XHR.
     */
    function prepareFormData(formData, config) {
        var files = [];
        var entries = [];

        formData.forEach(function (value, key) {
            if (typeof Blob !== 'undefined' && value instanceof Blob) {
                files.push({ key: key, file: value, name: value.name || key + '.bin' });
            } else {
                entries.push([key, value]);
            }
        });

        if (!files.length) {
            return Promise.resolve(formData);
        }

        var total = files.length;
        var done = 0;

        return files.reduce(function (promise, item) {
            return promise.then(function () {
                return uploadFile(item.file, config).then(function (url) {
                    done += 1;
                    showBusy('Uploading file ' + done + ' of ' + total + '...');
                    var base = baseFieldName(item.key);
                    var multiple = /\[\]$/.test(item.key);

                    if (multiple) {
                        entries.push([base + '__urls[]', url]);
                        entries.push([base + '__names[]', item.file.name || 'file']);
                        entries.push([base + '__sizes[]', String(item.file.size || 0)]);
                        entries.push([base + '__types[]', item.file.type || '']);
                    } else {
                        entries.push([base + '__url', url]);
                        entries.push([base + '__name', item.file.name || 'file']);
                        entries.push([base + '__size', String(item.file.size || 0)]);
                        entries.push([base + '__type', item.file.type || '']);
                    }
                });
            });
        }, Promise.resolve()).then(function () {
            var next = new FormData();
            entries.forEach(function (pair) {
                next.append(pair[0], pair[1]);
            });

            return next;
        });
    }

    function install() {
        getConfig().then(function (config) {
            if (!config || !config.enabled) {
                return;
            }

            window.NOTESPHERE_CLOUDINARY = config;

            // 1. Normal HTML form submissions.
            document.addEventListener('submit', function (event) {
                var form = event.target;

                if (!(form instanceof HTMLFormElement) || busy || form.dataset.nsCloudReady === '1') {
                    return;
                }

                var hasFiles = Array.prototype.some.call(
                    form.querySelectorAll('input[type="file"]'),
                    function (input) { return input.files && input.files.length > 0; }
                );

                if (!hasFiles) {
                    return;
                }

                // Remember which button was clicked. requestSubmit() without a
                // submitter drops that button's name/value (e.g. submit_task),
                // so server-side `isset($_POST['...'])` checks would fail.
                var submitter = event.submitter || null;

                event.preventDefault();
                busy = true;
                showBusy('Uploading your files…');

                prepareForm(form, config)
                    .then(function () {
                        form.dataset.nsCloudReady = '1';
                        busy = false;
                        hideBusy();

                        try {
                            if (typeof form.requestSubmit === 'function' && submitter) {
                                form.requestSubmit(submitter);
                            } else if (typeof form.requestSubmit === 'function') {
                                // Fallback: re-create the submit button's data as
                                // a hidden field so the server still sees it.
                                var button = form.querySelector('button[type="submit"][name]');
                                if (button && button.name && !form.querySelector('input[name="' + button.name + '"]')) {
                                    var hidden = document.createElement('input');
                                    hidden.type = 'hidden';
                                    hidden.name = button.name;
                                    hidden.value = button.value || '1';
                                    form.appendChild(hidden);
                                }
                                form.requestSubmit();
                            } else {
                                HTMLFormElement.prototype.submit.call(form);
                            }
                        } catch (submitError) {
                            HTMLFormElement.prototype.submit.call(form);
                        }
                    })
                    .catch(function (error) {
                        busy = false;
                        hideBusy();
                        window.alert(error.message || 'The file upload failed. Please try again.');
                    });
            }, true);

            // 2. fetch(FormData) used by the chat and AJAX pages.
            // Use the module-level native fetch captured at load time;
            // window.fetch is now the overridden version.
            if (typeof nativeFetch === 'function') {
                window.fetch = function (input, init) {
                    if (init && typeof FormData !== 'undefined' && init.body instanceof FormData) {
                        return getConfig().then(function (cfg) {
                            if (!cfg || !cfg.enabled) {
                                return nativeFetch.call(window, input, init);
                            }

                            return prepareFormData(init.body, cfg).then(function (body) {
                                var nextInit = Object.assign({}, init, { body: body });
                                return nativeFetch.call(window, input, nextInit);
                            }).finally(hideBusy);
                        });
                    }

                    return nativeFetch.call(window, input, init);
                };
            }

            // 3. XMLHttpRequest(FormData) fallback.
            if (window.XMLHttpRequest && window.XMLHttpRequest.prototype.send) {
                var nativeSend = window.XMLHttpRequest.prototype.send;

                window.XMLHttpRequest.prototype.send = function (body) {
                    var xhr = this;

                    if (typeof FormData !== 'undefined' && body instanceof FormData) {
                        getConfig().then(function (cfg) {
                            if (!cfg || !cfg.enabled) {
                                nativeSend.call(xhr, body);
                                return;
                            }

                            prepareFormData(body, cfg).then(function (nextBody) {
                                nativeSend.call(xhr, nextBody);
                            }).catch(function (error) {
                                hideBusy();
                                xhr.dispatchEvent(new ProgressEvent('error'));
                                window.alert(error.message || 'The file upload failed. Please try again.');
                            });
                        });

                        return;
                    }

                    nativeSend.call(xhr, body);
                };
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install);
    } else {
        install();
    }

    window.NSUpload = {
        config: getConfig,
        uploadFile: function (file) {
            return getConfig().then(function (config) {
                if (!config || !config.enabled) {
                    throw new Error('Cloudinary is not configured.');
                }

                return uploadFile(file, config);
            });
        }
    };
})();
