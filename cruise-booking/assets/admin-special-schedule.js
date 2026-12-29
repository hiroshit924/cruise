(() => {
    'use strict';

    const schedule = document.querySelector('#c365-special-schedule');
    if (!schedule) return;

    const form = schedule.closest('form');
    const departures = schedule.querySelector('[data-c365-departures]');
    const addDeparture = schedule.querySelector('[data-c365-add-departure]');
    const departureTemplate = schedule.querySelector('[data-c365-new-departure]');
    const boatTemplate = schedule.querySelector('[data-c365-new-boat]');
    const hasVessels = schedule.dataset.hasVessels === '1';
    const copyUrl = document.querySelector('[data-c365-copy-url]');
    if (copyUrl) {
        copyUrl.addEventListener('click', async () => {
            const url = document.querySelector('#c365-invitation');
            const status = document.querySelector('[data-c365-copy-status]');
            try {
                await navigator.clipboard.writeText(url.value);
                status.textContent = 'URLをコピーしました。';
            } catch (error) {
                url.focus();
                url.select();
                status.textContent = '選択されたURLをコピーしてください。';
            }
        });
    }

    function updateInviteFields(departure) {
        const invited = departure.querySelector('[data-c365-invite-only]').checked;
        const custom = departure.querySelector('[data-c365-custom-code]');
        const rotate = departure.querySelector('[data-c365-rotate-code]');
        departure.querySelector('[data-c365-invite-details]').hidden = !invited;
        departure.querySelector('[data-c365-invite-mark]').hidden = !invited;
        custom.disabled = !invited;
        if (rotate) rotate.disabled = !invited || custom.value.trim() !== '';
    }

    function updateButtons() {
        const departs = Array.from(departures.querySelectorAll('[data-c365-departure]'));
        addDeparture.disabled = !hasVessels || departs.length >= 120;

        departs.forEach((departure, index) => {
            const boats = Array.from(departure.querySelectorAll('[data-c365-boat]'));
            departure.querySelector('[data-c365-legend]').textContent = '出航枠 ' + (index + 1);
            updateInviteFields(departure);
            departure.querySelector('[data-c365-add-boat]').disabled = !hasVessels
                || boats.some(boat => boat.querySelector('[data-c365-vessel]').value === '0');
            boats.forEach(boat => {
                boat.querySelector('[data-c365-remove-boat]').disabled = boats.length === 1;
            });
        });
    }

    schedule.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button === addDeparture) {
            const departure = departureTemplate.content.firstElementChild.cloneNode(true);
            departures.append(departure);
            updateButtons();
            departure.querySelector('[data-c365-date]').focus();
            return;
        }
        const departure = button.closest('[data-c365-departure]');
        if (!departure) return;

        if (button.hasAttribute('data-c365-add-boat')) {
            const boat = boatTemplate.content.firstElementChild.cloneNode(true);
            departure.querySelector('[data-c365-boats]').append(boat);
            updateButtons();
            boat.querySelector('[data-c365-vessel]').focus();
        } else if (button.hasAttribute('data-c365-remove-boat')) {
            button.closest('[data-c365-boat]').remove();
            updateButtons();
            departure.querySelector('[data-c365-vessel]').focus();
        } else if (button.hasAttribute('data-c365-remove-departure')) {
            const next = departure.nextElementSibling || departure.previousElementSibling;
            departure.remove();
            updateButtons();
            (next ? next.querySelector('[data-c365-date]') : addDeparture).focus();
        }
    });

    schedule.addEventListener('change', event => {
        if (event.target.matches('[data-c365-vessel]')) updateButtons();
        if (event.target.matches('[data-c365-invite-only]')) {
            updateInviteFields(event.target.closest('[data-c365-departure]'));
        }
    });
    schedule.addEventListener('input', event => {
        if (event.target.matches('[data-c365-custom-code]')) updateInviteFields(event.target.closest('[data-c365-departure]'));
    });

    form.addEventListener('submit', () => {
        form.elements.schedule_form.value = JSON.stringify(Array.from(departures.children, departure => ({
            date: departure.querySelector('[data-c365-date]').value,
            time: departure.querySelector('[data-c365-time]').value,
            minutes: departure.querySelector('[data-c365-duration]').value,
            invite_only: departure.querySelector('[data-c365-invite-only]').checked,
            rotate_code: departure.querySelector('[data-c365-rotate-code]:enabled:checked') !== null,
            custom_code: departure.querySelector('[data-c365-custom-code]').value,
            vessels: Array.from(departure.querySelectorAll('[data-c365-boat]'), boat => ({
                id: boat.querySelector('[data-c365-vessel]').value,
                capacity: boat.querySelector('[data-c365-capacity]').value,
                priority: boat.querySelector('[data-c365-priority]').value
            }))
        })));
    });

    updateButtons();
    form.querySelector('[type="submit"]').disabled = false;
})();
