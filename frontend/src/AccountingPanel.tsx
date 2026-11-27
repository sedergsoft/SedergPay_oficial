import { useEffect, useState } from 'react';
import {
  AccountingAuditItem,
  AccountingMovement,
  AccountingOverview,
  UserRole,
  api,
} from './api';
import { Language, translate } from './i18n';
import { Icon } from './icons';
import { notifyError, notifySuccess } from './toast';

function Stat({ label, value }: { label: string; value: string }): JSX.Element {
  return <div className="stat"><span>{label}</span><strong>{value}</strong></div>;
}

function money(amount: string, currency: string): string {
  return `${amount} ${currency}`;
}

export function AccountingPanel({
  userId,
  role,
  language,
  run,
}: {
  userId: string;
  role: UserRole;
  language: Language;
  run: (action: () => Promise<void>) => Promise<void>;
}): JSX.Element {
  const t = (key: string) => translate(language, key);
  const [overview, setOverview] = useState<AccountingOverview | null>(null);
  const [movements, setMovements] = useState<AccountingMovement[]>([]);
  const [audit, setAudit] = useState<AccountingAuditItem[]>([]);
  const [eventType, setEventType] = useState('');
  const [remittanceFilter, setRemittanceFilter] = useState('');
  const [depositAccount, setDepositAccount] = useState('accounting-cash-rub');
  const [depositAmount, setDepositAmount] = useState('');
  const [depositDescription, setDepositDescription] = useState('');
  const [error, setError] = useState('');
  const [noteDrafts, setNoteDrafts] = useState<Record<string, string>>({});
  const [flagReasons, setFlagReasons] = useState<Record<string, string>>({});

  const load = async (): Promise<void> => {
    const [nextOverview, nextMovements, nextAudit] = await Promise.all([
      api.accountingOverview(userId),
      api.accountingMovements(userId, {
        ...(eventType ? { event_type: eventType } : {}),
        ...(remittanceFilter.trim() ? { remittance: remittanceFilter.trim() } : {}),
        limit: 100,
      }),
      api.accountingAudit(userId),
    ]);
    setOverview(nextOverview);
    setMovements(nextMovements.items);
    setAudit(nextAudit.items);
  };

  useEffect(() => {
    load().catch((issue: Error) => setError(issue.message));
  }, [userId, eventType]);

  const refresh = async (): Promise<void> => {
    try {
      await load();
      setError('');
    } catch (issue) {
      setError((issue as Error).message);
    }
  };

  const addNote = (publicId: string): void => {
    const note = (noteDrafts[publicId] ?? '').trim();
    if (!note) return;
    void run(async () => {
      try {
        await api.accountingAddNote(userId, publicId, note);
        setNoteDrafts((current) => ({ ...current, [publicId]: '' }));
        notifySuccess(t('accounting.noteSaved'));
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const submitDeposit = (): void => {
    const amount = depositAmount.trim();
    if (!amount) return;
    void run(async () => {
      try {
        await api.accountingDeposit(userId, {
          account_code: depositAccount,
          amount,
          ...(depositDescription.trim() ? { description: depositDescription.trim() } : {}),
        });
        setDepositAmount('');
        setDepositDescription('');
        notifySuccess(t('accounting.depositSaved'));
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const toggleFlag = (item: AccountingAuditItem): void => {
    void run(async () => {
      try {
        if (item.flagged_at) {
          await api.accountingUnflag(userId, item.public_id);
          notifySuccess(t('accounting.flagRemoved'));
        } else {
          const reason = (flagReasons[item.public_id] ?? '').trim() || t('accounting.defaultFlagReason');
          await api.accountingFlag(userId, item.public_id, reason);
          notifySuccess(t('accounting.flagSaved'));
        }
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const balances = overview?.balances ?? {};
  const roleLabel = role === 'admin' ? t('role.admin') : t('role.remittance_manager');

  return <div className="accounting-panel">
    <section className="card">
      <div className="section-heading">
        <div><div className="eyebrow">{t('accounting.eyebrow')}</div><h2>{t('accounting.title')}</h2></div>
        <span className="badge">{roleLabel}</span>
      </div>
      <p className="muted">{t('accounting.description')}</p>
      {error ? <div className="notice-box error">{error}</div> : null}
      <div className="stats">
        <Stat label={t('accounting.cashRub')} value={money(balances.cash_rub ?? '0.00', 'RUB')} />
        <Stat label={t('accounting.cashCup')} value={money(balances.cash_cup ?? '0.00', 'CUP')} />
        <Stat label={t('accounting.commissionRub')} value={money(balances.commission_rub ?? '0.00', 'RUB')} />
        <Stat label={t('accounting.commissionCup')} value={money(balances.commission_cup ?? '0.00', 'CUP')} />
      </div>
      <h3 className="subheading">{t('accounting.totalBalances')}</h3>
      <div className="stats totals-row">
        <Stat label={t('accounting.totalRub')} value={money(overview?.totals?.RUB?.total ?? '0.00', 'RUB')} />
        <Stat label={t('accounting.totalCup')} value={money(overview?.totals?.CUP?.total ?? '0.00', 'CUP')} />
        <Stat
          label={t('accounting.totalGeneral')}
          value={overview?.consolidated?.total_rub !== null && overview?.consolidated?.total_rub !== undefined
            ? money(overview.consolidated.total_rub, 'RUB')
            : t('accounting.rateUnavailable')}
        />
      </div>
      <div className="table-wrap">
        <table>
          <thead><tr><th>{t('accounting.account')}</th><th>{t('accounting.currency')}</th><th>{t('accounting.balance')}</th></tr></thead>
          <tbody>
            {(overview?.accounts ?? []).map((account) => <tr key={account.code}>
              <td><strong>{account.name}</strong><small>{account.code}</small></td>
              <td>{account.currency}</td>
              <td>{money(account.balance, account.currency)}</td>
            </tr>)}
            {(overview?.accounts.length ?? 0) === 0 ? <tr><td colSpan={3}><em>{t('common.loading')}</em></td></tr> : null}
          </tbody>
        </table>
      </div>
      <p className="muted">{t('accounting.clearingHelp')}</p>
    </section>

    <section className="card">
      <div className="section-heading"><div><div className="eyebrow">{t('accounting.deposits')}</div><h2>{t('accounting.depositFunds')}</h2></div></div>
      <p className="muted">{t('accounting.depositHelp')}</p>
      <div className="search-users deposit-form">
        <select value={depositAccount} onChange={(event) => setDepositAccount(event.target.value)} aria-label={t('accounting.account')}>
          <option value="accounting-cash-rub">{t('accounting.cashRub')} (RUB)</option>
          <option value="accounting-cash-cup">{t('accounting.cashCup')} (CUP)</option>
          <option value="accounting-commission-rub">{t('accounting.commissionRub')} (RUB)</option>
          <option value="accounting-commission-cup">{t('accounting.commissionCup')} (CUP)</option>
        </select>
        <input type="number" min="0.01" step="0.01" value={depositAmount} onChange={(event) => setDepositAmount(event.target.value)} placeholder={t('accounting.depositAmount')} aria-label={t('accounting.depositAmount')} />
        <input value={depositDescription} onChange={(event) => setDepositDescription(event.target.value)} placeholder={t('accounting.depositDescription')} aria-label={t('accounting.depositDescription')} />
        <button type="button" onClick={submitDeposit} disabled={!depositAmount.trim()}>{t('accounting.deposit')}</button>
      </div>
      <div className="table-wrap">
        <table>
          <thead><tr><th>{t('accounting.date')}</th><th>{t('accounting.account')}</th><th>{t('admin.amount')}</th><th>{t('accounting.depositDescription')}</th></tr></thead>
          <tbody>
            {(overview?.deposits ?? []).map((deposit) => <tr key={deposit.public_id}>
              <td>{new Date(deposit.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}<small>{deposit.actor_email}</small></td>
              <td><strong>{deposit.account_name}</strong><small>{deposit.account_code}</small></td>
              <td>{money(deposit.amount, deposit.currency_code)}</td>
              <td>{deposit.description ?? '—'}</td>
            </tr>)}
            {(overview?.deposits.length ?? 0) === 0 ? <tr><td colSpan={4}><em>{t('accounting.noDeposits')}</em></td></tr> : null}
          </tbody>
        </table>
      </div>
    </section>

    <section className="card">
      <div className="section-heading"><div><div className="eyebrow">{t('accounting.ledger')}</div><h2>{t('accounting.movements')}</h2></div><span className="badge">{movements.length}</span></div>
      <div className="search-users">
        <select value={eventType} onChange={(event) => setEventType(event.target.value)} aria-label={t('accounting.event')}>
          <option value="">{t('accounting.allEvents')}</option>
          <option value="funds_received">{t('accounting.event.funds_received')}</option>
          <option value="payout_delivered">{t('accounting.event.payout_delivered')}</option>
          <option value="reversal">{t('accounting.event.reversal')}</option>
          <option value="deposit">{t('accounting.event.deposit')}</option>
        </select>
        <input value={remittanceFilter} onChange={(event) => setRemittanceFilter(event.target.value)} placeholder={t('accounting.searchRemittance')} aria-label={t('accounting.searchRemittance')} />
        <button type="button" onClick={() => void refresh()}>{t('common.search')}</button>
      </div>
      <div className="table-wrap">
        <table>
          <thead><tr><th>{t('accounting.date')}</th><th>{t('accounting.entry')}</th><th>{t('admin.reference')}</th><th>{t('accounting.event')}</th><th>{t('admin.amount')}</th><th>{t('accounting.details')}</th></tr></thead>
          <tbody>
            {movements.map((movement) => <tr key={movement.id}>
              <td>{new Date(movement.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</td>
              <td><strong>{movement.reference}</strong><small>{movement.reverses_reference ? `${t('accounting.reverses')} ${movement.reverses_reference}` : movement.description}</small></td>
              <td>{movement.remittance_reference ?? '—'}<small>{movement.remittance_public_id ?? ''}</small></td>
              <td><span className="badge">{t('accounting.event.' + movement.event_type)}</span></td>
              <td>{movement.event_type === 'deposit'
                ? money(movement.deposit_amount ?? '0.00', movement.deposit_currency ?? '')
                : movement.event_type === 'payout_delivered'
                  ? money(movement.receive_amount ?? '0.00', movement.receive_currency ?? '')
                  : money(movement.total_debit_amount ?? '0.00', movement.send_currency ?? '')}
                <small>{movement.event_type === 'deposit'
                  ? movement.deposit_account_code
                  : `${t('accounting.rate')}: ${movement.exchange_rate}`}</small></td>
              <td><details><summary>{t('accounting.entries')}</summary><ul className="accounting-entries">
                {movement.entries.map((entry, index) => <li key={`${entry.account_code}-${index}`}>
                  <span className={`badge ${entry.direction}`}>{entry.direction === 'debit' ? t('accounting.debit') : t('accounting.credit')}</span>
                  {' '}{entry.account_code} · {money(entry.amount, entry.currency)}
                </li>)}
              </ul></details></td>
            </tr>)}
            {movements.length === 0 ? <tr><td colSpan={6}><em>{t('accounting.noMovements')}</em></td></tr> : null}
          </tbody>
        </table>
      </div>
    </section>

    <section className="card">
      <div className="section-heading"><div><div className="eyebrow">{t('accounting.audit')}</div><h2>{t('accounting.auditQueue')}</h2></div><span className="badge">{audit.length}</span></div>
      <p className="muted">{t('accounting.auditHelp')}</p>
      <div className="table-wrap">
        <table>
          <thead><tr><th>{t('admin.reference')}</th><th>{t('admin.status')}</th><th>{t('admin.amount')}</th><th>{t('accounting.review')}</th><th>{t('accounting.actions')}</th></tr></thead>
          <tbody>
            {audit.map((item) => <tr key={item.public_id}>
              <td><strong>{item.reference}</strong><small>{item.public_id}</small></td>
              <td><span className="badge">{t('status.' + item.status) === 'status.' + item.status ? item.status : t('status.' + item.status)}</span><small>{money(item.send_amount, item.send_currency)} → {money(item.receive_amount, item.receive_currency)}</small></td>
              <td>{t('accounting.rate')}: {item.exchange_rate}<small>{t('accounting.commission')}: {money(item.fee_amount, item.fee_currency)}</small></td>
              <td>
                {item.flagged_at ? <span className="badge">{t('accounting.flagged')} · {item.flag_reason}</span> : <span className="muted">{t('accounting.notFlagged')}</span>}
                {item.notes.length > 0 ? <ul className="accounting-notes">{item.notes.map((note) => <li key={note.id}><small>{note.author} · {new Date(note.created_at).toLocaleString()}</small><br />{note.note}</li>)}</ul> : null}
              </td>
              <td>
                <div className="quick-actions">
                  <input value={flagReasons[item.public_id] ?? ''} onChange={(event) => setFlagReasons((current) => ({ ...current, [item.public_id]: event.target.value }))} placeholder={t('accounting.flagReasonPlaceholder')} aria-label={t('accounting.flagReasonPlaceholder')} />
                  <button type="button" className={item.flagged_at ? 'secondary' : ''} onClick={() => toggleFlag(item)}>{item.flagged_at ? t('accounting.unflag') : t('accounting.flag')}</button>
                </div>
                <div className="quick-actions">
                  <input value={noteDrafts[item.public_id] ?? ''} onChange={(event) => setNoteDrafts((current) => ({ ...current, [item.public_id]: event.target.value }))} placeholder={t('accounting.notePlaceholder')} aria-label={t('accounting.notePlaceholder')} />
                  <button type="button" onClick={() => addNote(item.public_id)} disabled={!(noteDrafts[item.public_id] ?? '').trim()}><Icon name="check" className="action-button-icon" /> {t('accounting.addNote')}</button>
                </div>
              </td>
            </tr>)}
            {audit.length === 0 ? <tr><td colSpan={5}><em>{t('accounting.noAuditItems')}</em></td></tr> : null}
          </tbody>
        </table>
      </div>
    </section>
  </div>;
}
