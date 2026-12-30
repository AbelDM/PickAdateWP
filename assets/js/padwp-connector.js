/**
 * PickAdateWP — Visual Field Connector Overlay (Zero-Dependency Vanilla JS)
 */
(function (window, document) {
    'use strict';

    const cfg = window.PadWPConnector;
    if (!cfg) return;

    function buildUniqueSelector(input) {
        if (input.id) {
            return '#' + CSS.escape(input.id);
        }
        const form = input.closest('form');
        const name = input.getAttribute('name');
        if (form && form.id && name) {
            return `#${CSS.escape(form.id)} input[name="${name.replace(/"/g, '\\"')}"]`;
        }
        if (name) {
            return `input[name="${name.replace(/"/g, '\\"')}"]`;
        }
        if (input.classList.length > 0) {
            return 'input.' + Array.from(input.classList).map((c) => CSS.escape(c)).join('.');
        }
        return 'input[type="text"]';
    }

    function createOverlayUI() {
        const style = document.createElement('style');
        style.textContent = `
            .padwp-vc-highlight { outline: 3px solid #2563eb !important; outline-offset: 2px !important; cursor: crosshair !important; }
            .padwp-vc-banner { position: fixed; bottom: 20px; right: 20px; z-index: 999999; width: 340px; max-width: calc(100vw - 32px); background: #0f172a; color: #f8fafc; border-radius: 12px; padding: 16px; box-shadow: 0 16px 40px rgba(0,0,0,0.35); font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; font-size: 13px; }
            .padwp-vc-banner h4 { margin: 0 0 8px; font-size: 14px; color: #fff; }
            .padwp-vc-banner p { margin: 0 0 10px; color: #cbd5e1; line-height: 1.4; }
            .padwp-vc-banner select, .padwp-vc-banner input { width: 100%; box-sizing: border-box; margin-bottom: 8px; padding: 7px 9px; border-radius: 7px; border: 1px solid #334155; background: #1e293b; color: #fff; font-size: 12px; }
            .padwp-vc-actions { display: flex; gap: 8px; margin-top: 6px; }
            .padwp-vc-btn { flex: 1; padding: 8px 10px; border-radius: 7px; border: none; font-weight: 600; cursor: pointer; font-size: 12px; }
            .padwp-vc-btn-primary { background: #2563eb; color: #fff; }
            .padwp-vc-btn-secondary { background: #334155; color: #f8fafc; }
            .padwp-vc-msg { margin-top: 8px; font-size: 12px; color: #86efac; }
        `;
        document.head.appendChild(style);

        const banner = document.createElement('div');
        banner.className = 'padwp-vc-banner';
        banner.id = 'padwp-vc-panel';
        document.body.appendChild(banner);

        let selectedSelector = '';

        function renderIdle() {
            if (!cfg.resources || cfg.resources.length === 0) {
                banner.innerHTML = `
                    <h4>📅 PickAdateWP — Conector Visual</h4>
                    <p>Primero crea al menos un recurso para poder vincular campos de formulario.</p>
                    <a href="${cfg.resources_url}" style="color:#60a5fa;text-decoration:underline;">Ir a crear Recurso →</a>
                `;
                return;
            }
            banner.innerHTML = `
                <h4>📅 PickAdateWP — Conector Visual</h4>
                <p>Haz clic sobre cualquier campo de texto de tu formulario (CF7, WPForms, Elementor, Divi, etc.) para vincularlo a un recurso.</p>
            `;
        }

        function renderForm(selector) {
            selectedSelector = selector;
            const options = cfg.resources.map((r) => `<option value="${r.id}">${r.name} (${r.booking_type})</option>`).join('');
            banner.innerHTML = `
                <h4>Vincular Campo Seleccionado</h4>
                <label style="display:block;margin-bottom:4px;font-size:11px;color:#94a3b8;">Selector CSS detectado:</label>
                <input type="text" id="padwp-vc-selector" value="${selector.replace(/"/g, '&quot;')}" />
                <label style="display:block;margin-bottom:4px;font-size:11px;color:#94a3b8;">Recurso de PickAdateWP:</label>
                <select id="padwp-vc-resource">${options}</select>
                <label style="display:block;margin-bottom:4px;font-size:11px;color:#94a3b8;">Rol del campo:</label>
                <select id="padwp-vc-role">
                    <option value="primary">Campo Principal (Fecha / Check-in)</option>
                    <option value="secondary">Campo Secundario (Check-out)</option>
                </select>
                <div class="padwp-vc-actions">
                    <button type="button" class="padwp-vc-btn padwp-vc-btn-primary" id="padwp-vc-save">Guardar Conexión</button>
                    <button type="button" class="padwp-vc-btn padwp-vc-btn-secondary" id="padwp-vc-cancel">Cancelar</button>
                </div>
                <div class="padwp-vc-msg" id="padwp-vc-msg"></div>
            `;

            document.getElementById('padwp-vc-cancel').addEventListener('click', renderIdle);
            document.getElementById('padwp-vc-save').addEventListener('click', async () => {
                const msg = document.getElementById('padwp-vc-msg');
                msg.textContent = 'Guardando...';
                try {
                    const res = await fetch(cfg.rest_url, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': cfg.nonce,
                        },
                        body: JSON.stringify({
                            resource_id: parseInt(document.getElementById('padwp-vc-resource').value, 10),
                            selector: document.getElementById('padwp-vc-selector').value.trim(),
                            field_role: document.getElementById('padwp-vc-role').value,
                        }),
                    });
                    const data = await res.json();
                    if (res.ok && data.success) {
                        msg.style.color = '#86efac';
                        msg.textContent = '✓ Campo conectado. Recarga la página sin ?padwp_connect=1 para probarlo.';
                    } else {
                        msg.style.color = '#fca5a5';
                        msg.textContent = data.message || 'Error al guardar conexión.';
                    }
                } catch (err) {
                    msg.style.color = '#fca5a5';
                    msg.textContent = 'Error de red al guardar.';
                }
            });
        }

        renderIdle();

        let lastHovered = null;
        document.addEventListener('mouseover', (e) => {
            if (banner.contains(e.target)) return;
            const input = e.target.closest('input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="checkbox"]):not([type="radio"])');
            if (lastHovered && lastHovered !== input) {
                lastHovered.classList.remove('padwp-vc-highlight');
            }
            if (input) {
                input.classList.add('padwp-vc-highlight');
                lastHovered = input;
            }
        });

        document.addEventListener('click', (e) => {
            if (banner.contains(e.target)) return;
            const input = e.target.closest('input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="checkbox"]):not([type="radio"])');
            if (!input || !cfg.resources || cfg.resources.length === 0) return;
            e.preventDefault();
            e.stopPropagation();
            renderForm(buildUniqueSelector(input));
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', createOverlayUI);
    } else {
        createOverlayUI();
    }
})(window, document);
