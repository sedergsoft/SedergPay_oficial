// =============================================================================
// SEDERG_PAY — Combobox unificado
//
// Sustituye a los <select> nativos (cuyo menú lo dibuja el sistema operativo y
// no se puede estilizar) por un listbox propio con la misma visualidad que el
// selector de idioma:
//   · trigger tipo pill con chevron animado
//   · menú flotante en portal (no lo recorta ningún contenedor)
//   · opciones con hover/selección y check
//   · teclado completo (flechas, Home/End, Enter, Escape, Tab)
//   · etiqueta accesible, aria-required y aria-invalid
// =============================================================================

import { KeyboardEvent as ReactKeyboardEvent, ReactNode, useCallback, useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Icon } from './icons';

export type SelectOption = {
  value: string;
  label: ReactNode;
  disabled?: boolean;
};

export type SelectProps = {
  options: SelectOption[];
  /** Modo controlado. */
  value?: string;
  /** Modo no controlado: valor inicial. */
  defaultValue?: string;
  onChange?: (value: string) => void;
  name?: string;
  id?: string;
  required?: boolean;
  disabled?: boolean;
  placeholder?: string;
  ariaLabel?: string;
  invalid?: boolean;
  describedBy?: string;
  className?: string;
  triggerClassName?: string;
};

type MenuPosition = {
  left: number;
  top?: number;
  bottom?: number;
  width: number;
  maxHeight: number;
  up: boolean;
};

const MENU_GAP = 8;
const VIEWPORT_MARGIN = 10;
const MIN_MENU_WIDTH = 200;
const MAX_MENU_HEIGHT = 340;

export function Select({
  options,
  value,
  defaultValue,
  onChange,
  name,
  id: idProp,
  required = false,
  disabled = false,
  placeholder = '—',
  ariaLabel,
  invalid = false,
  describedBy,
  className = '',
  triggerClassName = '',
}: SelectProps): JSX.Element {
  const generatedId = useId();
  const id = idProp ?? generatedId;
  const listId = `${id}-listbox`;

  // Igual que un <select> nativo: si no es controlado y no se indica
  // defaultValue, arranca en la primera opción disponible.
  const [internalValue, setInternalValue] = useState<string | undefined>(() => defaultValue);
  const currentValue = value !== undefined ? value : (internalValue ?? options[0]?.value ?? '');
  const [open, setOpen] = useState(false);
  const [position, setPosition] = useState<MenuPosition | null>(null);
  const [activeIndex, setActiveIndex] = useState(0);

  const triggerRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);

  const selectedIndex = options.findIndex((option) => option.value === currentValue);
  const selected = selectedIndex >= 0 ? options[selectedIndex] : undefined;

  const computePosition = useCallback((): MenuPosition | null => {
    const rect = triggerRef.current?.getBoundingClientRect();
    if (!rect) return null;
    const spaceBelow = window.innerHeight - rect.bottom - MENU_GAP - VIEWPORT_MARGIN;
    const spaceAbove = rect.top - MENU_GAP - VIEWPORT_MARGIN;
    const up = spaceBelow < 220 && spaceAbove > spaceBelow;
    const maxHeight = Math.max(160, Math.min(MAX_MENU_HEIGHT, up ? spaceAbove : spaceBelow));
    const width = Math.min(
      Math.max(rect.width, MIN_MENU_WIDTH),
      Math.max(MIN_MENU_WIDTH, window.innerWidth - VIEWPORT_MARGIN * 2),
    );
    const left = Math.min(
      Math.max(VIEWPORT_MARGIN, rect.left),
      Math.max(VIEWPORT_MARGIN, window.innerWidth - width - VIEWPORT_MARGIN),
    );

    return up
      ? { left, bottom: window.innerHeight - rect.top + MENU_GAP, width, maxHeight, up }
      : { left, top: rect.bottom + MENU_GAP, width, maxHeight, up };
  }, []);

  const openMenu = useCallback(() => {
    if (disabled) return;
    setPosition(computePosition());
    setActiveIndex(selectedIndex >= 0 ? selectedIndex : 0);
    setOpen(true);
  }, [computePosition, disabled, selectedIndex]);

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
      if (event.key === 'Escape') setOpen(false);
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
  }, [open, computePosition]);

  const selectOption = useCallback(
    (option: SelectOption) => {
      if (option.disabled) return;
      if (value === undefined) setInternalValue(option.value);
      onChange?.(option.value);
      closeMenu(true);
    },
    [closeMenu, onChange, value],
  );

  const step = useCallback(
    (index: number, delta: number): number => {
      const total = options.length;
      if (total === 0) return index;
      for (let offset = 1; offset <= total; offset += 1) {
        const candidate = ((index + delta * offset) % total + total) % total;
        if (!options[candidate].disabled) return candidate;
      }
      return index;
    },
    [options],
  );

  const onTriggerKeyDown = (event: ReactKeyboardEvent<HTMLButtonElement>) => {
    if (disabled) return;
    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault();
        if (!open) openMenu();
        else setActiveIndex((index) => step(index, 1));
        break;
      case 'ArrowUp':
        event.preventDefault();
        if (!open) openMenu();
        else setActiveIndex((index) => step(index, -1));
        break;
      case 'Home':
        if (open) {
          event.preventDefault();
          setActiveIndex(step(-1, 1));
        }
        break;
      case 'End':
        if (open) {
          event.preventDefault();
          setActiveIndex(step(options.length, -1));
        }
        break;
      case 'Enter':
      case ' ':
        event.preventDefault();
        if (open) {
          const option = options[activeIndex];
          if (option) selectOption(option);
        } else {
          openMenu();
        }
        break;
      case 'Escape':
        if (open) {
          event.preventDefault();
          closeMenu();
        }
        break;
      case 'Tab':
        if (open) setOpen(false);
        break;
      default:
        break;
    }
  };

  const wrapperClass = [
    'ui-select',
    open ? 'is-open' : '',
    disabled ? 'is-disabled' : '',
    className,
  ].filter(Boolean).join(' ');

  const triggerClass = ['ui-select-trigger', triggerClassName].filter(Boolean).join(' ');

  return <span className={wrapperClass}>
    <button
      ref={triggerRef}
      id={id}
      type="button"
      role="combobox"
      className={triggerClass}
      aria-haspopup="listbox"
      aria-expanded={open}
      aria-controls={listId}
      aria-activedescendant={open && options[activeIndex] ? `${listId}-${activeIndex}` : undefined}
      aria-label={ariaLabel}
      aria-required={required || undefined}
      aria-invalid={invalid || undefined}
      aria-describedby={describedBy}
      aria-disabled={disabled || undefined}
      disabled={disabled}
      onClick={() => (open ? closeMenu() : openMenu())}
      onKeyDown={onTriggerKeyDown}
      onBlur={() => { if (open) setOpen(false); }}
    >
      <span className="ui-select-value">{selected ? selected.label : placeholder}</span>
      <svg className="ui-select-chevron" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
        <path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    </button>

    {name ? <input type="hidden" name={name} value={currentValue} /> : null}

    {open && position ? createPortal(
      <div
        ref={menuRef}
        id={listId}
        role="listbox"
        aria-label={ariaLabel}
        className={`ui-select-menu${position.up ? ' ui-select-menu-up' : ''}`}
        style={{
          left: `${position.left}px`,
          top: position.top !== undefined ? `${position.top}px` : undefined,
          bottom: position.bottom !== undefined ? `${position.bottom}px` : undefined,
          width: `${position.width}px`,
          maxHeight: `${position.maxHeight}px`,
        }}
        onMouseDown={(event) => event.preventDefault()}
      >
        {options.map((option, index) => {
          const isSelected = option.value === currentValue;
          return <div
            key={option.value}
            id={`${listId}-${index}`}
            role="option"
            aria-selected={isSelected}
            aria-disabled={option.disabled || undefined}
            className={[
              'ui-select-option',
              isSelected ? 'is-selected' : '',
              index === activeIndex ? 'is-active' : '',
              option.disabled ? 'is-disabled' : '',
            ].filter(Boolean).join(' ')}
            onMouseEnter={() => { if (!option.disabled) setActiveIndex(index); }}
            onClick={() => selectOption(option)}
          >
            <span className="ui-select-option-label">{option.label}</span>
            <span className="ui-select-option-check" aria-hidden="true">
              {isSelected ? <Icon name="check" /> : null}
            </span>
          </div>;
        })}
      </div>,
      document.body,
    ) : null}
  </span>;
}
