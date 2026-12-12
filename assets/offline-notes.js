/* NoteSphere - per-device Saved Offline notes.
   Nothing is sent back online; files and note details stay in this browser. */
(function () {
    'use strict';

    var DB_NAME = 'notesphere_offline_notes';
    var STORE = 'notes';
    var dbPromise = null;

    function openDb() {
        if (dbPromise) return dbPromise;

        dbPromise = new Promise(function (resolve, reject) {
            var request = window.indexedDB.open(DB_NAME, 1);

            request.onupgradeneeded = function () {
                var db = request.result;
                if (!db.objectStoreNames.contains(STORE)) {
                    db.createObjectStore(STORE, { keyPath: 'id' });
                }
            };

            request.onsuccess = function () { resolve(request.result); };
            request.onerror = function () { reject(request.error || new Error('IndexedDB failed')); };
        });

        return dbPromise;
    }

    function withStore(mode, run) {
        return openDb().then(function (db) {
            return new Promise(function (resolve, reject) {
                var tx = db.transaction(STORE, mode);
                var store = tx.objectStore(STORE);
                var result = run(store);

                tx.oncomplete = function () { resolve(result); };
                tx.onerror = function () { reject(tx.error); };
            });
        });
    }

    function getAll() {
        return withStore('readonly', function (store) {
            return new Promise(function (resolve, reject) {
                var request = store.getAll();
                request.onsuccess = function () { resolve(request.result || []); };
                request.onerror = function () { reject(request.error); };
            });
        }).then(function (rows) {
            return (rows || []).sort(function (a, b) { return (b.savedAt || 0) - (a.savedAt || 0); });
        });
    }

    function put(row) {
        return withStore('readwrite', function (store) { store.put(row); });
    }

    function remove(id) {
        return withStore('readwrite', function (store) { store.delete(Number(id)); });
    }

    function notify(title, text, icon) {
        if (window.Swal) {
            Swal.fire({
                icon: icon || 'success',
                title: title,
                text: text,
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2800,
                timerProgressBar: true
            });
        }
    }

    function registerOfflineShell() {
        if (!('serviceWorker' in navigator)) return;

        try {
            var scope = new URL('./', document.baseURI).pathname;
            var swUrl = new URL('saved_offline_sw.js', document.baseURI).href;
            navigator.serviceWorker.register(swUrl, { scope: scope }).catch(function () {});
        } catch (e) {}
    }

    async function fetchCopy(url) {
        if (!url) return null;

        try {
            var absolute = new URL(url, document.baseURI).href;
            var response = await fetch(absolute, { credentials: 'same-origin', cache: 'no-cache' });
            if (!response.ok) return null;
            return await response.blob();
        } catch (e) {
            return null;
        }
    }

    async function saveButton(button) {
        if (!window.indexedDB) {
            notify('Offline storage unavailable', 'This browser cannot save offline copies.', 'warning');
            return;
        }

        var id = Number(button.dataset.noteId || 0);
        if (!id) {
            notify('Cannot save', 'This note cannot be saved offline.', 'warning');
            return;
        }

        // Warm the browser cache too, then store a real copy in IndexedDB.
        var fileUrl = button.dataset.fileUrl || '';
        var record = {
            id: id,
            title: button.dataset.noteTitle || 'Note',
            description: button.dataset.noteDescription || '',
            institute: button.dataset.noteInstitute || '',
            uploader: button.dataset.noteUploader || 'Student',
            url: button.dataset.noteUrl || '',
            fileUrl: fileUrl,
            fileName: button.dataset.fileName || ('note-' + id),
            extension: (button.dataset.noteExt || '').toLowerCase(),
            savedAt: Date.now(),
            blob: null,
            blobType: ''
        };

        button.disabled = true;
        var originalHtml = button.innerHTML;
        button.textContent = 'Saving offline…';

        try {
            var blob = await fetchCopy(fileUrl);
            if (blob) {
                record.blob = blob;
                record.blobType = blob.type || '';
            }

            await put(record);
            registerOfflineShell();
            notify('Saved to Offline', 'A copy of "' + record.title + '" is available offline.', 'success');
        } catch (e) {
            notify('Unable to save', 'The offline copy could not be saved on this device.', 'error');
        } finally {
            button.disabled = false;
            button.innerHTML = originalHtml;
        }
    }

    function openCopy(row, download) {
        if (!row.blob) {
            notify('No file copy', 'This note has metadata but no saved file. Re-save it while online.', 'warning');
            return;
        }

        var objectUrl = URL.createObjectURL(row.blob);

        if (download) {
            var anchor = document.createElement('a');
            anchor.href = objectUrl;
            anchor.download = row.fileName || ('note-' + row.id);
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            setTimeout(function () { URL.revokeObjectURL(objectUrl); }, 1000);
            return;
        }

        var opened = window.open(objectUrl, '_blank');
        if (!opened) {
            var link = document.createElement('a');
            link.href = objectUrl;
            link.target = '_blank';
            link.rel = 'noopener';
            document.body.appendChild(link);
            link.click();
            link.remove();
        }
        setTimeout(function () { URL.revokeObjectURL(objectUrl); }, 60000);
    }

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest && event.target.closest('[data-note-action="save-offline"]');
        if (!trigger) return;

        event.preventDefault();
        event.stopPropagation();
        saveButton(trigger);
    });

    window.NoteSphereOffline = {
        list: getAll,
        remove: remove,
        saveButton: saveButton,
        openCopy: openCopy,
        registerOfflineShell: registerOfflineShell
    };
})();
