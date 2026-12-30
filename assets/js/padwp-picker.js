/**
 * PickAdateWP — Zero-Dependency Vanilla ES6+ Accessible Date & Booking Picker
 * Supports Light/Dark/Auto themes, Popup/Inline modes, 55+ locales via Intl,
 * 19 date formats, 12h/24h time, ARIA + keyboard navigation, and real-time REST availability.
 */
(function (window, document) {
    'use strict';

    const pad2 = (n) => String(n).padStart(2, '0');

    function toIsoDate(year, month, day) {
        return `${year}-${pad2(month)}-${pad2(day)}`;
    }

    function formatTime(hm, timeFormat) {
        if (!hm || timeFormat !== '12h') return hm;
        const parts = hm.split(':');
        if (parts.length < 2) return hm;
        let h = parseInt(parts[0], 10);
        const m = parts[1];
        const ampm = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        return `${h}:${m} ${ampm}`;
    }

    function formatDate(isoDate, format, locale) {
        if (!isoDate) return '';
        const [y, m, d] = isoDate.split('-').map((v) => parseInt(v, 10));
        const dt = new Date(y, m - 1, d);
        const monthLong = new Intl.DateTimeFormat(locale, { month: 'long' }).format(dt);
        const monthShort = new Intl.DateTimeFormat(locale, { month: 'short' }).format(dt);
        const weekdayShort = new Intl.DateTimeFormat(locale, { weekday: 'short' }).format(dt);
        const weekdayLong = new Intl.DateTimeFormat(locale, { weekday: 'long' }).format(dt);
        const yy = String(y).slice(-2);

        const map = {
            'Y-m-d': `${y}-${pad2(m)}-${pad2(d)}`,
            'd/m/Y': `${pad2(d)}/${pad2(m)}/${y}`,
            'm/d/Y': `${pad2(m)}/${pad2(d)}/${y}`,
            'd-m-Y': `${pad2(d)}-${pad2(m)}-${y}`,
            'm-d-Y': `${pad2(m)}-${pad2(d)}-${y}`,
            'd.m.Y': `${pad2(d)}.${pad2(m)}.${y}`,
            'm.d.Y': `${pad2(m)}.${pad2(d)}.${y}`,
            'Y/m/d': `${y}/${pad2(m)}/${pad2(d)}`,
            'Y.m.d': `${y}.${pad2(m)}.${pad2(d)}`,
            'j F Y': `${d} ${monthLong} ${y}`,
            'F j, Y': `${monthLong} ${d}, ${y}`,
            'j M Y': `${d} ${monthShort} ${y}`,
            'M j, Y': `${monthShort} ${d}, ${y}`,
            'D, j M Y': `${weekdayShort}, ${d} ${monthShort} ${y}`,
            'l, j F Y': `${weekdayLong}, ${d} ${monthLong} ${y}`,
            'd/m/y': `${pad2(d)}/${pad2(m)}/${yy}`,
            'm/d/y': `${pad2(m)}/${pad2(d)}/${yy}`,
            'y-m-d': `${yy}-${pad2(m)}-${pad2(d)}`,
            'j/n/Y': `${d}/${m}/${y}`,
        };

        return map[format] || isoDate;
    }

    function getWeekdayLabels(locale, firstDay) {
        const baseSunday = new Date(2026, 0, 4); // Sunday
        const labels = [];
        for (let i = 0; i < 7; i++) {
            const dayIdx = (firstDay + i) % 7;
            const d = new Date(baseSunday);
            d.setDate(baseSunday.getDate() + dayIdx);
            labels.push(new Intl.DateTimeFormat(locale, { weekday: 'short' }).format(d).slice(0, 3));
        }
        return labels;
    }

    class PadWPPicker {
        constructor(input, resource, config) {
            this.input = input;
            this.resource = resource;
            this.config = config;
            this.locale = (config.locale || 'es-ES').replace('_', '-');
            this.previewMode = Boolean(config.previewMode);

            const now = new Date();
            this.viewYear = now.getFullYear();
            this.viewMonth = now.getMonth() + 1;
            this.todayIso = toIsoDate(now.getFullYear(), now.getMonth() + 1, now.getDate());

            this.selectedDate = null;
            this.rangeEndDate = null;
            this.selectedSlot = null;
            this.monthData = {};
            this.daySlots = [];
            this.loading = false;

            this.secondaryInput = null;
            if (resource.secondary_selector) {
                this.secondaryInput = document.querySelector(resource.secondary_selector);
            }

            this.buildDOM();
            this.bindEvents();

            if (this.config.display_mode === 'inline' || this.previewMode) {
                this.open();
            }
        }

        buildDOM() {
            this.el = document.createElement('div');
            this.el.className = `padwp-picker padwp-mode-${this.previewMode ? 'inline' : (this.config.display_mode || 'popup')}`;
            this.el.setAttribute('role', 'dialog');
            this.el.setAttribute('aria-label', this.resource.name || 'PickAdateWP');
            this.applyThemeVars();

            if (this.previewMode && this.config.mountContainer) {
                this.config.mountContainer.innerHTML = '';
                this.config.mountContainer.appendChild(this.el);
            } else if (this.config.display_mode === 'inline' && this.input) {
                this.input.insertAdjacentElement('afterend', this.el);
            } else {
                document.body.appendChild(this.el);
            }

            if (this.input) {
                this.input.setAttribute('autocomplete', 'off');
                this.input.setAttribute('aria-haspopup', 'dialog');
                this.ensureHiddenPayloadInput();
            }
        }

        applyThemeVars() {
            this.el.setAttribute('data-padwp-theme', this.config.theme_mode || 'auto');
            if (this.config.accent_color) {
                this.el.style.setProperty('--padwp-accent', this.config.accent_color);
            }
            if (typeof this.config.border_radius !== 'undefined') {
                this.el.style.setProperty('--padwp-radius', `${parseInt(this.config.border_radius, 10) || 10}px`);
            }
        }

        ensureHiddenPayloadInput() {
            const form = this.input.closest('form');
            if (!form) return;
            const fieldName = this.input.getAttribute('name') || `resource_${this.resource.id}`;
            let hidden = form.querySelector(`input[name="padwp_booking_payload[${fieldName}]"]`);
            if (!hidden) {
                hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = `padwp_booking_payload[${fieldName}]`;
                form.appendChild(hidden);
            }
            this.payloadInput = hidden;
        }

        bindEvents() {
            if (!this.previewMode && this.input && this.config.display_mode !== 'inline') {
                this.input.addEventListener('focus', () => this.open());
                this.input.addEventListener('click', (e) => {
                    e.stopPropagation();
                    this.open();
                });

                document.addEventListener('click', (e) => {
                    if (!this.el.contains(e.target) && e.target !== this.input && e.target !== this.secondaryInput) {
                        this.close();
                    }
                });
            }

            this.el.addEventListener('keydown', (e) => this.handleKeydown(e));
        }

        open() {
            if (!this.previewMode && this.config.display_mode !== 'inline' && this.input) {
                const rect = this.input.getBoundingClientRect();
                this.el.style.top = `${window.scrollY + rect.bottom + 6}px`;
                this.el.style.left = `${Math.max(8, window.scrollX + rect.left)}px`;
                this.el.classList.add('is-open');
            }
            this.fetchMonth();
        }

        close() {
            if (this.config.display_mode !== 'inline') {
                this.el.classList.remove('is-open');
            }
        }

        async fetchMonth() {
            if (this.previewMode) {
                this.monthData = {};
                this.render();
                return;
            }

            this.loading = true;
            this.render();

            try {
                const url = new URL(this.config.rest_url + '/availability');
                url.searchParams.set('resource_id', String(this.resource.id));
                url.searchParams.set('year', String(this.viewYear));
                url.searchParams.set('month', String(this.viewMonth));

                const res = await fetch(url.toString(), { credentials: 'same-origin' });
                if (res.ok) {
                    const data = await res.json();
                    this.monthData = data.days || {};
                }
            } catch (err) {
                // Keep UI responsive even if offline
            } finally {
                this.loading = false;
                this.render();
            }
        }

        async fetchDaySlots(isoDate) {
            if (this.previewMode) {
                this.daySlots = [
                    { start: '09:00', end: '10:00', start_datetime: `${isoDate} 09:00:00`, end_datetime: `${isoDate} 10:00:00`, label: '09:00 - 10:00', remaining: 2, available: true },
                    { start: '10:00', end: '11:00', start_datetime: `${isoDate} 10:00:00`, end_datetime: `${isoDate} 11:00:00`, label: '10:00 - 11:00', remaining: 1, available: true },
                    { start: '11:00', end: '12:00', start_datetime: `${isoDate} 11:00:00`, end_datetime: `${isoDate} 12:00:00`, label: '11:00 - 12:00', remaining: 0, available: false },
                    { start: '15:00', end: '16:00', start_datetime: `${isoDate} 15:00:00`, end_datetime: `${isoDate} 16:00:00`, label: '15:00 - 16:00', remaining: 3, available: true },
                ];
                this.render();
                return;
            }

            this.loading = true;
            this.render();

            try {
                const url = new URL(this.config.rest_url + '/availability');
                url.searchParams.set('resource_id', String(this.resource.id));
                url.searchParams.set('year', String(this.viewYear));
                url.searchParams.set('month', String(this.viewMonth));
                url.searchParams.set('date', isoDate);

                const res = await fetch(url.toString(), { credentials: 'same-origin' });
                if (res.ok) {
                    const data = await res.json();
                    this.daySlots = data.slots || [];
                }
            } catch (err) {
                this.daySlots = [];
            } finally {
                this.loading = false;
                this.render();
            }
        }

        render() {
            const firstDay = parseInt(this.config.first_day_of_week ?? 1, 10);
            const monthName = new Intl.DateTimeFormat(this.locale, { month: 'long' }).format(new Date(this.viewYear, this.viewMonth - 1, 1));
            const weekdays = getWeekdayLabels(this.locale, firstDay);

            const firstOfMonth = new Date(this.viewYear, this.viewMonth - 1, 1);
            const daysInMonth = new Date(this.viewYear, this.viewMonth, 0).getDate();
            const startOffset = (firstOfMonth.getDay() - firstDay + 7) % 7;

            let yearHtml = `<span>${this.viewYear}</span>`;
            if (this.resource.fast_year_selector) {
                let opts = '';
                for (let y = this.viewYear - 90; y <= this.viewYear + 10; y++) {
                    opts += `<option value="${y}"${y === this.viewYear ? ' selected' : ''}>${y}</option>`;
                }
                yearHtml = `<select class="padwp-year-select" aria-label="Año">${opts}</select>`;
            }

            let daysHtml = '';
            for (let i = 0; i < startOffset; i++) {
                daysHtml += '<span class="padwp-day-empty" aria-hidden="true"></span>';
            }

            for (let d = 1; d <= daysInMonth; d++) {
                const iso = toIsoDate(this.viewYear, this.viewMonth, d);
                const info = this.monthData[iso];
                let disabled = false;

                if (!this.previewMode && info && !info.available) {
                    disabled = true;
                } else if (this.previewMode && iso < this.todayIso) {
                    disabled = true;
                }

                const classes = ['padwp-day'];
                if (iso === this.todayIso) classes.push('is-today');
                if (iso === this.selectedDate) classes.push('is-selected', 'is-range-start');
                if (iso === this.rangeEndDate) classes.push('is-selected', 'is-range-end');
                if (this.selectedDate && this.rangeEndDate && iso > this.selectedDate && iso < this.rangeEndDate) {
                    classes.push('is-in-range');
                }

                daysHtml += `<button type="button" class="${classes.join(' ')}" data-date="${iso}" role="gridcell" aria-selected="${iso === this.selectedDate ? 'true' : 'false'}" aria-disabled="${disabled ? 'true' : 'false'}"${disabled ? ' disabled' : ''}>${d}</button>`;
            }

            let slotsHtml = '';
            const needsSlots = ['fixed_slots', 'scheduled_sessions', 'flexible_range'].includes(this.resource.booking_type);

            if (needsSlots && this.selectedDate) {
                if (this.loading) {
                    slotsHtml = `<div class="padwp-slots-section"><div class="padwp-status-msg">${this.t('loading')}</div></div>`;
                } else if (this.daySlots.length === 0) {
                    slotsHtml = `<div class="padwp-slots-section"><div class="padwp-status-msg">${this.t('no_slots')}</div></div>`;
                } else {
                    const buttons = this.daySlots.map((slot, idx) => {
                        const isSel = this.selectedSlot && this.selectedSlot.start_datetime === slot.start_datetime;
                        const label = this.resource.booking_type === 'scheduled_sessions' && slot.label
                            ? slot.label
                            : `${formatTime(slot.start, this.config.time_format)} - ${formatTime(slot.end, this.config.time_format)}`;
                        const capHtml = this.resource.capacity > 1 && slot.available
                            ? `<span class="padwp-slot-cap">${slot.remaining} disp.</span>`
                            : '';
                        return `<button type="button" class="padwp-slot-btn${isSel ? ' is-selected' : ''}" data-slot-idx="${idx}"${slot.available ? '' : ' disabled'}>${label}${capHtml}</button>`;
                    }).join('');

                    slotsHtml = `<div class="padwp-slots-section">
                        <p class="padwp-slots-title">${this.t('select_time')} (${formatDate(this.selectedDate, this.config.date_format, this.locale)})</p>
                        <div class="padwp-slots-grid">${buttons}</div>
                    </div>`;
                }
            }

            this.el.innerHTML = `
                <div class="padwp-picker-header">
                    <button type="button" class="padwp-nav-btn" data-nav="-1" aria-label="${this.t('prev_month')}">‹</button>
                    <div class="padwp-month-label"><span>${monthName}</span>${yearHtml}</div>
                    <button type="button" class="padwp-nav-btn" data-nav="1" aria-label="${this.t('next_month')}">›</button>
                </div>
                <div class="padwp-weekdays" role="row">${weekdays.map((w) => `<div class="padwp-weekday" role="columnheader">${w}</div>`).join('')}</div>
                <div class="padwp-days" role="grid">${daysHtml}</div>
                ${slotsHtml}
                <div class="padwp-footer">
                    <span>${this.resource.timezone || ''}</span>
                    <span>PickAdateWP</span>
                </div>
            `;

            this.attachInnerListeners();
        }

        attachInnerListeners() {
            this.el.querySelectorAll('.padwp-nav-btn').forEach((btn) => {
                btn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    const delta = parseInt(btn.getAttribute('data-nav'), 10);
                    this.viewMonth += delta;
                    if (this.viewMonth < 1) {
                        this.viewMonth = 12;
                        this.viewYear -= 1;
                    } else if (this.viewMonth > 12) {
                        this.viewMonth = 1;
                        this.viewYear += 1;
                    }
                    this.fetchMonth();
                });
            });

            const yearSelect = this.el.querySelector('.padwp-year-select');
            if (yearSelect) {
                yearSelect.addEventListener('change', () => {
                    this.viewYear = parseInt(yearSelect.value, 10);
                    this.fetchMonth();
                });
            }

            this.el.querySelectorAll('.padwp-day:not(:disabled)').forEach((dayBtn) => {
                dayBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    this.onSelectDate(dayBtn.getAttribute('data-date'));
                });
            });

            this.el.querySelectorAll('.padwp-slot-btn:not(:disabled)').forEach((slotBtn) => {
                slotBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    const idx = parseInt(slotBtn.getAttribute('data-slot-idx'), 10);
                    const slot = this.daySlots[idx];
                    if (slot) this.onSelectSlot(slot);
                });
            });
        }

        onSelectDate(isoDate) {
            const type = this.resource.booking_type;

            if (type === 'day_based' || type === 'whole_days') {
                if (!this.selectedDate || (this.selectedDate && this.rangeEndDate) || isoDate < this.selectedDate) {
                    this.selectedDate = isoDate;
                    this.rangeEndDate = null;
                    if (type === 'whole_days' && !this.resource.allow_multi_day) {
                        this.commitValue(
                            formatDate(isoDate, this.config.date_format, this.locale),
                            `${isoDate} 00:00:00`,
                            `${isoDate} 23:59:59`
                        );
                        this.close();
                    }
                } else {
                    this.rangeEndDate = isoDate;
                    const fmtStart = formatDate(this.selectedDate, this.config.date_format, this.locale);
                    const fmtEnd = formatDate(this.rangeEndDate, this.config.date_format, this.locale);
                    if (this.secondaryInput) {
                        this.secondaryInput.value = fmtEnd;
                        this.secondaryInput.dispatchEvent(new Event('change', { bubbles: true }));
                        this.commitValue(fmtStart, `${this.selectedDate} 00:00:00`, `${this.rangeEndDate} 23:59:59`);
                    } else {
                        this.commitValue(`${fmtStart} → ${fmtEnd}`, `${this.selectedDate} 00:00:00`, `${this.rangeEndDate} 23:59:59`);
                    }
                    this.close();
                }
                this.render();
                return;
            }

            if (type === 'simple') {
                this.selectedDate = isoDate;
                this.commitValue(
                    formatDate(isoDate, this.config.date_format, this.locale),
                    `${isoDate} 00:00:00`,
                    `${isoDate} 23:59:59`
                );
                this.render();
                this.close();
                return;
            }

            // fixed_slots, scheduled_sessions, flexible_range
            this.selectedDate = isoDate;
            this.selectedSlot = null;
            this.fetchDaySlots(isoDate);
        }

        onSelectSlot(slot) {
            this.selectedSlot = slot;
            const dateLabel = formatDate(this.selectedDate, this.config.date_format, this.locale);
            const timeLabel = `${formatTime(slot.start, this.config.time_format)} - ${formatTime(slot.end, this.config.time_format)}`;
            this.commitValue(`${dateLabel} ${timeLabel}`, slot.start_datetime, slot.end_datetime);
            this.render();
            this.close();
        }

        commitValue(displayText, startDatetime, endDatetime) {
            if (this.input) {
                this.input.value = displayText;
                this.input.dispatchEvent(new Event('input', { bubbles: true }));
                this.input.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (this.payloadInput) {
                this.payloadInput.value = JSON.stringify({
                    resource_id: this.resource.id,
                    start_datetime: startDatetime,
                    end_datetime: endDatetime,
                    quantity: 1,
                });
            }
        }

        handleKeydown(e) {
            if (e.key === 'Escape') {
                this.close();
                if (this.input) this.input.focus();
                return;
            }
            const active = document.activeElement;
            if (!active || !active.classList.contains('padwp-day')) return;

            const days = Array.from(this.el.querySelectorAll('.padwp-day:not(:disabled)'));
            const idx = days.indexOf(active);
            if (idx === -1) return;

            let nextIdx = idx;
            if (e.key === 'ArrowRight') nextIdx = Math.min(days.length - 1, idx + 1);
            else if (e.key === 'ArrowLeft') nextIdx = Math.max(0, idx - 1);
            else if (e.key === 'ArrowDown') nextIdx = Math.min(days.length - 1, idx + 7);
            else if (e.key === 'ArrowUp') nextIdx = Math.max(0, idx - 7);
            else return;

            e.preventDefault();
            if (days[nextIdx]) days[nextIdx].focus();
        }

        t(key) {
            const strings = this.config.i18n || {};
            const defaults = {
                loading: 'Consultando disponibilidad...',
                no_slots: 'No hay horarios disponibles para esta fecha.',
                select_time: 'Selecciona un horario',
                prev_month: 'Mes anterior',
                next_month: 'Mes siguiente',
            };
            return strings[key] || defaults[key] || key;
        }
    }

    function boot() {
        const cfg = window.PadWPConfig;
        if (!cfg || !Array.isArray(cfg.resources)) return;

        cfg.resources.forEach((res) => {
            if (!res.css_selector) return;
            let targets = [];
            try {
                targets = Array.from(document.querySelectorAll(res.css_selector));
            } catch (err) {
                return;
            }
            targets.forEach((el) => {
                const input = el.tagName === 'INPUT' ? el : el.querySelector('input');
                if (!input || input.dataset.padwpBound === '1') return;
                input.dataset.padwpBound = '1';
                new PadWPPicker(input, res, cfg);
            });
        });
    }

    window.PickAdateWP = {
        boot,
        createPreview(container, options) {
            const demoResource = {
                id: 0,
                name: 'Vista Previa',
                booking_type: 'fixed_slots',
                capacity: 3,
                timezone: options.default_timezone || 'UTC',
                fast_year_selector: false,
            };
            return new PadWPPicker(null, demoResource, Object.assign({}, options, {
                previewMode: true,
                mountContainer: container,
            }));
        },
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window, document);
