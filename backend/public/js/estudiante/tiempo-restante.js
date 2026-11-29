/* El plazo del servidor prevalece; el contador nunca amplía permisos. */
(() => {
    'use strict';

    const cfg = window.__FICHA_4TO || window.fichaThirdYear;

    if (!cfg) return;

    const deadline = Date.parse(cfg.expires_at);
    let locked = cfg.editable !== true;
    let notified = false;

    // COR-QA-001: sincronizar el estado visual con Laravel.
    function syncCaseStatus(reason) {
        const status = cfg.status === 'Entregada' || reason === 'submitted'
            ? 'Entregada'
            : cfg.status === 'Tiempo agotado' || reason === 'expired'
                ? 'Tiempo agotado'
                : locked || cfg.editable !== true
                    ? 'Solo lectura'
                    : cfg.status || 'En desarrollo';
        cfg.status = status;
        document.querySelectorAll('.case-status').forEach(label => {
            label.textContent = status;
        });
    }

    function lock(reason = 'closed') {
        locked = true;
        cfg.editable = false;
        syncCaseStatus(reason);

        if (notified) return;

        notified = true;

        document.dispatchEvent(
            new CustomEvent('ficha:locked', {
                detail: { reason }
            })
        );
    }

    function isEditable() {
        if (locked || cfg.editable !== true) {
            return false;
        }

        if (
            Number.isFinite(deadline) &&
            Date.now() >= deadline
        ) {
            lock('expired');
            return false;
        }

        return true;
    }

    window.FichaEditability = {
        isEditable,
        lock
    };

    document.addEventListener('DOMContentLoaded', () => {
        const banner =
            document.querySelector(
                '.case-banner,.page-heading,.case-status'
            ) || document.querySelector('main');

        let el = null;
        let timer = null;

        if (banner && Number.isFinite(deadline)) {
            el = document.createElement('div');
            el.id = 'tiempoRestante';

            el.setAttribute('role', 'timer');
            el.setAttribute(
                'aria-label',
                'Tiempo restante para completar el caso'
            );

            el.style.cssText =
                'padding:7px 12px;' +
                'border:1px solid #cbd5e1;' +
                'border-radius:9px;' +
                'background:#f8fafc;' +
                'color:#172b48;' +
                'font-size:14px;' +
                'font-weight:650;' +
                'margin:8px 0;' +
                'display:inline-block';

            banner.append(el);
        }

        function update() {
            const expired =
                Number.isFinite(deadline) &&
                Date.now() >= deadline;

            if (cfg.status === 'Entregada') {
                lock('submitted');
            } else if (expired) {
                lock('expired');
            } else if (!isEditable()) {
                lock('closed');
            }

            if (!isEditable()) {
                if (el) {
                    el.textContent = cfg.status === 'Entregada'
                        ? 'Ficha entregada - disponible solo para consulta'
                        : expired
                        ? 'Tiempo agotado - esta ficha ya no admite cambios'
                        : 'Ficha de solo lectura - no admite cambios';

                    el.style.color = '#991b1b';
                }

                if (timer !== null) {
                    clearInterval(timer);
                }

                return;
            }

            if (!el || !Number.isFinite(deadline)) {
                return;
            }

            const remain = Math.max(
                0,
                Math.ceil((deadline - Date.now()) / 1000)
            );

            const hh = Math.floor(remain / 3600);
            const mm = Math.floor(remain % 3600 / 60);
            const ss = remain % 60;

            el.textContent =
                `Tiempo restante: ${
                    [hh, mm, ss]
                        .map(n => String(n).padStart(2, '0'))
                        .join(':')
                }`;

            el.style.color =
                remain <= 300 ? '#9a3412' : '#172b48';
        }

        timer = setInterval(update, 1000);

        document.addEventListener(
            'visibilitychange',
            update
        );

        window.addEventListener('focus', update);

        update();
    });
})();
