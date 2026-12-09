// =============================================================================
// SEDERG_PAY — Selector de fecha unificado
//
// Sustituye a `<input type="date">` (cuyo calendario dibuja el sistema
// operativo y no se puede estilizar) por un calendario propio con la misma
// visualidad que el selector de idioma y los comboboxes:
//   · trigger tipo pill con icono de calendario y chevron animado
//   · popover en portal (no lo recorta ningún contenedor)
//   · tokens --lang-* compartidos por los 6 temas
//   · teclado completo (flechas, PageUp/PageDown, Home/End, Enter, Escape)
//   · min/max, hoy y borrado para campos opcionales
// =============================================================================

import { KeyboardEvent as ReactKeyboardEvent, useCallback, useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Language, translate } from './i18n';
import { Icon } from './icons';

export type DatePickerProps = {
  language: Language;
  name?: string;
  id?: string;
  /** Valor en formato `YYYY-MM-DD`. */
  value?: string;
  defaultValue?: string;
  onChange?: (value: string) => void;
  required?: boolean;
  disabled?: boolean;
  /** Fecha mínima en formato `YYYY-MM-DD`. */
  min?: string;
  /** Fecha máxima en formato `YYYY-MM-DD`. */
  max?: string;
  invalid?: boolean;
  describedBy?: string;
  ariaLabel?: string;
  className?: string;
};

type MenuPosition = {
  left: number;
  top?: number;
  bottom?: number;
  width: number;
  up: boolean;
};

const MENU_GAP = 8;
const VIEWPORT_MARGIN = 10;
const MENU_WIDTH = 320;
const REF_MONDAY = new Date(2024, 0, 1); // 2024-01-01 fue lunes.

const pad = (value: number) => String(value).padStart(2, '0');
const toIso = (date: Date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
const atMidnight = (date: Date) => new Date(date.getFullYear(), date.getMonth(), date.getDate());
const startOfMonth = (date: Date) => new Date(date.getFullYear(), date.getMonth(), 1);
const daysInMonth = (date: Date) => new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate();
const addDays = (date: Date, days: number) => new Date(date.getFullYear(), date.getMonth(), date.getDate() + days);
const sameDay = (a: Date | null, b: Date | null) =>
  Boolean(a && b && a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate());

function parseIso(value?: string): Date | null {
  if (!value) return null;
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!match) return null;
  const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
  return Number.isNaN(date.getTime()) || toIso(date) !== value ? null : date;
}

function localeFor(language: Language): string {
  return language === 'ru' ? 'ru-RU' : language === 'en' ? 'en-US' : 'es-ES';
}

export function DatePicker({
  language,
  name,
  id: idProp,
  value,
  defaultValue,
  onChange,
  required = false,
  disabled = false,
  min,
  max,
  invalid = false,
  describedBy,
  ariaLabel,
  className = '',
}: DatePickerProps): JSX.Element {
  const generatedId = useId();
  const id = idProp ?? generatedId;
  const menuId = `${id}-dialog`;
  const monthLabelId = `${id}-month`;
  const t = (key: string) => translate(language, key);
  const locale = localeFor(language);

  const [internalValue, setInternalValue] = useState<string>(() => defaultValue ?? '');
  const currentValue = value !== undefined ? value : internalValue;
  const selectedDate = parseIso(currentValue);
  const minDate = parseIso(min);
  const maxDate = parseIso(max);
  const today = new Date();

  const [open, setOpen] = useState(false);
  const [position, setPosition] = useState<MenuPosition | null>(null);
  const [viewMonth, setViewMonth] = useState<Date>(() => startOfMonth(selectedDate ?? today));
  const [activeDate, setActiveDate] = useState<Date>(() => selectedDate ?? today);

  const triggerRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);

  const isDisabled = useCallback(
    (date: Date) => {
      const time = atMidnight(date).getTime();
      if (minDate && time < atMidnight(minDate).getTime()) return true;
      if (maxDate && time > atMidnight(maxDate).getTime()) return true;
      return false;
    },
    [maxDate, minDate],
  );

  const clampDate = useCallback(
    (date: Date) => {
      if (minDate && atMidnight(date).getTime() < atMidnight(minDate).getTime()) return atMidnight(minDate);
      if (maxDate && atMidnight(date).getTime() > atMidnight(maxDate).getTime()) return atMidnight(maxDate);
      return date;
    },
    [maxDate, minDate],
  );

  const computePosition = useCallback((): MenuPosition | null => {
    const rect = triggerRef.current?.getBoundingClientRect();
    if (!rect) return null;
    const spaceBelow = window.innerHeight - rect.bottom - MENU_GAP - VIEWPORT_MARGIN;
    const spaceAbove = rect.top - MENU_GAP - VIEWPORT_MARGIN;
    const up = spaceBelow < 360 && spaceAbove > spaceBelow;
    const width = Math.min(MENU_WIDTH, window.innerWidth - VIEWPORT_MARGIN * 2);
    const left = Math.min(
      Math.max(VIEWPORT_MARGIN, rect.left),
      Math.max(VIEWPORT_MARGIN, window.innerWidth - width - VIEWPORT_MARGIN),
    );
    return up
      ? { left, bottom: window.innerHeight - rect.top + MENU_GAP, width, up }
      : { left, top: rect.bottom + MENU_GAP, width, up };
  }, []);

  const openMenu = useCallback(() => {
    if (disabled) return;
    const active = clampDate(selectedDate ?? today);
    setActiveDate(active);
    setViewMonth(startOfMonth(active));
    setPosition(computePosition());
    setOpen(true);
  }, [clampDate, computePosition, disabled, selectedDate, today]);

  const closeMenu = useCallback((restoreFocus = false) => {
    setOpen(false);
    if (restoreFocus) triggerRef.current?.focus();
  }, []);

  useEffect(() => {
    if (!open) return;
    const reposition = () => setPosition(computePosition());
    const onPointerDown = (event: MouseEvent) => {
      const target = event.target as Node;
      if (triggerRef.current?.contains(target) || menuRef.current?.contains(target)) return;
      setOpen(false);
    };
    const onDocumentKey = (event: globalThis.KeyboardEvent) => {
      if (event.key === 'Escape') {
        setOpen(false);
        triggerRef.current?.focus();
      }
    };
    window.addEventListener('resize', reposition);
    window.addEventListener('scroll', reposition, true);
    document.addEventListener('mousedown', onPointerDown);
    document.addEventListener('keydown', onDocumentKey);
    return () => {
      window.removeEventListener('resize', reposition);
      window.removeEventListener('scroll', reposition, true);
      document.removeEventListener('mousedown', onPointerDown);
      document.removeEventListener('keydown', onDocumentKey);
    };
  }, [computePosition, open]);

  useEffect(() => {
    if (!open) return;
    menuRef.current?.querySelector<HTMLElement>('.ui-date-grid')?.focus();
  }, [open]);

  const selectDate = useCallback(
    (date: Date) => {
      if (isDisabled(date)) return;
      const iso = toIso(date);
      if (value === undefined) setInternalValue(iso);
      onChange?.(iso);
      closeMenu(true);
    },
    [closeMenu, isDisabled, onChange, value],
  );

  const moveActive = useCallback(
    (next: Date) => {
      const clamped = clampDate(next);
      setActiveDate(clamped);
      setViewMonth(startOfMonth(clamped));
    },
    [clampDate],
  );

  const shiftActiveMonth = useCallback(
    (delta: number) => {
      const target = new Date(activeDate.getFullYear(), activeDate.getMonth() + delta, 1);
      const day = Math.min(activeDate.getDate(), daysInMonth(target));
      moveActive(new Date(target.getFullYear(), target.getMonth(), day));
    },
    [activeDate, moveActive],
  );

  const shiftViewMonth = useCallback(
    (delta: number) => {
      const target = new Date(viewMonth.getFullYear(), viewMonth.getMonth() + delta, 1);
      const day = Math.min(activeDate.getDate(), daysInMonth(target));
      moveActive(new Date(target.getFullYear(), target.getMonth(), day));
    },
    [activeDate, moveActive, viewMonth],
  );

  const onGridKeyDown = (event: ReactKeyboardEvent<HTMLDivElement>) => {
    switch (event.key) {
      case 'ArrowLeft':
        event.preventDefault();
        moveActive(addDays(activeDate, -1));
        break;
      case 'ArrowRight':
        event.preventDefault();
        moveActive(addDays(activeDate, 1));
        break;
      case 'ArrowUp':
        event.preventDefault();
        moveActive(addDays(activeDate, -7));
        break;
      case 'ArrowDown':
        event.preventDefault();
        moveActive(addDays(activeDate, 7));
        break;
      case 'Home': {
        event.preventDefault();
        const weekStart = language === 'en' ? 0 : 1;
        const offset = (activeDate.getDay() - weekStart + 7) % 7;
        moveActive(addDays(activeDate, -offset));
        break;
      }
      case 'End': {
        event.preventDefault();
        const weekStart = language === 'en' ? 0 : 1;
        const offset = (activeDate.getDay() - weekStart + 7) % 7;
        moveActive(addDays(activeDate, 6 - offset));
        break;
      }
      case 'PageUp':
        event.preventDefault();
        shiftActiveMonth(-1);
        break;
      case 'PageDown':
        event.preventDefault();
        shiftActiveMonth(1);
        break;
      case 'Enter':
      case ' ':
        event.preventDefault();
        selectDate(activeDate);
        break;
      case 'Escape':
        event.preventDefault();
        closeMenu(true);
        break;
      default:
        break;
    }
  };

  const weekdayStart = language === 'en' ? 0 : 1;
  const weekdayFormat = new Intl.DateTimeFormat(locale, { weekday: 'short' });
  const weekdayLabels = Array.from({ length: 7 }, (_, index) =>
    weekdayFormat.format(addDays(REF_MONDAY, weekdayStart === 1 ? index : (index + 6) % 7)),
  );

  const firstOffset = (viewMonth.getDay() - weekdayStart + 7) % 7;
  const rowCount = Math.ceil((firstOffset + daysInMonth(viewMonth)) / 7);
  const gridStart = addDays(viewMonth, -firstOffset);
  const weeks = Array.from({ length: rowCount }, (_, week) =>
    Array.from({ length: 7 }, (_, day) => addDays(gridStart, week * 7 + day)),
  );

  const monthLabel = new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }).format(viewMonth);
  const fullDayFormat = new Intl.DateTimeFormat(locale, { dateStyle: 'full' });
  const displayFormat = new Intl.DateTimeFormat(locale, { day: '2-digit', month: 'short', year: 'numeric' });
  const displayValue = selectedDate ? displayFormat.format(selectedDate) : '';
  const activeCellId = `${id}-day-${toIso(activeDate)}`;

  const previousMonthDisabled = minDate
    ? new Date(viewMonth.getFullYear(), viewMonth.getMonth(), 0).getTime() < atMidnight(minDate).getTime()
    : false;
  const nextMonthDisabled = maxDate
    ? new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 1).getTime() > atMidnight(maxDate).getTime()
    : false;
  const todayDisabled = isDisabled(today);

  const wrapperClass = [
    'ui-date',
    open ? 'is-open' : '',
    disabled ? 'is-disabled' : '',
    className,
  ].filter(Boolean).join(' ');

  return <span className={wrapperClass}>
    <button
      ref={triggerRef}
      id={id}
      type="button"
      className="ui-select-trigger ui-date-trigger"
      aria-haspopup="dialog"
      aria-expanded={open}
      aria-controls={menuId}
      aria-label={ariaLabel}
      aria-required={required || undefined}
      aria-invalid={invalid || undefined}
      aria-describedby={describedBy}
      aria-disabled={disabled || undefined}
      disabled={disabled}
      onClick={() => (open ? closeMenu() : openMenu())}
      onKeyDown={(event) => {
        if (open && event.key === 'Escape') {
          event.preventDefault();
          closeMenu(true);
        } else if (!open && (event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ')) {
          event.preventDefault();
          openMenu();
        }
      }}
    >
      <Icon name="calendar" className="ui-date-icon" />
      <span className={`ui-date-value${selectedDate ? '' : ' is-placeholder'}`}>
        {selectedDate ? displayValue : t('datePicker.selectDate')}
      </span>
      <svg className="ui-select-chevron" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
        <path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    </button>

    {name ? <input type="hidden" name={name} value={currentValue} /> : null}

    {open && position ? createPortal(
      <div
        ref={menuRef}
        id={menuId}
        role="dialog"
        aria-modal="false"
        aria-label={ariaLabel ?? t('datePicker.selectDate')}
        className={`ui-date-menu${position.up ? ' ui-date-menu-up' : ''}`}
        style={{
          left: `${position.left}px`,
          top: position.top !== undefined ? `${position.top}px` : undefined,
          bottom: position.bottom !== undefined ? `${position.bottom}px` : undefined,
          width: `${position.width}px`,
        }}
        onBlur={(event) => {
          const next = event.relatedTarget as Node | null;
          if (next && event.currentTarget.contains(next)) return;
          setOpen(false);
        }}
      >
        <div className="ui-date-head">
          <button
            type="button"
            className="ui-date-nav"
            aria-label={t('datePicker.previousMonth')}
            disabled={previousMonthDisabled}
            onClick={() => shiftViewMonth(-1)}
          >
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6" /></svg>
          </button>
          <div className="ui-date-month" id={monthLabelId} aria-live="polite">{monthLabel}</div>
          <button
            type="button"
            className="ui-date-nav"
            aria-label={t('datePicker.nextMonth')}
            disabled={nextMonthDisabled}
            onClick={() => shiftViewMonth(1)}
          >
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg>
          </button>
        </div>

        <div className="ui-date-weekdays" aria-hidden="true">
          {weekdayLabels.map((label, index) => <span key={index}>{label}</span>)}
        </div>

        <div
          className="ui-date-grid"
          role="grid"
          aria-labelledby={monthLabelId}
          tabIndex={0}
          aria-activedescendant={activeCellId}
          onKeyDown={onGridKeyDown}
        >
          {weeks.map((week, weekIndex) => <div className="ui-date-row" role="row" key={weekIndex}>
            {week.map((day) => {
              const cellId = `${id}-day-${toIso(day)}`;
              const isSelected = sameDay(day, selectedDate);
              const isToday = sameDay(day, today);
              const isActive = sameDay(day, activeDate);
              const outside = day.getMonth() !== viewMonth.getMonth();
              const dayDisabled = isDisabled(day);
              const dayClass = [
                'ui-date-day',
                outside ? 'is-outside' : '',
                isSelected ? 'is-selected' : '',
                isToday ? 'is-today' : '',
                isActive ? 'is-active' : '',
                dayDisabled ? 'is-disabled' : '',
              ].filter(Boolean).join(' ');
              return <div
                key={cellId}
                id={cellId}
                role="gridcell"
                aria-selected={isSelected}
                aria-disabled={dayDisabled || undefined}
                className="ui-date-cell"
              >
                <button
                  type="button"
                  className={dayClass}
                  tabIndex={-1}
                  disabled={dayDisabled}
                  aria-label={fullDayFormat.format(day)}
                  aria-current={isToday ? 'date' : undefined}
                  onClick={() => selectDate(day)}
                >
                  {day.getDate()}
                </button>
              </div>;
            })}
          </div>)}
        </div>

        <div className="ui-date-foot">
          <button type="button" className="ui-date-action" disabled={todayDisabled} onClick={() => selectDate(today)}>
            {t('datePicker.today')}
          </button>
          {!required ? <button
            type="button"
            className="ui-date-action"
            onClick={() => {
              if (value === undefined) setInternalValue('');
              onChange?.('');
              closeMenu(true);
            }}
          >
            {t('datePicker.clear')}
          </button> : null}
        </div>
      </div>,
      document.body,
    ) : null}
  </span>;
}
