/*
 * Adaptador temporal entre los formularios existentes de 4.º medio (que escriben
 * borradores en Storage) y la persistencia autorizada de Laravel. No reemplaza
 * la validación del servidor; solo sincroniza los JSON que las vistas ya generan.
 */
(() => {
    'use strict';

    const cfg = window.__FICHA_4TO;
    if (!cfg || !cfg.codigo) return;

    /* COR-QA-001: control de edición de fichas de Urgencias. */
    const deadline = Date.parse(cfg.expires_at);

    function isEditable() {
        if (cfg.editable !== true) return false;

        if (window.FichaEditability) {
            return window.FichaEditability.isEditable();
        }

        return !Number.isFinite(deadline) ||
            Date.now() < deadline;
    }


    const slugs = {
        admision: ['ficha-tp-admision-demo-', 'local'],
        triage: ['ficha-tp-triage-demo-', 'local'],
        'signos-vitales': ['fctp_signos_vitales_v2_', 'session'],
        abcde: ['fctp_abcde_v1_', 'session'],
        anamnesis: ['fctp_anamnesis_v1_', 'session'],
        'examen-fisico': ['fctp_examen_fisico_v1_', 'session'],
        procedimientos: ['fctp_procedimientos_v1_', 'session'],
        medicamentos_4to: ['fctp_medicamentos_v1_', 'session'],
        examenes: ['fctp_solicitudes_examenes_v2_', 'session'],
        'acciones-enfermeria': ['fctp_acciones_enfermeria_v1_', 'session'],
        destino: ['fctp_destino_v1_', 'session']
    };
    const slug = decodeURIComponent(location.pathname.split('/').pop());
    if (!slugs[slug]) return;
    const [prefix, type] = slugs[slug];
    const key = prefix + cfg.codigo;
    const target = type === 'local' ? localStorage : sessionStorage;
    const nativeSet = Storage.prototype.setItem;
    const nativeRemove = Storage.prototype.removeItem;
    // INC-087: keep the server key stable, isolate browser storage by record context.
    const nativeGet = Storage.prototype.getItem;
    if (!cfg.student_id || !cfg.assignment_id) throw new Error('Missing clinical storage context');
    const physicalKey = 'fctp-context:' + encodeURIComponent(String(cfg.student_id)) + ':' + encodeURIComponent(String(cfg.assignment_id)) + ':' + key;
    Storage.prototype.getItem = function (storageKey) {
        return nativeGet.call(this, this === target && String(storageKey) === key ? physicalKey : storageKey);
    };
    Storage.prototype.removeItem = function (storageKey) {
        if (this === target && String(storageKey) === key) {
            if (!isEditable()) throw new Error('Ficha cerrada');
            return nativeRemove.call(this, physicalKey);
        }
        return nativeRemove.call(this, storageKey);
    };
    const snapshot = cfg.snapshots?.[slug];
    let hasServerCopy = !!snapshot;
    // OBS-SV-01: aislar el borrador de Signos vitales por asignación.
    const uiDraftKey = slug === 'signos-vitales'
        ? (
            cfg.student_id && cfg.assignment_id
                ? 'ficha-tp-ui-borrador-signos-' +
                    encodeURIComponent(String(cfg.student_id)) + ':' +
                    encodeURIComponent(String(cfg.assignment_id)) + ':' +
                    encodeURIComponent(String(cfg.codigo))
                : null
        )
        : 'ficha-tp-ui-borrador-' +
            String(cfg.student_id || 'unknown') + '-' +
            String(cfg.assignment_id || 'unknown') + '-' + cfg.codigo + '-' + slug;
    let uiDraftVersion = 0;
    let pendingSaves = 0;
    let examSaveFailed = false;

    // COR-QA-001: identificar controles de modificación.
    function isMutationControl(control) {
        if (control.closest('aside, nav')) return false;

        // OBS-SV-01: permitir la consulta de un guardado
        // pendiente incluso cuando la ficha esté cerrada.
        if (
            slug === 'signos-vitales' &&
            control.id === 'verificarGuardado'
        ) {
            return false;
        }

        if (control.matches('input, select, textarea')) {
            return control.type !== 'hidden';
        }

        if (!control.matches('button')) return false;

        if (control.matches('button[type="submit"], button[type="reset"]')) {
            return true;
        }

        const text = control.textContent.trim();


        return control.matches(
            '#addMedication, .remove-med, #nuevoRegistro, ' +
            '[data-procedimiento], #confirmClear, #confirmDelete, ' +
            '#accionModalConfirmar, #destinoModalConfirmar, #modalConfirm, ' +
            '#cancelarMaterial'
        ) || /guardar|limpiar|eliminar|borrar|actualizar|editar|añadir|agregar|adjuntar|entregar|nuevo registro/i.test(text);

    }

    // COR-QA-001: reaccionar al bloqueo de la ficha.
    document.addEventListener('ficha:locked', event => {
        lockForm(event.detail?.reason || 'closed');
    });

    // COR-QA-001: impedir acciones de modificación fuera de plazo.
    document.addEventListener('click', event => {
        const control = event.target.closest(
            'button, input, select, textarea'
        );

        if (!control || !isMutationControl(control)) return;
        if (isEditable()) return;

        event.preventDefault();
        event.stopImmediatePropagation();
        lockForm();
    }, true);

    function preventClosedFormMutation(event) {
        const form = event.target;

        if (!form.matches('form')) return;
        if (form.closest('aside, nav')) return;
        if (!form.closest('main')) return;
        if (isEditable()) return;

        event.preventDefault();
        event.stopImmediatePropagation();
        lockForm();
    }

    document.addEventListener(
        'submit', preventClosedFormMutation, true
    );

    document.addEventListener(
        'reset', preventClosedFormMutation, true
    );

    // No reutilizar datos locales pertenecientes a otro usuario de este equipo.

    // COR-QA-001: mantener bloqueados los controles de edición.
    let lockObserver = null;

    function disableMutationControls() {
        document.querySelectorAll(
            'input, select, textarea, button'
        ).forEach(control => {
            if (isMutationControl(control) && !control.disabled) {
                control.disabled = true;
            }
        });
    }

    function lockForm(reason = 'closed') {
        cfg.editable = false;

        disableMutationControls();

        if (!lockObserver && document.body) {
            lockObserver = new MutationObserver(() => {
                disableMutationControls();
            });

            lockObserver.observe(document.body, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['disabled']
            });
        }

        window.FichaEditability?.lock(reason);
    }


    try {
        nativeRemove.call(target, physicalKey);
        if (snapshot?.key === key && snapshot?.type === type) nativeSet.call(target, physicalKey, snapshot.value);
    } catch (error) { console.warn('No se puede acceder al borrador local:', error); }

    let banner = null;
    let statusTimer = null;
    let lastSave = Promise.resolve();
    let queue = Promise.resolve();
    function dismissStatus() {
        if (statusTimer) clearTimeout(statusTimer);
        statusTimer = null;
        if (banner) banner.hidden = true;
    }
    function status(message, error = false) {
        if (!banner) return;
        if (statusTimer) clearTimeout(statusTimer);
        banner.textContent = message;
        banner.hidden = !message;
        banner.style.background = error ? '#fff1f2' : '#e9f5ee';
        banner.style.color = error ? '#9f1239' : '#14532d';
        if (message) statusTimer = setTimeout(dismissStatus, error ? 8000 : 4300);
    }
    function synchronize(value, requireConfirmation = false) {
        const strictConfirmation = slug === 'examenes' || (requireConfirmation && slug === 'signos-vitales');
        const versionAtSave = uiDraftVersion;
        status('Guardando registro…');
        const url = '/4to/casos/' + encodeURIComponent(cfg.codigo) + '/secciones/' + encodeURIComponent(slug);
        pendingSaves++;

        const work = queue.then(async () => {
            try {
                // COR-QA-001: comprobar vigencia antes del envío.
                if (!isEditable()) {
                    lockForm();

                    const error = new Error(
                        'Ficha cerrada: guardado no permitido.'
                    );

                    error.definitiveRejection = true;

                    throw error;
                }

                const headers = {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': cfg.csrf
                };

                // OBS-SV-01: vincular el guardado con su contexto original.
                if (!cfg.assignment_id || !cfg.student_id) throw new Error('Missing save context');
                headers['X-Ficha-Assignment-Id'] = String(cfg.assignment_id);
                headers['X-Ficha-Student-Id'] = String(cfg.student_id);

                const response = await fetch(url, {
                    method: 'PUT',
                    credentials: 'same-origin',
                    keepalive: slug !== 'examenes',
                    headers,
                    body: JSON.stringify({
                        storage_key: key,
                        storage_type: type,
                        payload: value
                    })
                });

                const data = await response.json().catch(() => ({}));

                // COR-QA-001: respetar el bloqueo informado por Laravel.
                if (response.status === 423) {
                    lockForm('closed');

                    const error = new Error(
                        data?.message || 'La ficha ya no admite modificaciones.'
                    );

                    error.definitiveRejection = true;
                    error.httpStatus = response.status;

                    throw error;
                }

                // OBS-SV-01: distinguir rechazos de validación.
                if (!response.ok) {
                    const error = new Error(
                        data?.message ||
                        `Error ${response.status} al guardar en el servidor.`
                    );

                    error.httpStatus = response.status;
                                        error.definitiveRejection =
                        response.status === 422 ||
                        (
                            strictConfirmation &&
                            response.status === 409 &&
                            (
                                data?.message ===
                                    'La asignación de la ficha ha cambiado. Recarga la página.' ||
                                data?.message ===
                                    'El contexto del estudiante ha cambiado. Recarga la página.'
                            )
                        );

                    throw error;
                }
                // OBS-SV-01: validar la confirmación efectiva del servidor.
                if (strictConfirmation) {
                    if (
                        response.redirected ||
                        data?.message !== 'Registro guardado correctamente.' ||
                        String(data?.assignment_id) !== String(cfg.assignment_id) ||
                        String(data?.student_id) !== String(cfg.student_id) ||
                        typeof data?.updated_at !== 'string' ||
                        !Number.isFinite(Date.parse(data.updated_at))
                    ) {
                        const error = new Error(
                            'No fue posible verificar la confirmación del servidor.'
                        );

                        error.definitiveRejection = false;

                        throw error;
                    }
                }

                hasServerCopy = true;
                if (slug === 'examenes') examSaveFailed = false;
            // OBS-SV-01: eliminar únicamente un borrador identificado
            // cuya versión no haya cambiado durante el guardado.
            if (
                slug !== 'signos-vitales' &&
                uiDraftKey &&
                versionAtSave === uiDraftVersion
            ) {
                try {
                    sessionStorage.removeItem(uiDraftKey);
                } catch (error) {
                    console.warn(
                        'No fue posible eliminar el borrador confirmado:',
                        error
                    );
                }
            }
            status('Registro guardado correctamente.');
            return data;
            } finally { pendingSaves--; }
        });
        // Permitir nuevo intento después de un error, pero flush() conserva el error anterior.
        queue = work.catch(() => {});
        lastSave = work.catch(err => {
            if (slug === 'examenes') examSaveFailed = true;
            console.error('Error de persistencia del caso:', err);

            // COR-QA-001 / OBS-SV-01: diferenciar resultados de guardado.
            if (
                strictConfirmation &&
                err.definitiveRejection !== true
            ) {
                status(
                    'Guardado pendiente de verificación. No repitas el registro.',
                    true
                );
            } else if (
                strictConfirmation &&
                err.httpStatus === 409
            ) {
                status(
                    'El contexto de la ficha ha cambiado. Recarga la página antes de continuar.',
                    true
                );
            } else if (!isEditable()) {
                status(
                    'Ficha cerrada: los cambios pendientes no pudieron guardarse.',
                    true
                );
            } else {
                status(
                    'No fue posible guardar los cambios. Revisa tu conexión e inténtalo nuevamente.',
                    true
                );
            }

            throw err;
        });
        return lastSave;
    }
        Storage.prototype.setItem = function (storageKey, value) {
        if (String(storageKey) === key && this === target) {
            if (!isEditable()) {
                status('Ficha cerrada: no se admiten nuevos registros.', true);
                throw new Error('Ficha cerrada');
            }
            nativeSet.call(this, physicalKey, value);
            void synchronize(String(value)).catch(() => {});
            return;
        }
        return nativeSet.call(this, storageKey, value);
    };
    // COR-QA-001 / OBS-SV-01: persistencia confirmada de Signos vitales.
    const signosPendingKey = slug === 'signos-vitales' &&
        cfg.student_id && cfg.assignment_id
        ? 'ficha-tp-signos-pendiente-' +
            encodeURIComponent(String(cfg.student_id)) + ':' +
            encodeURIComponent(String(cfg.assignment_id)) + ':' +
            encodeURIComponent(String(cfg.codigo))
        : null;

    let signosPendingPayload = null;
    // OBS-SV-01: identificar el borrador asociado al guardado.
    let signosPendingDraft = null;
    // OBS-SV-01: coordinar la captura del borrador
    // antes de iniciar un guardado confirmado.
    let prepareSignosDraft = null;
    let signosSaveUncertain = false;
    let signosPendingStorageAvailable = false;
    let signosVerificationInProgress = false;
    // OBS-SV-01: distinguir un borrador incompatible
    // de una operación pendiente de confirmación.
    let signosDraftRecoveryRequired = false;
    let discardInvalidSignosDraft = null;

        if (signosPendingKey) {
        try {
            const raw = sessionStorage.getItem(signosPendingKey);

            if (raw !== null) {
                const pending = JSON.parse(raw);

                if (Array.isArray(pending)) {
                    // Compatibilidad con el formato anterior.
                    signosPendingPayload = raw;
                    signosPendingDraft = null;
                } else if (
                    pending &&
                    pending.version === 1 &&
                    typeof pending.payload === 'string' &&
                    (
                        pending.draft === null ||
                        typeof pending.draft === 'string'
                    )
                ) {
                    signosPendingPayload = pending.payload;
                    signosPendingDraft = pending.draft;
                } else {
                    throw new Error(
                        'Formato de guardado pendiente no reconocido.'
                    );
                }
            }

            signosSaveUncertain = raw !== null;
            signosPendingStorageAvailable = true;

        } catch (error) {
            signosSaveUncertain = true;
            signosPendingStorageAvailable = false;

            console.warn(
                'No fue posible recuperar el estado pendiente de Signos vitales:',
                error
            );
        }
    }

    async function saveConfirmed(value) {
        if (slug !== 'signos-vitales') {
            throw new Error('Operación no disponible para esta sección.');
        }

        if (!isEditable()) {
            lockForm();
            throw new Error('Ficha cerrada: guardado no permitido.');
        }

        if (signosSaveUncertain) {
            throw new Error('Existe un guardado pendiente de verificación.');
        }

        if (pendingSaves > 0 || signosVerificationInProgress) {
            throw new Error(
                'Existe un guardado o una verificación en curso.'
            );
        }

        const payload = String(value);

        // COR-QA-001 / OBS-SV-01: conservar la operación antes del envío.
        if (!signosPendingKey || !signosPendingStorageAvailable) {
            throw new Error(
                'No se puede proteger el guardado pendiente de Signos vitales.'
            );
        }

        let draftAtSave = null;
        // OBS-SV-01: asegurar que el borrador asociado
        // corresponda al formulario actual.
        if (
            typeof prepareSignosDraft !== 'function' ||
            prepareSignosDraft() !== true
        ) {
            throw new Error(
                'No fue posible preparar el borrador actual de Signos vitales.'
            );
        }

        try {
            draftAtSave = uiDraftKey
                ? sessionStorage.getItem(uiDraftKey)
                : null;

            const pending = {
                version: 1,
                payload: payload,
                draft: draftAtSave
            };

            nativeSet.call(
                sessionStorage,
                signosPendingKey,
                JSON.stringify(pending)
            );

        } catch (error) {
            console.warn(
                'No fue posible conservar el guardado pendiente:',
                error
            );

            throw new Error(
                'No fue posible preparar un guardado seguro.'
            );
        }

        signosPendingPayload = payload;
        signosPendingDraft = draftAtSave;
        signosSaveUncertain = true;
        let result;

        try {
            result = await synchronize(payload, true);
        } catch (error) {
            // OBS-SV-01: liberar únicamente rechazos definitivos.
            if (error?.definitiveRejection === true) {
                if (!clearSignosPending()) {
                    status(
                        'Guardado rechazado. No fue posible limpiar el estado pendiente del navegador.',
                        true
                    );
                }
            } else {
                signosSaveUncertain = true;
            }

            throw error;
        }

        try {
            nativeSet.call(target, physicalKey, payload);
        } catch (error) {
            console.warn(
                'Registro confirmado en el servidor, pero no en el almacenamiento local:',
                error
            );
        }

        // OBS-SV-01: limpiar primero el borrador confirmado.
        if (!clearConfirmedSignosDraft()) {
            status(
                'Registro confirmado en el servidor. El borrador se conserva y requiere verificación.',
                true
            );

            return result;
        }

        if (!clearSignosPending()) {
            status(
                'Registro guardado en el servidor. No fue posible limpiar el estado pendiente del navegador.',
                true
            );
        }

        return result;
    }

    // OBS-SV-01: eliminar únicamente el borrador asociado
    // a una operación cuya persistencia fue confirmada.
    function clearConfirmedSignosDraft() {
        if (slug !== 'signos-vitales' || !uiDraftKey) {
            return false;
        }

        try {
            const currentDraft =
                sessionStorage.getItem(uiDraftKey);

            // No existe un borrador que eliminar.
            if (currentDraft === null) {
                return true;
            }

            // No eliminar borradores diferentes o no identificados.
            if (
                signosPendingDraft === null ||
                currentDraft !== signosPendingDraft
            ) {
                return false;
            }

            nativeRemove.call(sessionStorage, uiDraftKey);
            return true;

        } catch (error) {
            console.warn(
                'No fue posible eliminar el borrador confirmado de Signos vitales:',
                error
            );

            return false;
        }
    }

    // COR-QA-001 / OBS-SV-01: liberar una operación confirmada.
    function clearSignosPending() {
        try {
            nativeRemove.call(sessionStorage, signosPendingKey);
        } catch (error) {
            console.warn(
                'No fue posible eliminar el estado pendiente de Signos vitales:',
                error
            );

            // OBS-SV-01: conservar la protección mientras
            // no pueda eliminarse el estado pendiente.
            signosSaveUncertain = true;
            signosPendingStorageAvailable = false;

            return false;
        }

        signosPendingPayload = null;
        signosPendingDraft = null;
        signosSaveUncertain = false;
        signosPendingStorageAvailable = true;

        return true;
    }


    // COR-QA-001 / OBS-SV-01: verificar persistencia sin repetir el guardado.
    async function verifyConfirmedSave() {
        if (slug !== 'signos-vitales') {
            throw new Error('Operación no disponible para esta sección.');
        }

        if (!signosSaveUncertain ||
            signosPendingPayload === null ||
            pendingSaves > 0 ||
            signosVerificationInProgress) {
            return false;
        }

        const payload = signosPendingPayload;
        const url = '/4to/casos/' +
            encodeURIComponent(cfg.codigo) + '/secciones';

        const verificationController = new AbortController();

        signosVerificationInProgress = true;

        const verificationTimeout = setTimeout(() => {
            verificationController.abort();
        }, 15000);

        try {
            const response = await fetch(url, {
                signal: verificationController.signal,
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json',
                    'X-Ficha-Assignment-Id': String(cfg.assignment_id),
                    'X-Ficha-Student-Id': String(cfg.student_id)
                }
            });

            if (!response.ok) {
                return false;
            }

            const data = await response.json();

            // OBS-SV-01: verificar que la respuesta pertenece a la ficha original.
            if (
                response.redirected ||
                String(data?.assignment_id) !== String(cfg.assignment_id) ||
                String(data?.student_id) !== String(cfg.student_id) ||
                !Array.isArray(data?.data)
            ) {
                status(
                    'No fue posible confirmar el contexto de la ficha. Se conserva el registro pendiente.',
                    true
                );

                return false;
            }

            const confirmed = data.data.find(section =>
                section.clave === slug &&
                section.storage_key === key &&
                section.storage_type === type
            );

            if (!confirmed || confirmed.payload !== payload) {
                return false;
            }

            try {
                nativeSet.call(target, physicalKey, payload);
            } catch (error) {
                console.warn(
                    'No fue posible actualizar el almacenamiento local:',
                    error
                );
            }

            hasServerCopy = true;

            // OBS-SV-01: conservar la operación pendiente
            // si no es posible limpiar el borrador asociado.
            const draftCleared = clearConfirmedSignosDraft();

            const pendingCleared =
                draftCleared && clearSignosPending();

            lastSave = Promise.resolve(data);

            if (pendingCleared) {
                status('Registro confirmado en el servidor.');
            } else {
                status(
                    'Registro confirmado en el servidor. No fue posible limpiar el estado pendiente del navegador.',
                    true
                );
            }

            return {
                payload: payload,
                pendingCleared: pendingCleared
            };
        } catch (error) {
            console.warn(
                'No fue posible verificar el guardado:',
                error
            );

            return false;
        } finally {
            clearTimeout(verificationTimeout);
            signosVerificationInProgress = false;
        }
    }

    window.Ficha4toBridge = {
        flush: () => lastSave,
        get examSaveFailed() { return examSaveFailed; },
        get editable() {
            return isEditable();
        },
        isEditable,

        // OBS-SV-01: recuperación exclusiva de Signos vitales.
        ...(slug === 'signos-vitales' ? {
            saveConfirmed,
            verifyConfirmedSave,

            get hasPendingSave() {
                return signosSaveUncertain;
            },

            get verificationInProgress() {
                return signosVerificationInProgress;
            },

            get pendingStorageAvailable() {
                return signosPendingStorageAvailable;
            },

            get draftRecoveryRequired() {
                return signosDraftRecoveryRequired;
            },

            get canDiscardInvalidDraft() {
                return (
                    signosDraftRecoveryRequired &&
                    !signosSaveUncertain &&
                    !signosVerificationInProgress &&
                    pendingSaves === 0 &&
                    isEditable() &&
                    typeof discardInvalidSignosDraft === 'function'
                );
            },

            discardInvalidDraft() {
                if (
                    !signosDraftRecoveryRequired ||
                    signosSaveUncertain ||
                    signosVerificationInProgress ||
                    pendingSaves > 0 ||
                    !isEditable() ||
                    typeof discardInvalidSignosDraft !== 'function'
                ) {
                    return false;
                }

                return discardInvalidSignosDraft();
            }
        } : {})
    };


    document.addEventListener('DOMContentLoaded', () => {
        // Cada paso necesita ?caso=..., incluso el menú lateral y las pestañas
        // que el frontend original dejó con URLs sin parámetro.
        // Sin ese parámetro el middleware legítimamente devolvía a «Mis casos».
        document.querySelectorAll('a[href]').forEach(link => {
            const raw = link.getAttribute('href');
            if (!raw || raw === '#' || raw.startsWith('javascript:')) return;
            let url;
            try { url = new URL(raw, location.href); } catch { return; }
            if (url.origin !== location.origin) return;
            const match = url.pathname.match(/^\/estudiante\/([a-z0-9_-]+)$/i);
            if (!match || !slugs[match[1]]) return;
            url.searchParams.set('caso', cfg.codigo);
            if (cfg.historical && cfg.record_id) url.searchParams.set('ficha', String(cfg.record_id));
            link.href = url.pathname + url.search + url.hash;
        });
        // Respaldo temporal de campos que el estudiante está editando antes de pulsar
        // Guardar: conserva valores cuando visita Resumen u otra pestaña.
        // El guardado de la sección sigue siendo el que confirma persistencia en MySQL.
        if (isEditable()) setTimeout(() => {
            // COR-QA-001: comprobar vigencia antes de restaurar.
            if (!isEditable()) {
                lockForm();
                return;
            }
            const form = document.querySelector('main form');
            if (!form || !uiDraftKey) return;
            const controls = () => [...form.querySelectorAll('input,select,textarea')].filter(el =>
                !['hidden','submit','button','reset','password','file'].includes(el.type));
            let contextoValido = slug !== 'signos-vitales';
            // OBS-SV-01: conservar una referencia exacta
            // al borrador incompatible antes de resolverlo.
            let borradorOriginalSignos = null;
            let lecturaBorradorSignosCorrecta = false;

            // OBS-SV-01: validar la estructura completa del borrador.
            function validarBorradorSignos(draft) {
                if (
                    !draft ||
                    typeof draft !== 'object' ||
                    Array.isArray(draft) ||
                    !Array.isArray(draft.values)
                ) {
                    return false;
                }

                if (
                    draft.registroEditando !== null &&
                    (
                        !Number.isSafeInteger(draft.registroEditando) ||
                        draft.registroEditando <= 0
                    )
                ) {
                    return false;
                }

                const campos = controls();

                if (draft.values.length !== campos.length) {
                    return false;
                }

                return campos.every((campo, i) => {
                    const valor = draft.values[i];

                    return (
                        valor !== null &&
                        typeof valor === 'object' &&
                        valor.name === (campo.name || '') &&
                        valor.id === (campo.id || '') &&
                        typeof valor.value === 'string' &&
                        typeof valor.checked === 'boolean'
                    );
                });
            }

            try {
                const raw = sessionStorage.getItem(uiDraftKey);
                if (slug === 'signos-vitales') {
                    borradorOriginalSignos = raw;
                    lecturaBorradorSignosCorrecta = true;
                }
                const draft = slug === 'signos-vitales'
                    ? (raw !== null ? JSON.parse(raw) : null)
                    : (raw ? JSON.parse(raw) : null);

                if (
                    slug === 'signos-vitales' &&
                    raw !== null &&
                    !validarBorradorSignos(draft)
                ) {
                    throw new Error(
                        'La estructura del borrador de Signos vitales no es válida.'
                    );
                }

                contextoValido = true;

                // OBS-SV-01: validar el contexto de Signos vitales
                // antes de restaurar los campos del formulario.
                if (slug === 'signos-vitales' && draft) {
                    const contexto = {
                        registroEditando: draft.registroEditando,
                        aceptado: false
                    };

                    if (!signosSaveUncertain) {
                        form.dispatchEvent(new CustomEvent(
                            'signos:recuperar-contexto',
                            { detail: contexto }
                        ));
                    }

                    contextoValido = contexto.aceptado === true;

                    if (!contextoValido) {
                        status(
                            'El borrador se conserva, pero requiere verificar su contexto antes de recuperarlo.',
                            true
                        );
                    }
                }

                if (
                    contextoValido &&
                    draft?.values &&
                    Array.isArray(draft.values)
                ) {
                    controls().forEach((control, i) => {
                        const old = draft.values[i];
                        if (!old || old.name !== (control.name || '') || old.id !== (control.id || '')) return;
                        if (control.type === 'checkbox' || control.type === 'radio') control.checked = !!old.checked;
                        else if (typeof old.value === 'string') control.value = old.value;
                    });
                    form.querySelectorAll('select,input[type="checkbox"],input[type="radio"]').forEach(el => {
                        el.dispatchEvent(new Event('change', {bubbles: false}));
                    });
                    // OBS-SV-01: actualizar indicadores tras restaurar los campos.
                    if (slug === 'signos-vitales') {
                        form.dispatchEvent(
                            new Event('signos:borrador-recuperado')
                        );
                    }

                    status('Se recuperaron cambios pendientes de guardar.');
                }
            } catch (error) {
                if (slug === 'signos-vitales') {
                    contextoValido = false;

                    status(
                        'No fue posible recuperar el borrador de Signos vitales. Se conserva la información. Informa al docente.',
                        true
                    );
                }

                console.warn(
                    'No se pudo recuperar borrador de formulario:',
                    error
                );
            }
            // OBS-SV-01: resolver únicamente borradores incompatibles,
            // sin eliminar registros clínicos ni guardados pendientes.
            if (
                slug === 'signos-vitales' &&
                !contextoValido &&
                !signosSaveUncertain
            ) {
                signosDraftRecoveryRequired = true;

                if (
                    lecturaBorradorSignosCorrecta &&
                    borradorOriginalSignos !== null
                ) {
                    discardInvalidSignosDraft = () => {
                        if (
                            !isEditable() ||
                            signosSaveUncertain ||
                            signosVerificationInProgress ||
                            pendingSaves > 0
                        ) {
                            return false;
                        }

                        try {
                            const borradorActual =
                                sessionStorage.getItem(uiDraftKey);

                            if (borradorActual !== borradorOriginalSignos) {
                                return false;
                            }

                            nativeRemove.call(
                                sessionStorage,
                                uiDraftKey
                            );

                            return true;
                        } catch (error) {
                            console.warn(
                                'No fue posible descartar el borrador local:',
                                error
                            );

                            return false;
                        }
                    };
                }

                form.dispatchEvent(
                    new Event('signos:recuperacion-requerida')
                );
            }
            let timer;

            // OBS-SV-01: capturar únicamente cambios pendientes
            // de Signos vitales durante la navegación.
            let signosDraftDirty = false;

            const captureUiDraft = () => {
                // COR-QA-001: impedir nuevos borradores fuera de plazo.
                if (!isEditable()) {
                    lockForm();
                    return;
                }
                // OBS-SV-01: conservar el borrador mientras
                // exista un guardado pendiente de verificación
                // o un contexto de recuperación no validado.
                if (
                    slug === 'signos-vitales' &&
                    (
                        signosSaveUncertain ||
                        signosVerificationInProgress ||
                        pendingSaves > 0 ||
                        !contextoValido
                    )
                    ) {
                    return;
                }

                try {
                    const draft = {
                        values: controls().map(el => ({
                            name: el.name || '',
                            id: el.id || '',
                            value: el.value,
                            checked: !!el.checked
                        }))
                    };

                    // OBS-SV-01: conservar el contexto de edición
                    // exclusivamente para Signos vitales.
                    if (slug === 'signos-vitales') {
                        const editingId =
                            form.dataset.signosRegistroEditando;

                        draft.registroEditando =
                            editingId === undefined
                                ? null
                                : Number(editingId);

                        if (
                            draft.registroEditando !== null &&
                            (
                                !Number.isSafeInteger(draft.registroEditando) ||
                                draft.registroEditando <= 0
                            )
                        ) {
                            console.warn(
                                'Contexto de edición inválido. Se conserva el borrador anterior.'
                            );
                            return;
                        }
                    }

                    sessionStorage.setItem(
                        uiDraftKey,
                        JSON.stringify(draft)
                    );

                    uiDraftVersion++;
                    return true;
                } catch (error) {
                    console.warn(
                        'No se pudo conservar el borrador de pantalla:',
                        error
                    );

                    return false;
                }
            };


            const queueUiDraft = () => {
                clearTimeout(timer);

                // COR-QA-001: no programar borradores fuera de plazo.
                if (!isEditable()) {
                    lockForm();
                    return;
                }

                if (slug === 'signos-vitales') {
                    signosDraftDirty = true;
                }

                timer = setTimeout(captureUiDraft, 250);
            };
            form.addEventListener('input', queueUiDraft);
            form.addEventListener('change', queueUiDraft);
            // OBS-SV-01: detectar cambios programáticos de Signos vitales.
            if (slug === 'signos-vitales') {
                form.addEventListener(
                    'signos:borrador-modificado',
                    queueUiDraft
                );
            }
            // OBS-SV-01: capturar los valores actuales
            // y cancelar cualquier captura diferida.
            if (slug === 'signos-vitales') {
                prepareSignosDraft = () => {
                    clearTimeout(timer);

                    const captured = captureUiDraft() === true;

                    if (captured) {
                        signosDraftDirty = false;
                    }

                    return captured;
                };
            }

            // Al salir de una pestaña, captura el último carácter incluso si no se cumplió el debounce.
            document.addEventListener('click', event => {
                if (!event.target.closest('a[href]')) return;

                clearTimeout(timer);

                // OBS-SV-01: no recrear borradores confirmados
                // cuando no existen nuevos cambios del estudiante.
                if (
                    slug === 'signos-vitales' &&
                    !signosDraftDirty
                ) {
                    return;
                }

                captureUiDraft();
            }, true);
        }, 0);
        // Evitar salir mientras un guardado real está pendiente: los datos deben
        // confirmarse en el servidor antes de abandonar esta sección.
        document.addEventListener('click', e => {
            if ((!pendingSaves && !examSaveFailed) || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            const link = e.target.closest('a[href]');
            if (!link || link.target === '_blank') return;
            let url;
            try { url = new URL(link.href, location.href); } catch { return; }
            if (url.origin !== location.origin || url.href === location.href) return;
            e.preventDefault();

            lastSave.then(() => {
                location.assign(url.href);
            }).catch(error => {
                // COR-QA-001: permitir consulta si la ficha está cerrada.
                if (!isEditable()) {
                    lockForm();

                    if (window.confirm(
                        'La ficha está cerrada y los cambios pendientes no pudieron guardarse. ¿Deseas continuar a la sección seleccionada?'
                    )) {
                        location.assign(url.href);
                    }

                    return;
                }

                status(
                    'No se guardaron los cambios. Inténtalo nuevamente antes de continuar.',
                    true
                );
            });

        }, true);
        // El usuario confirma cualquier reemplazo de sección previamente guardada.
        // Captura antes que el handler propio de cada formulario; no altera su diseño.
        // Las secciones con historial solo añaden registros: no sobrescriben
        // registros existentes al agregar procedimientos, medicamentos o exámenes.
        const addOnly = ['procedimientos', 'medicamentos_4to', 'examenes', 'acciones-enfermeria'].includes(slug);

        if (isEditable() && slug !== 'destino' && !addOnly) {

            let bypass = false;
            const backdrop = document.createElement('div');
            backdrop.className = 'ficha-overwrite-overlay'; backdrop.hidden = true;
            backdrop.innerHTML = `<div class="ficha-overwrite-dialog" role="dialog" aria-modal="true" aria-labelledby="overwriteTitle">
                <h2 id="overwriteTitle">Sobrescribir registro</h2>
                <p id="overwriteDescription">Ya guardaste esta sección. ¿Deseas reemplazar el registro anterior con los datos actuales?</p>
                <div class="ficha-overwrite-actions"><button type="button" data-cancel>Cancelar</button><button type="button" data-accept>Sí, guardar cambios</button></div>
            </div>`;
            document.body.append(backdrop);
            let proceed = null;
            function close() { backdrop.hidden = true; proceed = null; }
            // COR-QA-001: cerrar el modal cuando la ficha se bloquea.
            document.addEventListener('ficha:locked', close);
            backdrop.querySelector('[data-cancel]').addEventListener('click', close);

            backdrop.querySelector('[data-accept]').addEventListener('click', () => {
                // COR-QA-001: validar vigencia antes de confirmar.
                if (!isEditable()) {
                    close();
                    lockForm();
                    return;
                }

                const fn = proceed; close(); bypass = true;
                try { fn?.(); } finally { bypass = false; }
            });

            backdrop.addEventListener('click', e => {if(e.target === backdrop)close();});
            document.addEventListener('keydown', e => {if(e.key === 'Escape' && !backdrop.hidden)close();});
            // Tanto formularios submit como botones que guardan directamente.
            document.addEventListener('submit', e => {
                if (bypass || !hasServerCopy || !isEditable() || !e.target.closest('main')) return;
                // Los signos vitales mantienen un historial: «Guardar registro» AÑADE,
                // mientras que «Actualizar registro» reemplaza el seleccionado.
                // No se debe confundir una nueva medición con sobrescribir el historial.
                if (slug === 'signos-vitales') {
                    const isEdit = document.getElementById('guardarRegistro')?.textContent?.trim() === 'Actualizar registro';
                    if (!isEdit) return;
                    backdrop.querySelector('#overwriteDescription').textContent =
                        'Vas a reemplazar los datos del registro seleccionado del historial. ¿Deseas guardar los cambios?';
                }
                // Evitar envío del formulario en caso de inválidos; los validadores originales siguen vigentes.
                if (!e.target.checkValidity()) return;
                e.preventDefault(); e.stopImmediatePropagation();
                const form = e.target;
                proceed = () => form.requestSubmit();
                backdrop.hidden = false; backdrop.querySelector('[data-cancel]').focus();
            },true);
            document.addEventListener('click', e => {
                if (bypass || !hasServerCopy || !isEditable()) return;
                const button = e.target.closest('button');
                if (!button || button.type === 'submit' || button.closest('.ficha-overwrite-overlay')) return;
                if (!button.closest('main') || !/guardar/i.test(button.textContent || '')) return;
                e.preventDefault(); e.stopImmediatePropagation();
                proceed = () => button.click();
                backdrop.hidden = false; backdrop.querySelector('[data-cancel]').focus();
            },true);
        }
        banner = document.createElement('div');
        banner.id = 'serverSaveStatus'; banner.setAttribute('role', 'status'); banner.setAttribute('aria-live','polite');
        banner.setAttribute('aria-label', 'Notificación. Pulsa para cerrar.');
        banner.tabIndex = 0;
        Object.assign(banner.style, {position:'fixed',bottom:'12px',right:'12px',maxWidth:'360px',zIndex:'9000',padding:'10px 14px',borderRadius:'10px',fontSize:'13px',fontWeight:'600',boxShadow:'0 4px 20px #0002',cursor:'pointer'});
        banner.addEventListener('click', dismissStatus);
        banner.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); dismissStatus(); }
        });
        document.body.append(banner);

        const editableNow = isEditable();

        status(
            editableNow
                ? 'Ficha lista para continuar.'
                : 'Ficha de solo lectura: entregada o fuera de plazo.',
            !editableNow
        );


        // COR-QA-001: aplicar bloqueo inicial de la ficha.
        if (!isEditable()) {
            lockForm();
        }

    });
})();
