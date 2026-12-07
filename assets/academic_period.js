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
    var lastPeriod = periodElement.textContent ? periodElement.textContent.trim() : '';
    var inFlight = false;

    function renderPeriod(period) {
        periodElement.textContent = period;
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
