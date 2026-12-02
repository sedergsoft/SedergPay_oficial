/**
 * Apertura de Transfermóvil desde la web mediante el deep link que expone la
 * APK oficial:
 *
 *   transfermovil://tm_compra_en_linea/action?id_transaccion=...&importe=...
 *     &moneda=CUP&numero_proveedor=...&descripcion=...
 *
 * La actividad OnLdCz6d63 lee esos parámetros y continúa el flujo de compra
 * en línea. El esquema propio es más fiable que el enlace https, porque el
 * manifiesto de esta versión no declara android:autoVerify en el App Link.
 */

import QRCode, { QRCodeToDataURLOptions } from 'qrcode';

export type TransfermovilPurchase = {
  idTransaccion: string;
  importe: string | number;
  moneda: string;
  numeroProveedor: string | number;
  descripcion?: string;
};

export type TransfermovilClassicTransfer = {
  /** Cuenta destino de 16 dígitos. */
  cuenta: string;
  /** Móvil que recibirá la confirmación. Acepta 8 dígitos o 10 con prefijo 53. */
  movilConfirmacion: string;
};

const onlyDigits = (value: string | number): string => String(value ?? '').replace(/\D/g, '');

const ANDROID_USER_AGENT = /Android/i;

export function isAndroidDevice(): boolean {
  return typeof navigator !== 'undefined' && ANDROID_USER_AGENT.test(navigator.userAgent);
}

/**
 * Construye el contenido del QR de transferencia clásica que interpreta la APK:
 *
 *   TRANSFERMOVIL_ETECSA,TRANSFERENCIA,<cuenta 16 dígitos>,<móvil 8 dígitos>,
 *
 * La APK solo lee las posiciones 2 y 3. No existe un campo para el importe:
 * el usuario tendrá que escribirlo en la pantalla de transferencia.
 */
export function buildClassicTransferPayload(transfer: TransfermovilClassicTransfer): string {
  const cuenta = onlyDigits(transfer.cuenta);
  let movil = onlyDigits(transfer.movilConfirmacion);

  if (cuenta.length !== 16) {
    throw new Error('La cuenta destino debe tener exactamente 16 dígitos.');
  }

  // La APK acepta 8 o 10 dígitos; si recibe 10 elimina los dos primeros.
  // Normalizamos a los 8 dígitos locales para que el resultado sea inequívoco.
  if (movil.length === 10) movil = movil.slice(2);
  if (movil.length !== 8) {
    throw new Error('El móvil de confirmación debe tener 8 dígitos, o 10 con el prefijo 53.');
  }

  return `TRANSFERMOVIL_ETECSA,TRANSFERENCIA,${cuenta},${movil},`;
}

/**
 * Genera la imagen PNG del QR clásico listo para mostrar en la web.
 * Al escanearlo, Transfermóvil abre la pantalla de transferencia con la cuenta
 * destino y el móvil de confirmación ya rellenados.
 */
export async function createClassicTransferQrDataUrl(
  transfer: TransfermovilClassicTransfer,
  options: QRCodeToDataURLOptions = {},
): Promise<string> {
  return QRCode.toDataURL(buildClassicTransferPayload(transfer), {
    width: 320,
    margin: 2,
    errorCorrectionLevel: 'M',
    color: { dark: '#0B1B33', light: '#FFFFFF' },
    ...options,
  });
}

export type ClassicTransferQr = {
  /** Texto exacto que viaja dentro del QR. */
  payload: string;
  /** Imagen PNG en data URL lista para un <img>. */
  dataUrl: string;
};

/**
 * Genera en una sola llamada el payload y la imagen del QR clásico.
 * Es la función que debe usar la vista para no duplicar la lógica de formato.
 */
export async function createClassicTransferQr(
  transfer: TransfermovilClassicTransfer,
  options: QRCodeToDataURLOptions = {},
): Promise<ClassicTransferQr> {
  const payload = buildClassicTransferPayload(transfer);
  const dataUrl = await createClassicTransferQrDataUrl(transfer, options);
  return { payload, dataUrl };
}

/**
 * Intención Android que abre la app oficial de Transfermóvil.
 *
 * La APK solo exporta la actividad OnLdCz6d63 y su único deep link es
 * `transfermovil://tm_compra_en_linea/action` (compra en línea). No existe un
 * deep link para transferencia clásica, por lo que este intent solo abre la
 * app: el prellenado de cuenta y móvil se consigue escaneando el QR desde la
 * opción «Escanear QR» de Transfermóvil.
 */
export function buildTransfermovilOpenIntent(): string {
  // Launcher declarado en el manifiesto: SiQqFY1bkk (MAIN + LAUNCHER, exported).
  // Usamos component explícito; es más fiable que resolver solo por package en
  // Chrome/WebViews Android, donde un intent implícito puede ser ignorado.
  return 'intent://#Intent;action=android.intent.action.MAIN;category=android.intent.category.LAUNCHER;launchFlags=0x10000000;component=cu.etecsa.cubacel.tr.tm/cu.etecsa.cubacel.tr.tm.SiQqFY1bkk;end';
}

/**
 * Abre Transfermóvil en Android. Devuelve false si el dispositivo no es
 * Android o si la app no respondió.
 */
export async function openTransfermovilApp(timeoutMs = 1800): Promise<boolean> {
  if (!isAndroidDevice()) return false;
  return launchAndroidApp(buildTransfermovilOpenIntent(), timeoutMs);
}

/**
 * Construye y valida el deep link de compra en línea.
 * Lanza un Error si faltan datos que la APK necesita para procesar el pago.
 */
export function buildTransfermovilDeepLink(purchase: TransfermovilPurchase): string {
  const idTransaccion = String(purchase.idTransaccion ?? '').trim();
  const importe = String(purchase.importe ?? '').trim().replace(',', '.');
  const moneda = String(purchase.moneda ?? '').trim().toUpperCase();
  const numeroProveedor = String(purchase.numeroProveedor ?? '').trim();

  if (!idTransaccion) throw new Error('Falta id_transaccion.');
  if (!importe || !Number.isFinite(Number(importe)) || Number(importe) <= 0) {
    throw new Error('El importe no es válido.');
  }
  if (!moneda) throw new Error('Falta la moneda.');
  if (!/^\d{1,12}$/.test(numeroProveedor)) {
    throw new Error('El número de proveedor debe contener solo dígitos.');
  }

  const params = new URLSearchParams({
    id_transaccion: idTransaccion,
    importe,
    moneda,
    numero_proveedor: numeroProveedor,
  });

  const descripcion = purchase.descripcion?.trim();
  if (descripcion) params.set('descripcion', descripcion.slice(0, 120));

  return `transfermovil://tm_compra_en_linea/action?${params.toString()}`;
}

/**
 * Abre una URL de app Android y espera a que la pestaña pase a segundo plano.
 * Devuelve true si parece que la app se abrió y false si el navegador siguió
 * visible al agotarse el tiempo de espera.
 *
 * Debe llamarse directamente desde un manejador de clic: los navegadores
 * móviles bloquean las aperturas de esquemas personalizados que no nacen de
 * una interacción del usuario.
 */
export function launchAndroidApp(url: string, timeoutMs = 1800): Promise<boolean> {
  return new Promise((resolve) => {
    if (!isAndroidDevice()) {
      resolve(false);
      return;
    }

    let settled = false;
    let timer = 0;

    const cleanup = () => {
      document.removeEventListener('visibilitychange', onVisibilityChange);
      window.removeEventListener('blur', onBlur);
      window.removeEventListener('pagehide', onPageHide);
      window.clearTimeout(timer);
    };

    const finish = (opened: boolean) => {
      if (settled) return;
      settled = true;
      cleanup();
      resolve(opened);
    };

    const onVisibilityChange = () => {
      if (document.hidden) finish(true);
    };

    const onBlur = () => {
      if (document.hidden) finish(true);
    };

    const onPageHide = () => finish(true);

    document.addEventListener('visibilitychange', onVisibilityChange);
    window.addEventListener('blur', onBlur);
    window.addEventListener('pagehide', onPageHide);

    timer = window.setTimeout(() => finish(false), timeoutMs);

    try {
      window.location.href = url;
    } catch {
      finish(false);
    }
  });
}

/**
 * Atajo para abrir Transfermóvil con una compra en línea.
 * Devuelve false si el dispositivo no es Android o si la app no respondió.
 */
export async function openTransfermovilPurchase(
  purchase: TransfermovilPurchase,
  timeoutMs = 1800,
): Promise<boolean> {
  if (!isAndroidDevice()) return false;
  const deepLink = buildTransfermovilDeepLink(purchase);
  return launchAndroidApp(deepLink, timeoutMs);
}
