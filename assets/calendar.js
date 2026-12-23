import { Calendar } from '@fullcalendar/core';
import dayGridPlugin from '@fullcalendar/daygrid';
import timeGridPlugin from '@fullcalendar/timegrid';
import interactionPlugin from '@fullcalendar/interaction';
import listPlugin from '@fullcalendar/list';
// Traductions (boutons, titres, jours) : la chaîne 'fr' seule ne suffit pas, il faut charger la locale.
import frLocale from '@fullcalendar/core/locales/fr';

let calendar;

document.addEventListener('DOMContentLoaded', function () {
    const calendarEl = document.getElementById('calendar');
    if (!calendarEl) return;

    const filters = window.calendarFilters;
    if (filters) {
        const cleanerSelect = document.getElementById('filter-cleaner');
        const ownerSelect = document.getElementById('filter-owner');
        if (cleanerSelect) {
            filters.cleaners.forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.id;
                opt.text = c.name;
                cleanerSelect.appendChild(opt);
            });
        }
        if (ownerSelect) {
            filters.owners.forEach(o => {
                const opt = document.createElement('option');
                opt.value = o.id;
                opt.text = o.name;
                ownerSelect.appendChild(opt);
            });
        }
    }

    const isMobile = window.matchMedia('(max-width: 768px)').matches;

    calendar = new Calendar(calendarEl, {
        plugins: [dayGridPlugin, timeGridPlugin, listPlugin, interactionPlugin],
        initialView: isMobile ? 'listWeek' : 'dayGridMonth',
        locale: frLocale,
        firstDay: 1, // semaine du lundi au dimanche
        buttonText: { today: "Aujourd'hui", month: 'Mois', week: 'Semaine', day: 'Jour', list: 'Liste' },
        allDayText: 'Journée',
        noEventsText: 'Aucune mission',
        
        height: isMobile ? 480 : 700,
        dayMaxEvents: isMobile ? false : 2,
        eventDisplay: 'block',
        eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: 'dayGridMonth,timeGridWeek,timeGridDay'
        },
        editable: Boolean(calendarEl.dataset.csrfMove),
        slotMinTime: '07:00:00',
        slotMaxTime: '20:00:00',
        events: '/api/calendar/events',
        eventClick: function(info) {
            const eventId = info.event.id;

            if (!eventId.startsWith('cr_')) {
                return;
            }

            const realId = eventId.replace('cr_', '');
            fetch('/api/calendar/events/' + realId + '/open', { method: 'POST', headers: { 'X-CSRF-Token': calendarEl.dataset.csrfOpen || '' } }).catch(() => {});
            openMissionModal(realId);
        },

        
        eventDrop: function(info) {
            const eventId = info.event.id;
            if (!eventId.startsWith('cr_')) {
                info.revert();
                return;
            }
            const realId = eventId.replace('cr_', '');
            fetch('/api/calendar/events/' + realId + '/move', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': calendarEl.dataset.csrfMove || '' },
                body: JSON.stringify({ start: info.event.start.toISOString() })
            })
            .then(response => response.json())
            .then(data => {
                if (!data.success) {
                    alert('Erreur lors du déplacement : ' + (data.error || 'inconnue'));
                    info.revert();
                } else if (data.warning) {
                    alert(data.warning);
                }
            })
            .catch(() => {
                alert('Erreur réseau lors du déplacement.');
                info.revert();
            });
        }
    });

    calendar.render();
});

window.applyFilters = function() {
    const params = new URLSearchParams();
    params.set('cleaner', document.getElementById('filter-cleaner')?.value || '');
    params.set('owner', document.getElementById('filter-owner')?.value || '');
    // Session 3, point 34 : logement, statut, secteur.
    document.querySelectorAll('[data-cal-filter]').forEach(function (s) { if (s.value) { params.set(s.dataset.calFilter, s.value); } });
    calendar.removeAllEventSources();
    calendar.addEventSource('/api/calendar/events?' + params.toString());
};

window.resetFilters = function() {
    document.getElementById('filter-cleaner').value = '';
    document.getElementById('filter-owner').value = '';
    document.querySelectorAll('[data-cal-filter]').forEach(function (s) { s.value = ''; });
    calendar.removeAllEventSources();
    calendar.addEventSource('/api/calendar/events');
};

window.openMissionModal = function(id) {
    fetch('/api/calendar/events/' + id + '/details')
        .then(response => response.json())
        .then(data => {
            if (data.error) {
                alert(data.error);
                return;
            }
            document.getElementById('mission-modal-property').textContent = data.property;
            document.getElementById('mission-modal-service').textContent = data.service;
            document.getElementById('mission-modal-date').textContent = data.date;
            document.getElementById('mission-modal-time').textContent = data.time;
            document.getElementById('mission-modal-status').textContent = data.statusLabel || data.status;
            document.getElementById('mission-modal-cleaner').textContent = data.cleaner || 'Non assigné';

            // Partie 2 c : consignes et codes (textContent : jamais interprétés comme du HTML).
            [['instructions', data.instructions], ['codes', data.accessCodes || data.accessCodesError]].forEach(([key, value]) => {
                const row = document.getElementById('mission-modal-' + key + '-row');
                if (!row) return;
                document.getElementById('mission-modal-' + key).textContent = value || '';
                row.style.display = value ? 'block' : 'none';
            });

            const commentRow = document.getElementById('mission-modal-comment-row');
            if (data.comment) {
                document.getElementById('mission-modal-comment').textContent = data.comment;
                commentRow.style.display = 'block';
            } else {
                commentRow.style.display = 'none';
            }

            document.getElementById('mission-modal').style.display = 'flex';
        })
        .catch(() => alert('Impossible de charger les détails de la mission.'));
};

window.closeMissionModal = function() {
    document.getElementById('mission-modal').style.display = 'none';
};

document.addEventListener('DOMContentLoaded', function () {
    const params = new URLSearchParams(window.location.search);
    const missionId = params.get('mission');
    if (missionId) {
        openMissionModal(missionId);
    }
});


