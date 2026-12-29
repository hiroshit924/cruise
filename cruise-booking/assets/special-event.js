(() => {
    'use strict';

    const form = document.querySelector('#event-booking');
    if (!form) return;

    const days = Array.from(form.querySelectorAll('[data-event-day]'));
    const times = Array.from(form.querySelectorAll('[data-event-times]'));
    const details = form.querySelector('[data-event-details]');
    const codeField = form.querySelector('[data-special-code]');
    const specialCode = form.elements.special_code;
    const passengers = form.elements.passenger_count;
    const button = form.querySelector('button[type="submit"]');
    const status = document.querySelector('#event-status');
    const attempts = new Map();
    let session;
    let submitting = false;

    function updateSelectedDeparture() {
        const departure = form.querySelector('input[name="event"]:checked:not(:disabled)');
        details.hidden = !departure;
        button.disabled = submitting || !departure;
        const needsCode = departure?.dataset.inviteOnly === '1';
        codeField.hidden = !needsCode;
        specialCode.disabled = !needsCode;
        specialCode.required = needsCode;
        if (departure) passengers.max = departure.dataset.groupLimit;
    }

    async function readResponse(url, options) {
        const result = await fetch(url, {
            mode: 'same-origin', credentials: 'same-origin', cache: 'no-store', referrerPolicy: 'strict-origin', ...options
        });
        const body = await result.json();
        if (!result.ok) throw new Error(body.message || '予約処理を完了できませんでした。');
        return body;
    }

    async function getSession() {
        if (!session || performance.now() - session.receivedAt > 30 * 60 * 1000) {
            const data = await readResponse(form.dataset.session);
            session = { data, receivedAt: performance.now() };
        }
        const remaining = 2100 - (performance.now() - session.receivedAt);
        if (remaining > 0) await new Promise(resolve => window.setTimeout(resolve, remaining));
        return session.data;
    }

    function reservationAttempt(slot) {
        if (attempts.has(slot)) return attempts.get(slot);
        const key = 'c365-special-attempt-' + slot;
        let attempt;
        try { attempt = JSON.parse(sessionStorage.getItem(key)); } catch (_) { /* Storage may be disabled. */ }
        if (!attempt?.request_id || !attempt?.token) {
            attempt = {
                request_id: crypto.randomUUID ? crypto.randomUUID()
                    : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, digit =>
                        (Number(digit) ^ crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4))).toString(16)),
                token: Array.from(crypto.getRandomValues(new Uint8Array(32)), byte => byte.toString(16).padStart(2, '0')).join('')
            };
            try { sessionStorage.setItem(key, JSON.stringify(attempt)); } catch (_) { /* Retain in memory. */ }
        }
        attempts.set(slot, attempt);
        return attempt;
    }

    form.addEventListener('click', event => {
        const day = event.target.closest('[data-event-day]');
        if (!day || submitting || day.getAttribute('aria-pressed') === 'true') return;
        const departure = form.querySelector('input[name="event"]:checked');
        if (departure) departure.checked = false;
        for (const date of days) date.setAttribute('aria-pressed', String(date === day));
        for (const panel of times) {
            panel.hidden = panel.dataset.eventTimes !== day.dataset.eventDay;
            panel.disabled = panel.hidden;
        }
        specialCode.value = '';
        status.textContent = '';
        updateSelectedDeparture();
    });
    form.addEventListener('change', event => {
        if (event.target.name === 'event') {
            specialCode.value = '';
            updateSelectedDeparture();
        }
    });
    updateSelectedDeparture();

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled || !form.reportValidity()) return;
        const fields = new FormData(form);
        const slot = Number(fields.get('event'));
        const count = Number(fields.get('passenger_count'));
        submitting = true;
        updateSelectedDeparture();
        status.removeAttribute('data-error');
        status.textContent = '予約を送信しています…';
        try {
            const { nonce, issued, proof } = await getSession();
            const booking = await readResponse(form.dataset.reserve, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-VC-Nonce': nonce },
                body: JSON.stringify({
                    ...Object.fromEntries(fields), ...reservationAttempt(slot), event: slot,
                    invite: form.dataset.invite, method: 'cash', passenger_count: count,
                    age_confirmed: fields.has('age_confirmed'),
                    consent: fields.has('consent'), issued, proof
                })
            });
            attempts.delete(slot);
            try { sessionStorage.removeItem('c365-special-attempt-' + slot); } catch (_) { /* Storage may be disabled. */ }
            form.hidden = true;
            status.textContent = booking.status === 'cancelled'
                ? 'この予約は取り消されています。予約番号 ' + booking.booking_number
                : '予約が確定しました。予約番号 ' + booking.booking_number + '、'
                  + booking.passenger_count + '名。予約確認メールから内容の確認・変更ができます。';
            status.focus();
        } catch (error) {
            status.setAttribute('data-error', '');
            status.textContent = error instanceof TypeError || error instanceof SyntaxError
                ? '予約結果を確認できませんでした。同じ出航枠で再送してください。' : error.message;
        } finally {
            submitting = false;
            if (!form.hidden) updateSelectedDeparture();
        }
    });
})();
