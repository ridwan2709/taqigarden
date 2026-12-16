/**
 * Shared client-side data export & toast notification utilities for Taqi Garden Dashboard.
 * Exposed globally via window.TaqiExport so dynamic module fragments in dashboard.html
 * can reuse it without relative-import issues under blob URLs.
 */
(function (global) {
    'use strict';

    /**
     * Format Firestore Timestamp, Date, or date-like value into "YYYY-MM-DD HH:mm:ss".
     * @param {*} value
     * @returns {string}
     */
    function formatTimestamp(value) {
        if (!value) return '';
        var dateObj = null;

        if (typeof value.toDate === 'function') {
            dateObj = value.toDate();
        } else if (typeof value === 'object' && typeof value.seconds === 'number') {
            dateObj = new Date(value.seconds * 1000);
        } else if (value instanceof Date) {
            dateObj = value;
        } else if (typeof value === 'string' || typeof value === 'number') {
            var parsed = new Date(value);
            if (!isNaN(parsed.getTime())) {
                dateObj = parsed;
            }
        }

        if (!dateObj || isNaN(dateObj.getTime())) {
            return '';
        }

        var pad = function (n) {
            return n < 10 ? '0' + n : String(n);
        };

        return (
            dateObj.getFullYear() + '-' +
            pad(dateObj.getMonth() + 1) + '-' +
            pad(dateObj.getDate()) + ' ' +
            pad(dateObj.getHours()) + ':' +
            pad(dateObj.getMinutes()) + ':' +
            pad(dateObj.getSeconds())
        );
    }

    /**
     * Return current local date string "YYYY-MM-DD" for export filenames.
     * @returns {string}
     */
    function getDateStamp() {
        var now = new Date();
        var pad = function (n) {
            return n < 10 ? '0' + n : String(n);
        };
        return now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
    }

    /**
     * Escape a cell value safely for CSV (RFC 4180 + formula injection protection).
     * @param {*} value
     * @returns {string}
     */
    function escapeCsvCell(value) {
        if (value === null || value === undefined) {
            return '""';
        }

        var isNumeric = typeof value === 'number' && isFinite(value);
        var str = String(value);

        // Guard against spreadsheet formula injection on string values
        if (!isNumeric && /^[=+\-@\t\r]/.test(str)) {
            str = "'" + str;
        }

        str = str.replace(/"/g, '""');
        return '"' + str + '"';
    }

    /**
     * Convert rows into a UTF-8 BOM CSV string using the provided column definitions.
     * @param {Array<Object>} rows
     * @param {Array<{header: string, value: function(Object, number): *}>} columns
     * @returns {string}
     */
    function buildCsv(rows, columns) {
        var lines = [];
        lines.push(columns.map(function (col) {
            return escapeCsvCell(col.header);
        }).join(','));

        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            var cells = columns.map(function (col) {
                return escapeCsvCell(col.value(row, i));
            });
            lines.push(cells.join(','));
        }

        // UTF-8 BOM ensures Excel recognizes UTF-8 characters properly
        return '\uFEFF' + lines.join('\r\n');
    }

    /**
     * Normalize Firestore objects (including Timestamps) into JSON-serializable plain objects.
     * @param {*} value
     * @returns {*}
     */
    function normalizeForJson(value) {
        if (value === null || value === undefined) {
            return value;
        }
        if (typeof value.toDate === 'function' || (typeof value === 'object' && typeof value.seconds === 'number')) {
            return formatTimestamp(value);
        }
        if (value instanceof Date) {
            return formatTimestamp(value);
        }
        if (Array.isArray(value)) {
            return value.map(normalizeForJson);
        }
        if (typeof value === 'object') {
            var out = {};
            var keys = Object.keys(value);
            for (var i = 0; i < keys.length; i++) {
                var k = keys[i];
                out[k] = normalizeForJson(value[k]);
            }
            return out;
        }
        return value;
    }

    /**
     * Trigger a browser file download from string content.
     * @param {string} content
     * @param {string} mimeType
     * @param {string} filename
     */
    function triggerDownload(content, mimeType, filename) {
        var blob = new Blob([content], { type: mimeType });
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.href = url;
        link.download = filename;
        link.style.display = 'none';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 1000);
    }

    /**
     * Display a custom non-blocking toast notification (replaces native alert()).
     * @param {string} message
     * @param {'success'|'warning'|'error'} type
     */
    function showToast(message, type) {
        var existing = document.getElementById('taqiToastContainer');
        if (!existing) {
            existing = document.createElement('div');
            existing.id = 'taqiToastContainer';
            existing.className = 'fixed top-5 right-5 z-[100] flex flex-col gap-2 max-w-sm w-full pointer-events-none px-4 sm:px-0';
            document.body.appendChild(existing);
        }

        var toneClasses = {
            success: 'bg-[#2d4a3e] text-white border-[#4f7962]',
            warning: 'bg-amber-600 text-white border-amber-500',
            error: 'bg-red-600 text-white border-red-500'
        };
        var tone = toneClasses[type] || toneClasses.success;

        var iconSvg = '';
        if (type === 'warning') {
            iconSvg = '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/></svg>';
        } else if (type === 'error') {
            iconSvg = '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008zM21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>';
        } else {
            iconSvg = '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>';
        }

        var toast = document.createElement('div');
        toast.setAttribute('role', 'status');
        toast.className = 'pointer-events-auto flex items-center gap-3 px-4 py-3 rounded-xl shadow-lg border text-sm font-medium transition-all duration-200 opacity-0 translate-y-2 ' + tone;

        var iconWrapper = document.createElement('span');
        iconWrapper.innerHTML = iconSvg;

        var textEl = document.createElement('span');
        textEl.className = 'flex-1 leading-snug';
        textEl.textContent = message;

        toast.appendChild(iconWrapper);
        toast.appendChild(textEl);
        existing.appendChild(toast);

        requestAnimationFrame(function () {
            toast.classList.remove('opacity-0', 'translate-y-2');
        });

        setTimeout(function () {
            toast.classList.add('opacity-0', '-translate-y-2');
            setTimeout(function () {
                if (toast.parentNode) {
                    toast.parentNode.removeChild(toast);
                }
            }, 220);
        }, 3200);
    }

    /**
     * Wire up a reusable Export dropdown widget for a dashboard module.
     * @param {Object} config
     * @param {string} config.buttonId
     * @param {string} config.menuId
     * @param {string} config.containerId
     * @param {string} config.countLabelId
     * @param {string} config.csvOptionId
     * @param {string} config.jsonOptionId
     * @param {string} config.filenamePrefix
     * @param {string} config.entityLabel
     * @param {function(): {rows: Array<Object>, isFiltered: boolean}} config.getData
     * @param {Array<{header: string, value: function(Object, number): *}>} config.csvColumns
     */
    function bindExportMenu(config) {
        var btn = document.getElementById(config.buttonId);
        var menu = document.getElementById(config.menuId);
        var container = document.getElementById(config.containerId);
        var countLabel = document.getElementById(config.countLabelId);
        var csvBtn = document.getElementById(config.csvOptionId);
        var jsonBtn = document.getElementById(config.jsonOptionId);

        if (!btn || !menu || !container || btn.dataset.exportBound === 'true') {
            return;
        }
        btn.dataset.exportBound = 'true';

        var updateCountLabel = function () {
            if (!countLabel) return;
            var snapshot = config.getData();
            var total = snapshot.rows ? snapshot.rows.length : 0;
            countLabel.textContent = snapshot.isFiltered
                ? total + ' ' + config.entityLabel + ' (hasil filter)'
                : total + ' ' + config.entityLabel + ' tersimpan';
        };

        var closeMenu = function () {
            menu.classList.add('hidden');
            btn.setAttribute('aria-expanded', 'false');
        };

        var toggleMenu = function (e) {
            e.stopPropagation();
            var willOpen = menu.classList.contains('hidden');
            if (willOpen) {
                updateCountLabel();
                menu.classList.remove('hidden');
                btn.setAttribute('aria-expanded', 'true');
            } else {
                closeMenu();
            }
        };

        var runExport = function (format) {
            closeMenu();
            btn.disabled = true;
            try {
                var snapshot = config.getData();
                var rows = snapshot.rows || [];
                if (rows.length === 0) {
                    showToast('Tidak ada data ' + config.entityLabel + ' untuk diekspor.', 'warning');
                    return;
                }

                var dateStamp = getDateStamp();
                if (format === 'csv') {
                    var csvContent = buildCsv(rows, config.csvColumns);
                    triggerDownload(
                        csvContent,
                        'text/csv;charset=utf-8;',
                        config.filenamePrefix + '-' + dateStamp + '.csv'
                    );
                    showToast('Berhasil mengekspor ' + rows.length + ' ' + config.entityLabel + ' ke CSV.', 'success');
                } else {
                    var jsonPayload = JSON.stringify(normalizeForJson(rows), null, 2);
                    triggerDownload(
                        jsonPayload,
                        'application/json;charset=utf-8;',
                        config.filenamePrefix + '-' + dateStamp + '.json'
                    );
                    showToast('Berhasil mengekspor ' + rows.length + ' ' + config.entityLabel + ' ke JSON.', 'success');
                }
            } catch (err) {
                console.error('Export error:', err);
                showToast('Gagal mengekspor data. Silakan coba lagi.', 'error');
            } finally {
                btn.disabled = false;
            }
        };

        btn.addEventListener('click', toggleMenu);
        if (csvBtn) {
            csvBtn.addEventListener('click', function () {
                runExport('csv');
            });
        }
        if (jsonBtn) {
            jsonBtn.addEventListener('click', function () {
                runExport('json');
            });
        }

        document.addEventListener('click', function (e) {
            if (!container.contains(e.target)) {
                closeMenu();
            }
        });
    }

    global.TaqiExport = {
        formatTimestamp: formatTimestamp,
        buildCsv: buildCsv,
        showToast: showToast,
        bindExportMenu: bindExportMenu
    };
})(window);
