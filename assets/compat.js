/*
 * NoteSphere - browser compatibility helpers
 * ---------------------------------------------------------------------------
 * Quality model: COMPATIBILITY
 *
 * Small, ES5-only polyfills for APIs the application uses. They never replace
 * a native implementation and never throw: if a browser is too old, the page
 * still loads and a console hint is shown instead.
 *
 * Loaded by dashboard-theme-head.js (dashboard pages), offline.html and the
 * service worker cache.
 */
(function (window, document) {
    'use strict';

    if (!window || !document) {
        return;
    }

    // --- Object helpers ---------------------------------------------------
    if (!Object.entries) {
        Object.entries = function (object) {
            var entries = [];
            var keys = Object.keys(object || {});
            for (var i = 0; i < keys.length; i++) {
                entries.push([keys[i], object[keys[i]]]);
            }
            return entries;
        };
    }

    if (!Object.values) {
        Object.values = function (object) {
            var values = [];
            var keys = Object.keys(object || {});
            for (var i = 0; i < keys.length; i++) {
                values.push(object[keys[i]]);
            }
            return values;
        };
    }

    if (!Object.fromEntries) {
        Object.fromEntries = function (entries) {
            var result = {};
            var list = entries || [];
            for (var i = 0; i < list.length; i++) {
                result[list[i][0]] = list[i][1];
            }
            return result;
        };
    }

    // --- Array helpers ----------------------------------------------------
    if (!Array.prototype.flat) {
        Array.prototype.flat = function (depth) {
            var maxDepth = depth === undefined ? 1 : Number(depth);
            var output = [];
            (function flatten(items, level) {
                for (var i = 0; i < items.length; i++) {
                    if (Array.isArray(items[i]) && level > 0) {
                        flatten(items[i], level - 1);
                    } else {
                        output.push(items[i]);
                    }
                }
            })(this, maxDepth);
            return output;
        };
    }

    if (!Array.prototype.flatMap) {
        Array.prototype.flatMap = function (callback, thisArg) {
            return this.map(callback, thisArg).flat(1);
        };
    }

    // --- DOM helpers ------------------------------------------------------
    var elementProto = window.Element && window.Element.prototype;

    if (elementProto && !elementProto.matches) {
        var vendorMatches = elementProto.msMatchesSelector
            || elementProto.webkitMatchesSelector
            || elementProto.mozMatchesSelector
            || null;

        elementProto.matches = vendorMatches || function (selector) {
            var nodes = (this.document || this.ownerDocument).querySelectorAll(selector);
            var index = nodes.length;
            while (--index >= 0) {
                if (nodes[index] === this) {
                    return true;
                }
            }
            return false;
        };
    }

    if (elementProto && !elementProto.closest && elementProto.matches) {
        elementProto.closest = function (selector) {
            var node = this;
            while (node && node.nodeType === 1) {
                if (node.matches(selector)) {
                    return node;
                }
                node = node.parentElement || node.parentNode;
            }
            return null;
        };
    }

    // --- String helpers ---------------------------------------------------
    if (!String.prototype.padStart) {
        String.prototype.padStart = function (targetLength, padString) {
            var value = String(this);
            var pad = padString === undefined ? ' ' : String(padString);
            var needed = Number(targetLength) - value.length;
            if (needed <= 0 || pad === '') {
                return value;
            }
            var filler = '';
            while (filler.length < needed) {
                filler += pad;
            }
            return filler.slice(0, needed) + value;
        };
    }

    if (!String.prototype.replaceAll) {
        String.prototype.replaceAll = function (search, replacement) {
            var value = String(this);
            if (Object.prototype.toString.call(search) === '[object RegExp]') {
                return value.replace(search, replacement);
            }
            return value.split(String(search)).join(String(replacement));
        };
    }

    // --- Promise helpers --------------------------------------------------
    if (window.Promise && !Promise.allSettled) {
        Promise.allSettled = function (iterable) {
            var items = [];
            try {
                items = Array.prototype.slice.call(iterable || []);
            } catch (e) {
                items = [];
            }
            return Promise.all(items.map(function (item) {
                return Promise.resolve(item).then(
                    function (value) {
                        return { status: 'fulfilled', value: value };
                    },
                    function (reason) {
                        return { status: 'rejected', reason: reason };
                    }
                );
            }));
        };
    }

    // --- Misc helpers -----------------------------------------------------
    if (!Number.isFinite) {
        Number.isFinite = function (value) {
            return typeof value === 'number' && isFinite(value);
        };
    }

    if (!window.structuredClone) {
        window.structuredClone = function (value) {
            if (value === null || value === undefined || typeof value !== 'object') {
                return value;
            }
            try {
                return JSON.parse(JSON.stringify(value));
            } catch (e) {
                return value;
            }
        };
    }

    if (!window.fetch) {
        try {
            window.console.warn('NoteSphere: this browser does not support fetch(). Some features need a newer browser.');
        } catch (e) {}
    }
})(window, document);
