/**
 * Keep the displayed School Year / Semester in sync when an admin changes it.
 * A real change reloads the dashboard so current cards, archives, and filters
 * are rebuilt from the database.
 */
(function () {
    'use strict';

    var periodElement = document.getElementById('academicPeriodBadge');
    if (!periodElement) return;

    var apiUrl = new URL('../api/academic_period.php', window.location.href).href;
    var inFlight = false;

    function readCurrentPeriod() {
        var semester = periodElement.querySelector('.period-semester');
        var schoolYear = periodElement.querySelector('.period-year');

        if (semester && schoolYear) {
            var semesterText = String(semester.textContent || '').trim();
            var schoolYearText = String(schoolYear.textContent || '').trim();
            return (semesterText + (schoolYearText !== '' ? ' | ' + schoolYearText : '')).trim();
        }

        return periodElement.textContent ? periodElement.textContent.trim() : '';
    }

    var lastPeriod = readCurrentPeriod();

    function renderPeriod(period) {
        var periodText = String(period || '').trim();
        var separatorIndex = periodText.indexOf('|');
        var semesterText = separatorIndex === -1 ? periodText : periodText.slice(0, separatorIndex).trim();
        var schoolYearText = separatorIndex === -1 ? '' : periodText.slice(separatorIndex + 1).trim();

        var semester = document.createElement('span');
        semester.className = 'period-semester';
        semester.textContent = semesterText;

        var schoolYear = document.createElement('span');
        schoolYear.className = 'period-year';
        schoolYear.textContent = schoolYearText;

        if (typeof periodElement.replaceChildren === 'function') {
            periodElement.replaceChildren(semester, schoolYear);
        } else {
            periodElement.textContent = '';
            periodElement.appendChild(semester);
            periodElement.appendChild(schoolYear);
        }
    }

    function refreshAcademicPeriod() {
        if (inFlight || document.hidden) return Promise.resolve(null);
        inFlight = true;

        return fetch(apiUrl, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (response) { return response.ok ? response.json() : null; })
            .then(function (data) {
                if (!data || data.ok === false || !data.period) return null;

                var nextPeriod = String(data.period).trim();
                if (nextPeriod === '') return null;

                if (lastPeriod !== '' && nextPeriod !== lastPeriod) {
                    lastPeriod = nextPeriod;
                    renderPeriod(nextPeriod);
                    window.location.reload();
                } else {
                    lastPeriod = nextPeriod;
                    renderPeriod(nextPeriod);
                }

                return data;
            })
            .catch(function () { return null; })
            .finally(function () { inFlight = false; });
    }

    window.refreshAcademicPeriod = refreshAcademicPeriod;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', refreshAcademicPeriod, { once: true });
    } else {
        refreshAcademicPeriod();
    }

    window.setInterval(refreshAcademicPeriod, 15000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) refreshAcademicPeriod();
    });
    window.addEventListener('pageshow', refreshAcademicPeriod);
})();
