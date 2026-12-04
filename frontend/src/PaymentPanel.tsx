import { useEffect, useState } from 'react';
import { api, PublicPayment } from './api';
import { getInitialLanguage, translate } from './i18n';

const STATUS_LABELS: Record<string, string> = {
  pending: 'Esperando pago',
  confirmed: 'Pago confirmado',
  expired: 'Enlace vencido',
  cancelled: 'Pago cancelado',
  failed: 'Pago fallido',
};

function statusLabel(status: string): string {
  const key = `payment.status.${status}`;
  const translated = translate(getInitialLanguage(), key);
  return translated !== key ? translated : (STATUS_LABELS[status] ?? status);
}

function formatCountdown(milliseconds: number): string {
  const total = Math.max(0, Math.floor(milliseconds / 1000));
  const minutes = Math.floor(total / 60);
  const seconds = total % 60;
  return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

export function paymentTokenFromPath(): string | null {
  const match = window.location.pathname.match(/^\/pay\/([A-Za-z0-9]{16,64})\/?$/);
  return match ? match[1] : null;
}

/**
 * Standalone payer page reached by scanning the QR. It is intentionally
 * unauthenticated: the random token in the URL is the only capability needed
 * to see the amount, the reference and the receiving account.
 */
export function PublicPayPage({ token }: { token: string }) {
  const [intent, setIntent] = useState<PublicPayment | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [now, setNow] = useState(Date.now());

  const load = async () => {
    try {
      setIntent(await api.publicPayment(token));
      setError('');
    } catch (exception) {
      setError((exception as Error).message);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { void load(); }, [token]);
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);
  useEffect(() => {
    if (!intent || !['pending'].includes(intent.status)) return;
    const timer = setInterval(() => { if (document.visibilityState === 'visible') void load(); }, 5000);
    return () => clearInterval(timer);
  }, [intent?.status, token]);

  const confirm = async () => {
    setBusy(true);
    setError('');
    try {
      await api.confirmPublicPayment(token);
      setMessage(translate(getInitialLanguage(), 'pay.confirmed'));
      await load();
    } catch (exception) {
      setError((exception as Error).message);
    } finally {
      setBusy(false);
    }
  };

  const remaining = intent?.expires_at ? new Date(intent.expires_at).getTime() - now : null;
  const expired = intent?.status === 'expired' || (remaining !== null && remaining <= 0 && intent?.status === 'pending');

  const t = (key: string) => translate(getInitialLanguage(), key);
  return <main className="pay-page">
    <section className="pay-card">
      <header className="pay-brand">
        <span className="eyebrow">SEDERG_PAY</span>
        <h1>{t('pay.title')}</h1>
        <p>{intent?.remittance_reference ? <>{t('pay.operationRef')}: <strong>{intent.remittance_reference}</strong></> : t('pay.link')}</p>
      </header>
      {loading && <p className="muted">{t('pay.loading')}</p>}
      {!loading && error && !intent && <div className="alert" role="alert">{error}</div>}
      {intent && <>
        <div className={`payment-status-line payment-status-${expired ? 'expired' : intent.status}`}>
          <span className="payment-status-dot" /> {expired ? t('pay.expired') : statusLabel(intent.status)}
          {remaining !== null && intent.status === 'pending' && !expired && <small> · {t('pay.expiresIn')} {formatCountdown(remaining)}</small>}
        </div>
        <div className="pay-amount">
          <span>{t('pay.amount')}</span>
          <strong>{intent.amount ?? intent.expected_amount} {intent.currency_code}</strong>
        </div>
        <div className="payment-bank-details">
          <p><span>{t('pay.bank')}</span><strong>{intent.bank_name ?? '—'}</strong></p>
          <p><span>{t('pay.holder')}</span><strong>{intent.account_holder_name ?? 'SEDERG_PAY'}</strong></p>
          <p><span>{t('pay.account')}</span><strong>{intent.account_mask ?? '—'}</strong></p>
          <p><span>{t('pay.bic')}</span><strong>{intent.routing_mask ?? '—'}</strong></p>
          <p><span>{t('pay.requiredRef')}</span><strong>{intent.payment_reference}</strong></p>
          <p><span>{t('pay.method')}</span><strong>{intent.method_name ?? '—'}</strong></p>
        </div>
        {message && <p className="payment-success" role="status">{message}</p>}
        {error && <p className="field-error-message" role="alert">{error}</p>}
        {intent.can_confirm && !expired && intent.status === 'pending' && <button type="button" className="pay-confirm" onClick={() => void confirm()} disabled={busy}>{busy ? t('pay.confirming') : t('pay.confirm')}</button>}
        {expired && <div className="alert" role="alert">{t('pay.expiredHint')}</div>}
        <p className="sandbox-note">{t('pay.sandboxNote')}</p>
      </>}
    </section>
  </main>;
}
