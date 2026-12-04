// =============================================================================
// SEDERG_PAY — Norma única de formularios
//
// Todo campo obligatorio se marca de forma consistente y accesible:
//   · marca visual `*` (aria-hidden) + `aria-required="true"` + `required` nativo
//   · leyenda al inicio del formulario (`RequiredLegend`)
//   · etiqueta asociada, `aria-describedby` a hint/error, `aria-invalid`
//   · error inline `role="alert"` + `aria-errormessage`
//
// La marca refleja EXACTAMENTE la validación real del backend (422).
// =============================================================================

import { ChangeEvent, ReactNode, useId } from 'react';

/** Marca visual de campo obligatorio. El asterisco es decorativo para AT. */
export function RequiredMark(): JSX.Element {
  return <span className="field-required" aria-hidden="true">*</span>;
}

/** Campo opcional explícito (no requiere acción del usuario). */
export function OptionalMark({ label }: { label: string }): JSX.Element {
  return <span className="field-optional" aria-hidden="true">({label})</span>;
}

/** Leyenda al inicio de cada formulario. */
export function RequiredLegend({ label, className }: { label: string; className?: string }): JSX.Element {
  return <p className={`form-required-legend${className ? ' ' + className : ''}`}>
    <span className="field-required" aria-hidden="true">*</span> {label}
  </p>;
}

/** Caja de error inline accesible. */
export function FieldError({ id, message }: { id?: string; message?: string }): JSX.Element | null {
  if (!message) return null;
  return <small className="field-error-message" id={id} role="alert">{message}</small>;
}

/** Hint accesible. */
export function FieldHint({ id, children }: { id?: string; children: ReactNode }): JSX.Element | null {
  if (children === undefined || children === null || children === '') return null;
  return <small className="field-hint" id={id}>{children}</small>;
}

export type CheckboxFieldProps = {
  name?: string;
  label: ReactNode;
  required?: boolean;
  hint?: ReactNode;
  error?: string;
  checked?: boolean;
  defaultChecked?: boolean;
  disabled?: boolean;
  onChange?: (event: ChangeEvent<HTMLInputElement>) => void;
};

/** Casilla accesible con marca de obligatorio. */
export function CheckboxField({ name, label, required = false, hint, error, checked, defaultChecked, disabled, onChange }: CheckboxFieldProps): JSX.Element {
  const id = useId();
  const hintId = hint ? `${id}-hint` : undefined;
  const errorId = error ? `${id}-error` : undefined;
  const describedBy = [hintId, errorId].filter(Boolean).join(' ') || undefined;
  return <label className={`field-checkbox${error ? ' field-error' : ''}`} htmlFor={id}>
    <input
      id={id}
      type="checkbox"
      name={name}
      required={required}
      aria-required={required || undefined}
      aria-invalid={!!error || undefined}
      aria-describedby={describedBy}
      checked={checked}
      defaultChecked={defaultChecked}
      disabled={disabled}
      onChange={onChange}
    />
    <span className="field-checkbox-text">
      <span>{label}{required && <> <RequiredMark /></>}</span>
      <FieldHint id={hintId}>{hint}</FieldHint>
    </span>
    <FieldError id={errorId} message={error} />
  </label>;
}

export type SelectFieldProps = {
  name?: string;
  label: ReactNode;
  required?: boolean;
  hint?: ReactNode;
  error?: string;
  value?: string;
  defaultValue?: string;
  disabled?: boolean;
  onChange?: (event: ChangeEvent<HTMLSelectElement>) => void;
  children: ReactNode;
  id?: string;
};

/** Select nativo con la misma norma de obligatorio/errores. */
export function SelectField({ name, label, required = false, hint, error, value, defaultValue, disabled, onChange, children, id }: SelectFieldProps): JSX.Element {
  const generated = useId();
  const fieldId = id ?? generated;
  const hintId = hint ? `${fieldId}-hint` : undefined;
  const errorId = error ? `${fieldId}-error` : undefined;
  const describedBy = [hintId, errorId].filter(Boolean).join(' ') || undefined;
  return <label className={error ? 'field-error' : undefined} htmlFor={fieldId}>
    {label}{required && <> <RequiredMark /></>}
    <select
      id={fieldId}
      name={name}
      required={required}
      aria-required={required || undefined}
      aria-invalid={!!error || undefined}
      aria-describedby={describedBy}
      value={value}
      defaultValue={defaultValue}
      disabled={disabled}
      onChange={onChange}
    >
      {children}
    </select>
    <FieldHint id={hintId}>{hint}</FieldHint>
    <FieldError id={errorId} message={error} />
  </label>;
}

// =============================================================================
// Modal accesible reutilizable
//  · role=dialog + aria-modal + aria-labelledby/aria-label
//  · foco atrapado (Tab/Shift+Tab), Escape, restauración de foco
//  · bloqueo de scroll del body, cierre por backdrop
// =============================================================================

import { useEffect, useRef } from 'react';

const FOCUSABLE = 'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

export type ModalProps = {
  open?: boolean;
  onClose: () => void;
  labelledBy?: string;
  label?: string;
  className?: string;
  children: ReactNode;
};

export function Modal({ open = true, onClose, labelledBy, label, className = '', children }: ModalProps): JSX.Element | null {
  const dialogRef = useRef<HTMLElement>(null);
  const previouslyFocused = useRef<HTMLElement | null>(null);

  useEffect(() => {
    if (!open) return;
    previouslyFocused.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    const focusFirst = () => {
      const node = dialogRef.current;
      if (!node) return;
      const focusable = Array.from(node.querySelectorAll<HTMLElement>(FOCUSABLE));
      (focusable[0] ?? node).focus();
    };
    const id = window.requestAnimationFrame(focusFirst);

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') { event.stopPropagation(); onClose(); return; }
      if (event.key !== 'Tab') return;
      const node = dialogRef.current;
      if (!node) return;
      const focusable = Array.from(node.querySelectorAll<HTMLElement>(FOCUSABLE)).filter((el) => el.offsetParent !== null || el === document.activeElement);
      if (focusable.length === 0) { event.preventDefault(); node.focus(); return; }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    };

    document.addEventListener('keydown', onKeyDown);
    return () => {
      window.cancelAnimationFrame(id);
      document.removeEventListener('keydown', onKeyDown);
      document.body.style.overflow = previousOverflow;
      previouslyFocused.current?.focus();
    };
  }, [open, onClose]);

  if (!open) return null;
  return (
    <div className="details-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose(); }}>
      <section
        ref={dialogRef}
        className={`details-modal card${className ? ' ' + className : ''}`}
        role="dialog"
        aria-modal="true"
        aria-labelledby={labelledBy}
        aria-label={labelledBy ? undefined : label}
        tabIndex={-1}
      >
        {children}
      </section>
    </div>
  );
}
