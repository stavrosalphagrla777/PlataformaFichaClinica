/* Persistencia de fichas CESFAM con confirmación antes de sobrescribir.
 * COR-QA-001: protección de fichas entregadas o fuera de plazo.
 */
(() => {
  'use strict';

  const ctx = window.fichaThirdYear;

  if (!ctx?.codigo || !ctx.section) return;
  if (!ctx.student_id || !ctx.assignment_id) { ctx.editable = false; return; }

  const key = `ficha-tp-3ro:${ctx.student_id}:${ctx.assignment_id}:${ctx.codigo}:${ctx.section}`;
  const tableKey = key + ':tablas';

  try {
    if (ctx.snapshot && typeof ctx.snapshot === 'object') {
      localStorage.setItem(
        key,
        JSON.stringify(ctx.snapshot.form || {})
      );

      if (ctx.section === 'antecedentes-3ro') {
        localStorage.setItem(
          tableKey,
          JSON.stringify(ctx.snapshot.tables || {})
        );
      }
    } else {
      localStorage.removeItem(key);

      if (ctx.section === 'antecedentes-3ro') {
        localStorage.removeItem(tableKey);
      }
    }
  } catch (error) {
    console.warn('No se pudo preparar el borrador:', error);
  }

  document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector(
      `[data-ces-form="${ctx.section}"]`
    );

    if (!form) return;

    const $ = id => document.getElementById(id);
    const message = $('cesMessage');
    const buttonSubmit = form.querySelector(
      'button[type="submit"]'
    );

    const buttonDeliver = $('cesSaveAndSubmit');

    let busy = false;
    let locked = false;
    let lockObserver = null;

    function notice(text, isError = false) {
      if (!message) return;

      message.textContent = text;
      message.style.color = isError
        ? '#b42318'
        : '#17663b';
    }

    /*
     * Control compartido de editabilidad.
     * Laravel mantiene la autoridad definitiva.
     */
    function isEditable() {
      if (locked || ctx.editable !== true) {
        return false;
      }

      if (window.FichaEditability) {
        return window.FichaEditability.isEditable();
      }

      // Protección adicional si el componente
      // compartido todavía no está disponible.
      const deadline = Date.parse(ctx.expires_at);

      if (
        Number.isFinite(deadline) &&
        Date.now() >= deadline
      ) {
        return false;
      }

      return true;
    }

    /*
     * Modal de confirmación.
     */
    const backdrop = document.createElement('div');

    backdrop.className = 'ces-persist-backdrop';
    backdrop.hidden = true;

    backdrop.innerHTML = `
      <div
        class="ces-persist-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cesPersistTitle"
      >
        <div
          class="ces-persist-symbol"
          aria-hidden="true"
        >!</div>

        <h2 id="cesPersistTitle">
          Confirmar guardado
        </h2>

        <p id="cesPersistDescription"></p>

        <div class="ces-persist-actions">
          <button
            type="button"
            id="cesPersistCancel"
          >Cancelar</button>

          <button
            type="button"
            id="cesPersistAccept"
          >Confirmar</button>
        </div>
      </div>
    `;

    document.body.append(backdrop);

    let acceptAction = null;

    const close = () => {
      backdrop.hidden = true;
      acceptAction = null;
    };

    /*
     * Bloqueo de controles del formulario.
     * No elimina ni modifica los valores registrados.
     */
    function disableControls() {
      for (const field of form.elements) {
        if (field.type === 'hidden') continue;

        if (
          field.matches('input, select, textarea, button') &&
          !field.disabled
        ) {
          field.disabled = true;
        }
      }

      // Controles de modificación conocidos,
      // aunque estén fuera del formulario.
      for (const id of [
        'cesSaveAndSubmit',
        'cesClearButton',
        'cesClearConfirm'
      ]) {
        const control = $(id);

        if (control && !control.disabled) {
          control.disabled = true;
        }
      }
    }

    /*
     * Bloqueo permanente durante la sesión
     * actual de la ficha.
     */
    function lockForm(reason = 'closed') {
      const alreadyLocked = locked;

      locked = true;
      ctx.editable = false;

      close();
      disableControls();

      // Impide que los controles dinámicos
      // vuelvan a habilitarse después del cierre.
      if (!lockObserver) {
        lockObserver = new MutationObserver(() => {
          disableControls();
        });

        lockObserver.observe(form, {
          childList: true,
          subtree: true,
          attributes: true,
          attributeFilter: ['disabled']
        });
      }

      if (!alreadyLocked) {
        if (reason === 'expired') {
          notice(
            'Tiempo agotado. La ficha ya no admite modificaciones.',
            true
          );
        } else if (reason === 'submitted') {
          notice(
            'Ficha entregada correctamente. Disponible solo para consulta.'
          );
        } else {
          notice(
            'Ficha de solo lectura: ya fue entregada o se cerró el plazo.'
          );
        }

        window.FichaEditability?.lock(reason);
      }
    }

    /*
     * Comprueba la editabilidad antes de
     * cualquier operación de modificación.
     */
    function requireEditable() {
      if (isEditable()) {
        return true;
      }

      const deadline = Date.parse(ctx.expires_at);

      const expired =
        Number.isFinite(deadline) &&
        Date.now() >= deadline;

      lockForm(expired ? 'expired' : 'closed');

      return false;
    }

    /*
     * Recibe el cierre informado por
     * el componente temporal compartido.
     */
    document.addEventListener('ficha:locked', event => {
      lockForm(event.detail?.reason || 'closed');
    });

    function confirmAction(title, description, action) {
      if (!requireEditable()) return;

      $('cesPersistTitle').textContent = title;
      $('cesPersistDescription').textContent = description;

      acceptAction = action;
      backdrop.hidden = false;

      $('cesPersistCancel').focus();
    }

    $('cesPersistCancel').addEventListener(
      'click',
      close
    );

    $('cesPersistAccept').addEventListener(
      'click',
      () => {
        const fn = acceptAction;

        close();

        if (!requireEditable()) return;

        fn?.();
      }
    );

    backdrop.addEventListener('click', e => {
      if (e.target === backdrop) {
        close();
      }
    });

    document.addEventListener('keydown', e => {
      if (e.key === 'Escape' && !backdrop.hidden) {
        close();
      }
    });

    /*
     * Protección adicional de acciones del formulario.
     * Los eventos se interceptan antes de los
     * manejadores de modificación de otros scripts.
     */
    form.addEventListener('click', event => {
      const control = event.target.closest?.(
        'input, select, textarea, button, label'
      );

      if (!control || requireEditable()) return;

      event.preventDefault();
      event.stopImmediatePropagation();
    }, true);

    form.addEventListener('reset', event => {
      if (requireEditable()) return;

      event.preventDefault();
      event.stopImmediatePropagation();
    }, true);

    /*
     * Protección del guardado local.
     */
    form.addEventListener('ces-local-save', event => {
      if (requireEditable()) return;

      event.preventDefault();
      event.stopImmediatePropagation();
    }, true);

    /*
     * Profesional asignado.
     * Conserva la lógica existente para fichas editables.
     */
    const professional = form.querySelector(
      '[name="profesional_asignado"]'
    );

    if (professional) {
      if (isEditable()) {
        professional.value =
          ctx.usuario || professional.value;
      }

      professional.readOnly = true;
    }

    /*
     * Guardado de registros CESFAM.
     */
    async function save(deliver) {
      if (busy || !requireEditable()) return;

      /*
       * Validación original de signos vitales.
       * El IMC continúa siendo manual.
       */
      if (ctx.section === 'signos-vitales-3ro') {
        const peso = Number(
          form.elements.namedItem('peso')?.value
        );

        const talla = Number(
          form.elements.namedItem('talla')?.value
        );

        const imc = Number(
          form.elements.namedItem('imc')?.value
        );

        if (
          peso > 0 &&
          talla > 0 &&
          (
            !Number.isFinite(imc) ||
            Math.abs(
              imc - peso / (talla / 100) ** 2
            ) > .11
          )
        ) {
          notice(
            'El IMC ingresado no coincide con la fórmula. Revisa el cálculo.',
            true
          );

          form.elements.namedItem('imc')?.focus();

          return;
        }
      }

      /*
       * Validación original de antecedentes.
       */
      if (ctx.section === 'antecedentes-3ro') {
        const motivo = form.elements.namedItem(
          'motivo_consulta'
        );

        if (!motivo?.value.trim()) {
          notice(
            'Debes ingresar el motivo de consulta antes de guardar.',
            true
          );

          motivo?.focus();

          return;
        }

        for (const name of [
          'patologias',
          'alergias',
          'medicamentos'
        ]) {
          const choice = form.querySelector(
            `[name="tiene_${name}"]:checked`
          )?.value;

          const inputs = [
            ...form.querySelectorAll(
              `#ces${name[0].toUpperCase() + name.slice(1)}Rows input`
            )
          ];

          if (
            choice === 'si' &&
            !inputs.some(input => input.value.trim())
          ) {
            notice(
              `Seleccionaste «Sí refiere» para ${name}. Añade al menos un registro.`,
              true
            );

            return;
          }
        }
      }

      if (!form.reportValidity()) return;

      // Segunda comprobación antes de guardar.
      if (!requireEditable()) return;

      busy = true;

      if (buttonSubmit) {
        buttonSubmit.disabled = true;
      }

      if (buttonDeliver) {
        buttonDeliver.disabled = true;
      }

      notice(
        deliver
          ? 'Guardando y entregando...'
          : 'Guardando registro...'
      );

      try {
        if (!requireEditable()) return;

        form.dispatchEvent(
          new Event('ces-local-save', {
            bubbles: false,
            cancelable: true
          })
        );

        if (!requireEditable()) return;

        const formData = JSON.parse(
          localStorage.getItem(key) || '{}'
        );

        if (professional) {
          formData.profesional_asignado = ctx.usuario;
        }

        const tables =
          ctx.section === 'antecedentes-3ro'
            ? JSON.parse(
                localStorage.getItem(tableKey) || '{}'
              )
            : {};

        const csrfToken = document.cookie
          .split('; ')
          .find(row => row.startsWith('XSRF-TOKEN='))
          ?.split('=')[1];

        /*
         * Comunicación original con Laravel.
         * Se mantienen las rutas y protección CSRF.
         */
        const response = await fetch(
          `/3ro/casos/${encodeURIComponent(ctx.codigo)}/secciones/${encodeURIComponent(ctx.section)}`,
          {
            method: 'PUT',
            credentials: 'same-origin',

            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Ficha-Student-Id': String(ctx.student_id),
              'X-Ficha-Assignment-Id': String(ctx.assignment_id),

              'X-CSRF-TOKEN': document.querySelector(
                'meta[name="csrf-token"]'
              ).content,

              'X-XSRF-TOKEN': decodeURIComponent(
                csrfToken || ''
              )
            },

            body: JSON.stringify({
              form: formData,
              tables
            })
          }
        );

        const result = await response
          .json()
          .catch(() => ({}));

        /*
         * Laravel rechazó la modificación
         * porque la ficha está cerrada.
         */
        if (response.status === 423 || response.status === 409) {
          lockForm('closed');

          throw new Error(
            result.message ||
            'La ficha está cerrada o fuera de plazo.'
          );
        }

        if (!response.ok) {
          throw new Error(
            result.errors
              ? Object.values(result.errors)
                  .flat()
                  .join(' ')
              : (
                  result.message ||
                  'No se pudo guardar el registro.'
                )
          );
        }

        /*
         * Actualizar la referencia del último
         * registro confirmado por Laravel.
         */
        ctx.snapshot = {
          form: formData,
          tables
        };

        /*
         * Entrega de la ficha.
         */
        if (deliver) {
          // El plazo pudo vencer mientras
          // se procesaba el guardado anterior.
          if (!requireEditable()) {
            notice(
              'Registro guardado, pero la ficha no pudo entregarse porque está cerrada o fuera de plazo.',
              true
            );

            return;
          }

          const entregado = await fetch(
            `/3ro/casos/${encodeURIComponent(ctx.codigo)}/entregar`,
            {
              method: 'POST',
              credentials: 'same-origin',

              headers: {
                'Accept': 'application/json',
                'X-Ficha-Student-Id': String(ctx.student_id),
                'X-Ficha-Assignment-Id': String(ctx.assignment_id),

                'X-CSRF-TOKEN': document.querySelector(
                  'meta[name="csrf-token"]'
                ).content,

                'X-XSRF-TOKEN': decodeURIComponent(
                  csrfToken || ''
                )
              }
            }
          );

          const salida = await entregado
            .json()
            .catch(() => ({}));

          if (entregado.status === 423 || entregado.status === 409) {
            lockForm('closed');

            throw new Error(
              salida.message ||
              'La ficha está cerrada o fuera de plazo.'
            );
          }

          if (!entregado.ok) {
            throw new Error(
              salida.message ||
              'No fue posible entregar la ficha.'
            );
          }

          lockForm('submitted');

          window.location.assign(
            `/estudiante/caso/${encodeURIComponent(ctx.codigo)}`
          );

          return;
        }

        if (requireEditable()) {
          notice('Registro guardado correctamente.');
        } else {
          notice(
            'Registro guardado correctamente. La ficha ahora está cerrada para modificaciones.'
          );
        }

      } catch (error) {
        notice(
          error.message || 'Error al guardar.',
          true
        );

      } finally {
        busy = false;

        /*
         * Nunca volver a habilitar los botones
         * si la ficha está cerrada.
         */
        if (requireEditable()) {
          if (buttonSubmit) {
            buttonSubmit.disabled = false;
          }

          if (buttonDeliver) {
            buttonDeliver.disabled = false;
          }
        } else {
          disableControls();
        }
      }
    }

    /*
     * Solicitud de guardado o entrega.
     */
    function requestSave(deliver) {
      if (busy || !requireEditable()) return;

      if (deliver) {
        confirmAction(
          'Guardar y entregar ficha',
          'Se guardará esta última sección y la ficha se entregará al docente. Después no podrás modificarla. ¿Confirmas la entrega?',
          () => save(true)
        );

      } else if (ctx.snapshot) {
        confirmAction(
          'Sobrescribir registro',
          'Ya existe un registro guardado para esta sección. ¿Deseas reemplazarlo por los datos actuales?',
          () => save(false)
        );

      } else {
        save(false);
      }
    }

    /*
     * Interceptar el envío del formulario.
     */
    form.addEventListener('submit', e => {
      e.preventDefault();
      e.stopImmediatePropagation();

      requestSave(false);
    }, true);

    buttonDeliver?.addEventListener(
      'click',
      () => requestSave(true)
    );

    /*
     * Comprobación inicial.
     * Se ejecuta también en fichas que ya
     * estaban cerradas al cargar la página.
     */
    requireEditable();
  });
})();
