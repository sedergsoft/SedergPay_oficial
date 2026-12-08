import { useEffect, useRef, useState, type KeyboardEvent as ReactKeyboardEvent, type ReactNode } from 'react';
import {
  AccountingAuditItem,
  AccountingMovement,
  AccountingOverview,
  AccountingTransfer,
  ComplianceQueueItem,
  LiquidityQueueItem,
  PendingDeliveryItem,
  UserRole,
  api,
} from './api';
import { Language, translate } from './i18n';
import { Icon } from './icons';
import { notify, notifyError, notifySuccess } from './toast';
import { Modal, RequiredMark } from './forms';

function Stat({ label, value }: { label: string; value: string }): JSX.Element {
  return <div className="stat"><span>{label}</span><strong>{value}</strong></div>;
}

function money(amount: string, currency: string): string {
  return `${amount} ${currency}`;
}

function statusLabel(label: string, status: string): string {
  const translated = label === `status.${status}` ? status : label;
  return translated.charAt(0).toUpperCase() + translated.slice(1);
}

type AccountingTabId = 'overview' | 'deposits' | 'movements' | 'compliance' | 'liquidity' | 'transfers' | 'deliveries' | 'audit';
const ACCOUNTING_TAB_ORDER: AccountingTabId[] = ['overview', 'deposits', 'movements', 'compliance', 'liquidity', 'transfers', 'deliveries', 'audit'];

function AccountingTabIcon({ id }: { id: AccountingTabId }) {
  const base = { viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round' as const, strokeLinejoin: 'round' as const, 'aria-hidden': true, focusable: false };
  if (id === 'overview') return <svg {...base}><rect x="3.2" y="3.2" width="7.4" height="7.4" rx="2.2" /><rect x="13.4" y="3.2" width="7.4" height="7.4" rx="2.2" /><rect x="3.2" y="13.4" width="7.4" height="7.4" rx="2.2" /><rect x="13.4" y="13.4" width="7.4" height="7.4" rx="2.2" /></svg>;
  if (id === 'deposits') return <svg {...base}><path d="M12 3v12m0 0-4-4m4 4 4-4M4 21h16" /></svg>;
  if (id === 'movements') return <svg {...base}><path d="M5.2 4.6h13.6v14.8H5.2z" /><path d="M8.6 9h6.8M8.6 12.4h6.8M8.6 15.8h4.1" /></svg>;
  if (id === 'compliance') return <svg {...base}><path d="M12 3.3l6.9 2.7v5.2c0 4.3-2.8 7.5-6.9 9.5-4.1-2-6.9-5.2-6.9-9.5V6z" /><path d="M9.2 12.1l2 2 3.7-3.9" /></svg>;
  if (id === 'liquidity') return <svg {...base}><path d="M12 3.5c3.7 4.1 5.5 7.1 5.5 9.7a5.5 5.5 0 0 1-11 0c0-2.6 1.8-5.6 5.5-9.7z" /><path d="M9.6 13.2a2.4 2.4 0 0 0 2.4 2.4" /></svg>;
  if (id === 'transfers') return <svg {...base}><path d="M7 7h11l-3-3m3 3-3 3M17 17H6l3 3m-3-3 3-3" /></svg>;
  if (id === 'deliveries') return <svg {...base}><path d="M3 7h11v8H3z" /><path d="M14 10h4l3 3v2h-7z" /><circle cx="7" cy="18" r="1.7" /><circle cx="17" cy="18" r="1.7" /></svg>;
  return <svg {...base}><path d="M3.4 17.4l5.3-5.3 3.4 3.4 8.5-8.5" /><path d="M15.6 7h5v5" /></svg>;
}

function PanelTabs<T extends string>({ active, onChange, items, label, idPrefix }: { active: T; onChange: (id: T) => void; items: Array<{ id: T; label: string; hint: string; count?: number; icon: ReactNode }>; label: string; idPrefix: string }) {
  const listRef = useRef<HTMLDivElement | null>(null);
  const buttonRefs = useRef<Record<string, HTMLButtonElement | null>>({});
  const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const focusTab = (id: string) => {
    const button = buttonRefs.current[id];
    if (!button) return;
    button.focus({ preventScroll: true });
    button.scrollIntoView({ block: 'nearest', inline: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
  };
  useEffect(() => {
    const button = buttonRefs.current[active];
    const list = listRef.current;
    if (!button || !list) return;
    const box = button.getBoundingClientRect();
    const listBox = list.getBoundingClientRect();
    if (box.left < listBox.left || box.right > listBox.right) {
      list.scrollTo({ left: button.offsetLeft - (list.clientWidth - button.offsetWidth) / 2, behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
    }
  }, [active]);
  const handleKeyDown = (event: ReactKeyboardEvent<HTMLDivElement>) => {
    const current = items.findIndex((item) => item.id === active);
    if (current < 0) return;
    let next = -1;
    if (event.key === 'ArrowRight') next = (current + 1) % items.length;
    else if (event.key === 'ArrowLeft') next = (current - 1 + items.length) % items.length;
    else if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = items.length - 1;
    if (next < 0) return;
    event.preventDefault();
    onChange(items[next].id);
    focusTab(items[next].id);
  };
  return <div className="admin-tabs-bar" id={`${idPrefix}-tabs-bar`}>
    <div className="admin-tabs" role="tablist" aria-label={label} aria-orientation="horizontal" ref={listRef} onKeyDown={handleKeyDown}>
      {items.map((item) => <button key={item.id} type="button" role="tab" id={`${idPrefix}-tab-${item.id}`} aria-controls={`${idPrefix}-panel-${item.id}`} aria-selected={active === item.id} tabIndex={active === item.id ? 0 : -1} title={item.hint} className="admin-tab" ref={(node) => { buttonRefs.current[item.id] = node; }} onClick={() => onChange(item.id)}>
        {item.icon}
        <span className="admin-tab-label">{item.label}</span>
        {typeof item.count === 'number' && item.count > 0 ? <span className="admin-tab-count" aria-hidden="true">{item.count > 99 ? '99+' : item.count}</span> : null}
      </button>)}
    </div>
    <span className="sr-only" role="status" aria-live="polite">{items.find((item) => item.id === active)?.label ?? label}</span>
  </div>;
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
  const [auditFilter, setAuditFilter] = useState<'all' | 'flagged' | 'unflagged' | 'notes'>('all');
  const [auditSearch, setAuditSearch] = useState('');
  const [auditModalId, setAuditModalId] = useState<string | null>(null);
  const [transfers, setTransfers] = useState<AccountingTransfer[]>([]);
  const [transferDrafts, setTransferDrafts] = useState<Record<string, { transfer_number: string; amount: string; transfer_date: string }>>({});
  const [complianceQueue, setComplianceQueue] = useState<ComplianceQueueItem[]>([]);
  const [liquidityQueue, setLiquidityQueue] = useState<LiquidityQueueItem[]>([]);
  const [pendingDeliveries, setPendingDeliveries] = useState<PendingDeliveryItem[]>([]);
  const [complianceDrafts, setComplianceDrafts] = useState<Record<string, { decision: 'approved' | 'rejected'; reason: string }>>({});
  const [liquidityDrafts, setLiquidityDrafts] = useState<Record<string, { decision: 'approved' | 'rejected'; reason: string }>>({});
  const [deliveryConfirmDrafts, setDeliveryConfirmDrafts] = useState<Record<string, { pickup_code: string; recipient_name: string; recipient_document_type: string; recipient_document_masked: string; receipt_reference: string; notes: string }>>({});
  const [activeTab, setActiveTab] = useState<AccountingTabId>(() => {
    try {
      const saved = sessionStorage.getItem('sederg_accounting_tab');
      if (saved && ACCOUNTING_TAB_ORDER.includes(saved as AccountingTabId)) return saved as AccountingTabId;
    } catch {}
    return 'overview';
  });
  useEffect(() => { try { sessionStorage.setItem('sederg_accounting_tab', activeTab); } catch {} }, [activeTab]);

  const load = async (): Promise<void> => {
    const [nextOverview, nextMovements, nextAudit, nextTransfers, nextCompliance, nextLiquidity, nextPendingDeliveries] = await Promise.all([
      api.accountingOverview(userId),
      api.accountingMovements(userId, {
        ...(eventType ? { event_type: eventType } : {}),
        ...(remittanceFilter.trim() ? { remittance: remittanceFilter.trim() } : {}),
        limit: 100,
      }),
      api.accountingAudit(userId),
      api.accountingTransfers(userId),
      api.accountingComplianceQueue(userId),
      api.accountingLiquidityQueue(userId),
      api.accountingPendingDeliveries(userId),
    ]);
    setOverview(nextOverview);
    setMovements(nextMovements.items);
    setAudit(nextAudit.items);
    setTransfers(nextTransfers.items);
    setComplianceQueue(nextCompliance.items);
    setLiquidityQueue(nextLiquidity.items);
    setPendingDeliveries(nextPendingDeliveries.items);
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

  const transferDraft = (item: AccountingTransfer) => transferDrafts[item.public_id] ?? {
    transfer_number: '',
    amount: item.expected_amount,
    transfer_date: new Date().toISOString().slice(0, 10),
  };

  const reportTransfer = (item: AccountingTransfer): void => {
    const draft = transferDraft(item);
    if (!draft.transfer_number.trim() || !draft.amount.trim() || !draft.transfer_date) {
      notifyError(t('accounting.transferRequired'));
      return;
    }
    void run(async () => {
      try {
        await api.reportTransferReceived(userId, item.public_id, {
          transfer_number: draft.transfer_number.trim(),
          amount: draft.amount.trim(),
          transfer_date: draft.transfer_date,
        });
        notifySuccess(t('accounting.transferReported'));
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const complianceDraft = (item: ComplianceQueueItem) => complianceDrafts[item.public_id] ?? { decision: 'approved' as const, reason: '' };

  const submitComplianceReview = (item: ComplianceQueueItem): void => {
    const draft = complianceDraft(item);
    const reason = draft.reason.trim();
    if (draft.decision === 'rejected' && !reason) {
      notifyError(t('accounting.rejectReasonRequired'));
      return;
    }
    void run(async () => {
      try {
        await api.accountingComplianceReview(userId, item.public_id, { decision: draft.decision, reason: reason || (draft.decision === 'approved' ? 'Aprobada en revisión de cumplimiento' : '') });
        notifySuccess(draft.decision === 'approved' ? t('accounting.approvedToast') : t('accounting.rejectedToast'));
        setComplianceDrafts((current) => {
          const next = { ...current };
          delete next[item.public_id];
          return next;
        });
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const liquidityDraft = (item: LiquidityQueueItem) => liquidityDrafts[item.public_id] ?? { decision: 'approved' as const, reason: '' };

  const submitLiquidityReview = (item: LiquidityQueueItem): void => {
    const draft = liquidityDraft(item);
    const reason = draft.reason.trim();
    if (draft.decision === 'rejected' && !reason) {
      notifyError(t('accounting.liquidityRejectReasonRequired'));
      return;
    }
    void run(async () => {
      try {
        await api.accountingLiquidityReview(userId, item.public_id, { decision: draft.decision, reason: reason || (draft.decision === 'approved' ? 'Aprobada por administración tras revisión de liquidez' : '') });
        notifySuccess(draft.decision === 'approved' ? t('accounting.liquidityApprovedToast') : t('accounting.liquidityRejectedToast'));
        setLiquidityDrafts((current) => {
          const next = { ...current };
          delete next[item.public_id];
          return next;
        });
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const executeDelivery = (item: PendingDeliveryItem): void => {
    void run(async () => {
      try {
        const payout = await api.payout(userId, item.public_id);
        if (item.payout_method_code === 'cash_pickup' || payout.delivery_confirmation_required) {
          notifySuccess(t('accounting.deliveryExecutedPickup'));
        } else {
          try {
            await api.completePayout(userId, payout.public_id);
            notifySuccess(t('accounting.deliveryExecuted'));
          } catch (issue) {
            const msg = (issue as Error).message || '';
            if (/simulated payouts are available only/i.test(msg)) {
              notify(t('accounting.deliveryCreatedPendingReal'), 'info');
            } else {
              throw issue;
            }
          }
        }
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
        await refresh().catch(() => undefined);
      }
    });
  };

  const deliveryDraft = (item: PendingDeliveryItem) => deliveryConfirmDrafts[item.public_id] ?? {
    pickup_code: '',
    recipient_name: `${item.beneficiary_first_name} ${item.beneficiary_last_name}`.trim(),
    recipient_document_type: 'passport',
    recipient_document_masked: '',
    receipt_reference: '',
    notes: '',
  };

  const confirmDelivery = (item: PendingDeliveryItem): void => {
    if (!item.payout_public_id) return;
    const draft = deliveryDraft(item);
    if (!draft.pickup_code.trim() || !draft.recipient_name.trim() || !draft.recipient_document_masked.trim()) {
      notifyError(t('accounting.deliveryRequired'));
      return;
    }
    void run(async () => {
      try {
        await api.confirmPayoutDelivery(userId, item.payout_public_id!, {
          pickup_code: draft.pickup_code.trim(),
          recipient_name: draft.recipient_name.trim(),
          recipient_document_type: draft.recipient_document_type,
          recipient_document_masked: draft.recipient_document_masked.trim(),
          receipt_reference: draft.receipt_reference.trim() || undefined,
          notes: draft.notes.trim() || undefined,
        });
        notifySuccess(t('accounting.deliveryConfirmed'));
        setDeliveryConfirmDrafts((current) => {
          const next = { ...current };
          delete next[item.public_id];
          return next;
        });
        await refresh();
      } catch (issue) {
        notifyError((issue as Error).message);
      }
    });
  };

  const balances = overview?.balances ?? {};
  const roleLabel = role === 'admin' ? t('role.admin') : t('role.remittance_manager');
  const flaggedCount = audit.filter((item) => Boolean(item.flagged_at)).length;
  const query = auditSearch.trim().toLowerCase();
  const visibleAudit = audit.filter((item) => {
    if (auditFilter === 'flagged' && !item.flagged_at) return false;
    if (auditFilter === 'unflagged' && item.flagged_at) return false;
    if (auditFilter === 'notes' && item.notes.length === 0) return false;
    if (query === '') return true;
    return [item.reference, item.public_id, item.direction, item.status]
      .some((value) => String(value ?? '').toLowerCase().includes(query));
  });
  const auditModalItem = auditModalId ? audit.find((item) => item.public_id === auditModalId) ?? null : null;

  const tabItems = [
    { id: 'overview' as const, label: t('accounting.tabOverview'), hint: t('accounting.tabOverviewHint'), icon: <AccountingTabIcon id="overview" /> },
    { id: 'deposits' as const, label: t('accounting.deposits'), hint: t('accounting.depositFunds'), icon: <AccountingTabIcon id="deposits" /> },
    { id: 'movements' as const, label: t('accounting.movements'), hint: t('accounting.ledger'), count: movements.length, icon: <AccountingTabIcon id="movements" /> },
    { id: 'compliance' as const, label: t('accounting.tabCompliance'), hint: t('accounting.tabComplianceHint'), count: complianceQueue.length, icon: <AccountingTabIcon id="compliance" /> },
    { id: 'liquidity' as const, label: t('accounting.tabLiquidity'), hint: t('accounting.tabLiquidityHint'), count: liquidityQueue.length, icon: <AccountingTabIcon id="liquidity" /> },
    { id: 'transfers' as const, label: t('accounting.transferQueue'), hint: t('accounting.transferEyebrow'), count: transfers.filter((i) => i.status === 'pending' || i.status === 'sender_reported').length, icon: <AccountingTabIcon id="transfers" /> },
    { id: 'deliveries' as const, label: t('accounting.tabDeliveries'), hint: t('accounting.tabDeliveriesHint'), count: pendingDeliveries.length, icon: <AccountingTabIcon id="deliveries" /> },
    { id: 'audit' as const, label: t('accounting.auditQueue'), hint: t('accounting.audit'), count: flaggedCount, icon: <AccountingTabIcon id="audit" /> },
  ];

  return <div className="accounting-panel">
    <PanelTabs active={activeTab} onChange={setActiveTab} items={tabItems} label={t('accounting.tabsLabel')} idPrefix="accounting" />
    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-overview" aria-labelledby="accounting-tab-overview" tabIndex={0} hidden={activeTab !== 'overview'}>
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
      </div>
      <div className="table-wrap">
        <table className="table-responsive">
          <thead><tr><th>{t('accounting.account')}</th><th>{t('accounting.currency')}</th><th>{t('accounting.balance')}</th></tr></thead>
          <tbody>
            {(overview?.accounts ?? []).map((account) => <tr key={account.code}>
              <td data-label={t('accounting.account')}><strong>{account.name}</strong><small>{account.code}</small></td>
              <td data-label={t('accounting.currency')}>{account.currency}</td>
              <td data-label={t('accounting.balance')}>{money(account.balance, account.currency)}</td>
            </tr>)}
            {(overview?.accounts.length ?? 0) === 0 ? <tr><td colSpan={3}><em>{t('common.loading')}</em></td></tr> : null}
          </tbody>
        </table>
      </div>
      <p className="muted">{t('accounting.clearingHelp')}</p>
    </section>
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-deposits" aria-labelledby="accounting-tab-deposits" tabIndex={0} hidden={activeTab !== 'deposits'}>
    <section className="card">
      <div className="section-heading"><div><div className="eyebrow">{t('accounting.deposits')}</div><h2>{t('accounting.depositFunds')}</h2></div></div>
      <p className="muted">{t('accounting.depositHelp')}</p>
      <form className="search-users deposit-form" noValidate onSubmit={(event) => { event.preventDefault(); submitDeposit(); }}>
        <select value={depositAccount} onChange={(event) => setDepositAccount(event.target.value)} aria-label={t('accounting.account')} aria-required="true">
          <option value="accounting-cash-rub">{t('accounting.cashRub')} (RUB)</option>
          <option value="accounting-cash-cup">{t('accounting.cashCup')} (CUP)</option>
          <option value="accounting-commission-rub">{t('accounting.commissionRub')} (RUB)</option>
          <option value="accounting-commission-cup">{t('accounting.commissionCup')} (CUP)</option>
        </select>
        <input type="number" min="0.01" step="0.01" value={depositAmount} onChange={(event) => setDepositAmount(event.target.value)} placeholder={t('accounting.depositAmount')} aria-label={t('accounting.depositAmount')} required aria-required="true" />
        <input value={depositDescription} onChange={(event) => setDepositDescription(event.target.value)} placeholder={t('accounting.depositDescription')} aria-label={t('accounting.depositDescription')} maxLength={255} />
        <button type="submit" disabled={!depositAmount.trim()}>{t('accounting.deposit')}</button>
      </form>
      <div className="table-wrap">
        <table className="table-responsive">
          <thead><tr><th>{t('accounting.date')}</th><th>{t('accounting.account')}</th><th>{t('admin.amount')}</th><th>{t('accounting.depositDescription')}</th></tr></thead>
          <tbody>
            {(overview?.deposits ?? []).map((deposit) => <tr key={deposit.public_id}>
              <td data-label={t('accounting.date')}>{new Date(deposit.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}<small>{deposit.actor_email}</small></td>
              <td data-label={t('accounting.account')}><strong>{deposit.account_name}</strong><small>{deposit.account_code}</small></td>
              <td data-label={t('admin.amount')}>{money(deposit.amount, deposit.currency_code)}</td>
              <td data-label={t('accounting.depositDescription')}>{deposit.description ?? '—'}</td>
            </tr>)}
            {(overview?.deposits.length ?? 0) === 0 ? <tr><td colSpan={4}><em>{t('accounting.noDeposits')}</em></td></tr> : null}
          </tbody>
        </table>
      </div>
    </section>
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-movements" aria-labelledby="accounting-tab-movements" tabIndex={0} hidden={activeTab !== 'movements'}>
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
        <table className="table-responsive">
          <thead><tr><th>{t('accounting.date')}</th><th>{t('accounting.entry')}</th><th>{t('admin.reference')}</th><th>{t('accounting.event')}</th><th>{t('admin.amount')}</th><th>{t('accounting.details')}</th></tr></thead>
          <tbody>
            {movements.map((movement) => <tr key={movement.id}>
              <td data-label={t('accounting.date')}>{new Date(movement.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</td>
              <td data-label={t('accounting.entry')}><strong>{movement.reference}</strong><small>{movement.reverses_reference ? `${t('accounting.reverses')} ${movement.reverses_reference}` : movement.description}</small></td>
              <td data-label={t('admin.reference')}>{movement.remittance_reference ?? '—'}<small>{movement.remittance_public_id ?? ''}</small></td>
              <td data-label={t('accounting.event')}><span className="badge">{t('accounting.event.' + movement.event_type)}</span></td>
              <td data-label={t('admin.amount')}>{movement.event_type === 'deposit'
                ? money(movement.deposit_amount ?? '0.00', movement.deposit_currency ?? '')
                : movement.event_type === 'payout_delivered'
                  ? money(movement.receive_amount ?? '0.00', movement.receive_currency ?? '')
                  : money(movement.total_debit_amount ?? '0.00', movement.send_currency ?? '')}
                <small>{movement.event_type === 'deposit'
                  ? movement.deposit_account_code
                  : `${t('accounting.rate')}: ${movement.exchange_rate}`}</small></td>
              <td data-label={t('accounting.details')}><details><summary>{t('accounting.entries')}</summary><ul className="accounting-entries">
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
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-compliance" aria-labelledby="accounting-tab-compliance" tabIndex={0} hidden={activeTab !== 'compliance'}>
    <section className="card">
      <div className="section-heading audit-heading">
        <div>
          <div className="eyebrow">{t('accounting.complianceEyebrow')}</div>
          <h2>{t('accounting.complianceTitle')}</h2>
          <p className="muted">{t('accounting.complianceHelp')}</p>
        </div>
        <div className="audit-counters">
          <span className="badge">{complianceQueue.length} {t('accounting.compliancePending')}</span>
        </div>
      </div>
      <div className="transfer-list">
        {complianceQueue.map((item) => {
          const draft = complianceDraft(item);
          return <article key={item.public_id} className="transfer-card">
            <div className="audit-card-top">
              <div className="audit-ident">
                <strong>{item.reference}</strong>
                <small>{item.public_id}</small>
              </div>
              <span className="badge">{statusLabel(t('status.' + item.status), item.status)}</span>
            </div>
            <div className="transfer-metrics">
              <span>{t('accounting.senderLabel')}: <strong>{item.sender_email ?? '—'}</strong></span>
              <span>{t('accounting.beneficiaryLabel')}: <strong>{item.beneficiary_first_name} {item.beneficiary_last_name}</strong></span>
              <span>{t('accounting.sendAmount')}: <strong>{money(item.send_amount, item.send_currency)}</strong></span>
              <span>{t('accounting.receiveAmount')}: <strong>{money(item.receive_amount, item.receive_currency)}</strong></span>
              <span>{t('accounting.colMethod')}: <strong>{statusLabel(t('payout.' + item.payout_method_code), item.payout_method_code)}</strong></span>
              <span>{t('accounting.date')}: <strong>{new Date(item.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</strong></span>
            </div>
            <form className="transfer-form" noValidate onSubmit={(event) => { event.preventDefault(); submitComplianceReview(item); }}>
              <label>
                <span>{t('accounting.decision')}<RequiredMark/></span>
                <select required aria-required="true" value={draft.decision} onChange={(event) => setComplianceDrafts((current) => ({ ...current, [item.public_id]: { ...draft, decision: event.target.value as 'approved' | 'rejected' } }))}>
                  <option value="approved">{t('accounting.approve')}</option>
                  <option value="rejected">{t('accounting.reject')}</option>
                </select>
              </label>
              <label>
                <span>{draft.decision === 'rejected' ? <>{t('accounting.rejectReason')}<RequiredMark/></> : t('accounting.reasonOptional')}</span>
                <input value={draft.reason} onChange={(event) => setComplianceDrafts((current) => ({ ...current, [item.public_id]: { ...draft, reason: event.target.value } }))} placeholder={draft.decision === 'rejected' ? t('accounting.rejectReasonPlaceholder') : t('accounting.approvalOptionalPlaceholder')} maxLength={500} required={draft.decision==='rejected'} aria-required={draft.decision==='rejected' || undefined} />
              </label>
              <button type="submit"><Icon name="check" className="action-button-icon" /> {t('accounting.confirmReview')}</button>
            </form>
          </article>;
        })}
        {complianceQueue.length === 0 ? <div className="audit-empty">{t('accounting.complianceEmpty')}</div> : null}
      </div>
    </section>
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-liquidity" aria-labelledby="accounting-tab-liquidity" tabIndex={0} hidden={activeTab !== 'liquidity'}>
    <section className="card">
      <div className="section-heading audit-heading">
        <div>
          <div className="eyebrow">{t('accounting.liquidityEyebrow')}</div>
          <h2>{t('accounting.liquidityTitle')}</h2>
          <p className="muted">{t('accounting.liquidityHelp')}</p>
        </div>
        <div className="audit-counters">
          <span className="badge">{liquidityQueue.length} {t('accounting.liquidityPending')}</span>
        </div>
      </div>
      <div className="transfer-list">
        {liquidityQueue.map((item) => {
          const draft = liquidityDraft(item);
          return <article key={item.public_id} className="transfer-card">
            <div className="audit-card-top">
              <div className="audit-ident">
                <strong>{item.reference}</strong>
                <small>{item.public_id}</small>
              </div>
              <span className="badge">{statusLabel(t('status.' + item.status), item.status)}</span>
            </div>
            <div className="transfer-metrics">
              <span>{t('accounting.senderLabel')}: <strong>{item.sender_email ?? '—'}</strong></span>
              <span>{t('accounting.beneficiaryLabel')}: <strong>{item.beneficiary_first_name} {item.beneficiary_last_name}</strong></span>
              <span>{t('accounting.liquidityAvailable')}: <strong>{money(item.available_balance, item.receive_currency)}</strong></span>
              <span>{t('accounting.liquidityRequired')}: <strong>{money(item.required_balance, item.receive_currency)}</strong></span>
              <span>{t('accounting.liquidityShortfall')}: <strong>{money(item.shortfall, item.receive_currency)}</strong></span>
              <span>{t('accounting.colMethod')}: <strong>{statusLabel(t('payout.' + item.payout_method_code), item.payout_method_code)}</strong></span>
              <span>{t('accounting.date')}: <strong>{new Date(item.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</strong></span>
            </div>
            <form className="transfer-form" noValidate onSubmit={(event) => { event.preventDefault(); submitLiquidityReview(item); }}>
              <label>
                <span>{t('accounting.decision')}<RequiredMark/></span>
                <select required aria-required="true" value={draft.decision} onChange={(event) => setLiquidityDrafts((current) => ({ ...current, [item.public_id]: { ...draft, decision: event.target.value as 'approved' | 'rejected' } }))}>
                  <option value="approved">{t('accounting.approve')}</option>
                  <option value="rejected">{t('accounting.reject')}</option>
                </select>
              </label>
              <label>
                <span>{draft.decision === 'rejected' ? <>{t('accounting.rejectReason')}<RequiredMark/></> : t('accounting.reasonOptional')}</span>
                <input value={draft.reason} onChange={(event) => setLiquidityDrafts((current) => ({ ...current, [item.public_id]: { ...draft, reason: event.target.value } }))} placeholder={draft.decision === 'rejected' ? t('accounting.rejectReasonPlaceholder') : t('accounting.approvalOptionalPlaceholder')} maxLength={500} required={draft.decision==='rejected'} aria-required={draft.decision==='rejected' || undefined} />
              </label>
              <button type="submit"><Icon name="check" className="action-button-icon" /> {t('accounting.confirmReview')}</button>
            </form>
          </article>;
        })}
        {liquidityQueue.length === 0 ? <div className="audit-empty">{t('accounting.liquidityEmpty')}</div> : null}
      </div>
    </section>
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-transfers" aria-labelledby="accounting-tab-transfers" tabIndex={0} hidden={activeTab !== 'transfers'}>
    <section className="card">
      <div className="section-heading audit-heading">
        <div>
          <div className="eyebrow">{t('accounting.transferEyebrow')}</div>
          <h2>{t('accounting.transferQueue')}</h2>
          <p className="muted">{t('accounting.transferHelp')}</p>
        </div>
        <div className="audit-counters">
          <span className="badge">{transfers.filter((item) => item.status === 'pending').length} {t('accounting.transferPending')}</span>
          <span className="badge audit-flagged-counter">{transfers.filter((item) => item.status === 'received').length} {t('accounting.transferReceivedCount')}</span>
        </div>
      </div>
      <div className="transfer-list">
        {transfers.map((item) => {
          const draft = transferDraft(item);
          const received = item.status === 'received';
          const senderReported = item.status === 'sender_reported';
          return <article key={item.public_id} className={`transfer-card ${received ? 'is-received' : ''}`}>
            <div className="audit-card-top">
              <div className="audit-ident">
                <strong>{item.remittance_reference}</strong>
                <small>{item.payment_reference}</small>
              </div>
              <span className={`badge ${received ? 'transfer-badge-received' : ''}`}>{received ? t('accounting.transferReceived') : statusLabel(t('status.' + item.status), item.status)}</span>
            </div>
            <div className="transfer-metrics">
              <span>{t('accounting.transferExpected')}: <strong>{money(item.expected_amount, item.currency_code)}</strong></span>
              <span>{t('accounting.sender')}: <strong>{item.sender_email ?? '—'}</strong></span>
              <span>{t('accounting.date')}: <strong>{new Date(item.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</strong></span>
            </div>
            {item.sender_transfer_reference && <div className="transfer-report">
              <span>{t('accounting.senderReport')} <strong>{item.sender_transfer_reference}</strong></span>
              <span>{t('admin.amount')}: <strong>{item.sender_reported_amount ? money(item.sender_reported_amount, item.currency_code) : '—'}</strong></span>
              <span>{t('accounting.transferDate')}: <strong>{item.sender_reported_transfer_date ?? '—'}</strong></span>
              {item.sender_reported_at ? <span>{t('accounting.reportedAt')} <strong>{new Date(item.sender_reported_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</strong></span> : null}
            </div>}
            {received ? <div className="transfer-report">
              <span>{t('accounting.managerConfirmation')} <strong>{item.transfer_reference ?? '—'}</strong></span>
              <span>{t('admin.amount')}: <strong>{item.reported_amount ? money(item.reported_amount, item.currency_code) : '—'}</strong></span>
              <span>{t('accounting.transferDate')}: <strong>{item.reported_transfer_date ?? '—'}</strong></span>
              {item.reported_at ? <span>{t('accounting.transferReportedAt')}: <strong>{new Date(item.reported_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</strong></span> : null}
            </div> : senderReported ? <form className="transfer-form" noValidate onSubmit={(event) => { event.preventDefault(); reportTransfer(item); }}>
              <p className="muted">{t('accounting.transferInstructions')}</p>
              <label>
                <span>{t('accounting.transferNumber')}<RequiredMark/></span>
                <input value={draft.transfer_number} onChange={(event) => setTransferDrafts((current) => ({ ...current, [item.public_id]: { ...draft, transfer_number: event.target.value } }))} placeholder={t('accounting.transferNumberPlaceholder')} required aria-required="true" />
              </label>
              <label>
                <span>{t('admin.amount')} ({item.currency_code})<RequiredMark/></span>
                <input value={draft.amount} onChange={(event) => setTransferDrafts((current) => ({ ...current, [item.public_id]: { ...draft, amount: event.target.value } }))} inputMode="decimal" required aria-required="true" />
              </label>
              <label>
                <span>{t('accounting.transferDate')}<RequiredMark/></span>
                <input type="date" value={draft.transfer_date} onChange={(event) => setTransferDrafts((current) => ({ ...current, [item.public_id]: { ...draft, transfer_date: event.target.value } }))} required aria-required="true" />
              </label>
              <button type="submit"><Icon name="check" className="action-button-icon" /> {t('accounting.confirmReceipt')}</button>
            </form> : <p className="muted">{t('accounting.awaitingSenderReport')}</p>}
          </article>;
        })}
        {transfers.length === 0 ? <div className="audit-empty">{t('accounting.transferEmpty')}</div> : null}
      </div>
    </section>
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-deliveries" aria-labelledby="accounting-tab-deliveries" tabIndex={0} hidden={activeTab !== 'deliveries'}>
    <section className="card">
      <div className="section-heading audit-heading">
        <div>
          <div className="eyebrow">{t('accounting.opsEyebrow')}</div>
          <h2>{t('accounting.deliveriesTitle')}</h2>
          <p className="muted">{t('accounting.deliveriesHelp')}</p>
        </div>
        <div className="audit-counters">
          <span className="badge">{pendingDeliveries.length} {t('accounting.compliancePending')}</span>
        </div>
      </div>
      <div className="table-wrap">
        <table className="table-responsive">
          <thead><tr><th>{t('admin.reference')}</th><th>{t('accounting.colSenderBeneficiary')}</th><th>{t('admin.amount')}</th><th>{t('accounting.colMethod')}</th><th>{t('accounting.colDeliveryStatus')}</th><th>{t('admin.date')}</th><th>{t('admin.actions')}</th></tr></thead>
          <tbody>
            {pendingDeliveries.map((item) => {
              const hasPayout = Boolean(item.payout_public_id);
              const delivered = Boolean(item.payout_delivery_confirmed_at);
              const deliveryStatus = delivered ? t('accounting.delivered') : hasPayout ? t('accounting.deliveryStarted') : t('accounting.pendingExecution');
              const draft = deliveryDraft(item);
              return <tr key={item.public_id}>
                <td data-label={t('admin.reference')}><strong>{item.reference}</strong><small>{item.direction}</small></td>
                <td data-label={t('accounting.colSenderBeneficiary')}>{item.sender_email ?? '—'}<small>{item.beneficiary_first_name} {item.beneficiary_last_name}</small></td>
                <td data-label={t('admin.amount')}>{money(item.send_amount, item.send_currency)}<small>→ {money(item.receive_amount, item.receive_currency)}</small></td>
                <td data-label={t('accounting.colMethod')}><span className="badge">{statusLabel(t('payout.' + item.payout_method_code), item.payout_method_code)}</span></td>
                <td data-label={t('accounting.colDeliveryStatus')}><span className={`badge ${hasPayout ? 'transfer-badge-received' : ''}`}>{deliveryStatus}</span></td>
                <td data-label={t('admin.date')}>{new Date(item.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</td>
                <td data-label={t('admin.actions')}>
                  {role === 'admin' && !hasPayout ? <button type="button" className="secondary compact-button" onClick={() => executeDelivery(item)}><Icon name="check" /> {t('accounting.executeDelivery')}</button>
                  : hasPayout && !delivered ? <details className="audit-inline-details"><summary className="secondary compact-button" style={{ display: 'inline-flex', cursor: 'pointer' }}>{t('accounting.confirmDelivery')}</summary>
                    <form className="audit-actions" style={{ marginTop: 8, minWidth: 280 }} noValidate onSubmit={(e) => { e.preventDefault(); confirmDelivery(item); }}>
                      <div className="audit-field"><label>{t('accounting.pickupCode')}<RequiredMark/><input value={draft.pickup_code} required aria-required="true" onChange={(e) => setDeliveryConfirmDrafts((c) => ({ ...c, [item.public_id]: { ...draft, pickup_code: e.target.value } }))} placeholder={t('accounting.pickupCodePlaceholder')} /></label></div>
                      <div className="audit-field"><label>{t('accounting.recipientName')}<RequiredMark/><input value={draft.recipient_name} required aria-required="true" onChange={(e) => setDeliveryConfirmDrafts((c) => ({ ...c, [item.public_id]: { ...draft, recipient_name: e.target.value } }))} /></label></div>
                      <div className="audit-field"><label>{t('accounting.docType')}<RequiredMark/><select value={draft.recipient_document_type} required aria-required="true" onChange={(e) => setDeliveryConfirmDrafts((c) => ({ ...c, [item.public_id]: { ...draft, recipient_document_type: e.target.value } }))}><option value="passport">{t('accounting.docPassport')}</option><option value="national_id">{t('accounting.docNationalId')}</option><option value="driver_license">{t('accounting.docLicense')}</option><option value="other">{t('accounting.docOther')}</option></select></label></div>
                      <div className="audit-field"><label>{t('accounting.docMasked')}<RequiredMark/><input value={draft.recipient_document_masked} required aria-required="true" onChange={(e) => setDeliveryConfirmDrafts((c) => ({ ...c, [item.public_id]: { ...draft, recipient_document_masked: e.target.value } }))} placeholder={t('accounting.docMaskedPlaceholder')} /></label></div>
                      <div className="audit-field"><label>{t('accounting.receiptRef')}<input value={draft.receipt_reference} onChange={(e) => setDeliveryConfirmDrafts((c) => ({ ...c, [item.public_id]: { ...draft, receipt_reference: e.target.value } }))} placeholder={t('accounting.optionalPlaceholder')} /></label></div>
                      <div className="audit-field"><label>{t('accounting.notes')}<textarea rows={2} value={draft.notes} maxLength={500} onChange={(e) => setDeliveryConfirmDrafts((c) => ({ ...c, [item.public_id]: { ...draft, notes: e.target.value } }))} placeholder={t('accounting.optionalPlaceholder')} /></label></div>
                      <div className="audit-field-actions"><button type="submit"><Icon name="check" className="action-button-icon" /> {t('accounting.confirmDelivery')}</button></div>
                    </form>
                  </details>
                  : <span className="muted">{!hasPayout ? t('accounting.adminOnly') : t('accounting.delivered')}</span>}
                </td>
              </tr>;
            })}
            {pendingDeliveries.length === 0 ? <tr><td colSpan={7}><div className="audit-empty">{t('accounting.noPendingDeliveries')}</div></td></tr> : null}
          </tbody>
        </table>
      </div>
    </section>
    </div>

    <div className="admin-tab-panel" role="tabpanel" id="accounting-panel-audit" aria-labelledby="accounting-tab-audit" tabIndex={0} hidden={activeTab !== 'audit'}>
    <section className="card">
      <div className="section-heading audit-heading">
        <div>
          <div className="eyebrow">{t('accounting.audit')}</div>
          <h2>{t('accounting.auditQueue')}</h2>
          <p className="muted">{t('accounting.auditHelp')}</p>
        </div>
        <div className="audit-counters">
          <span className="badge">{audit.length} {t('accounting.queueTotal')}</span>
          <span className="badge audit-flagged-counter">{flaggedCount} {t('accounting.queueFlagged')}</span>
        </div>
      </div>

      <div className="audit-toolbar">
        <div className="audit-tabs" role="group" aria-label={t('accounting.review')}>
          <button type="button" className={`audit-tab ${auditFilter === 'all' ? 'active' : ''}`} onClick={() => setAuditFilter('all')}>{t('accounting.filterAll')}</button>
          <button type="button" className={`audit-tab ${auditFilter === 'flagged' ? 'active' : ''}`} onClick={() => setAuditFilter('flagged')}>{t('accounting.filterFlagged')}</button>
          <button type="button" className={`audit-tab ${auditFilter === 'unflagged' ? 'active' : ''}`} onClick={() => setAuditFilter('unflagged')}>{t('accounting.filterUnflagged')}</button>
          <button type="button" className={`audit-tab ${auditFilter === 'notes' ? 'active' : ''}`} onClick={() => setAuditFilter('notes')}>{t('accounting.filterNotes')}</button>
        </div>
        <input value={auditSearch} onChange={(event) => setAuditSearch(event.target.value)} placeholder={t('accounting.searchQueue')} aria-label={t('accounting.searchQueue')} />
      </div>

      <div className="table-wrap">
        <table className="audit-ops-table table-responsive">
          <thead><tr><th>{t('admin.reference')}</th><th>{t('accounting.routeAmounts')}</th><th>{t('admin.status')}</th><th>{t('accounting.review')}</th><th>{t('accounting.date')}</th><th>{t('admin.actions')}</th></tr></thead>
          <tbody>
            {visibleAudit.map((item) => <tr key={item.public_id} className={item.flagged_at ? 'audit-row-flagged' : ''}>
              <td data-label={t('admin.reference')}><strong>{item.reference}</strong><small>{item.direction}</small></td>
              <td data-label={t('accounting.routeAmounts')}>{money(item.send_amount, item.send_currency)}<small>→ {money(item.receive_amount, item.receive_currency)} · {t('accounting.rate')}: {item.exchange_rate}</small></td>
              <td data-label={t('admin.status')}><span className="badge">{statusLabel(t(`status.${item.status}`), item.status)}</span><small>{t('accounting.commission')}: {money(item.fee_amount, item.fee_currency)}</small></td>
              <td data-label={t('accounting.review')}>{item.flagged_at ? <><span className="badge audit-flagged-counter">{t('accounting.flagged')}</span><small>{item.flag_reason}</small></> : <span className="muted">{t('accounting.notFlagged')}</span>}{item.notes.length > 0 ? <small>{item.notes.length} {t('accounting.notesCount')}</small> : null}</td>
              <td data-label={t('accounting.date')}>{new Date(item.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</td>
              <td data-label={t('admin.actions')}>
                <button type="button" className="manage-button" onClick={() => setAuditModalId(item.public_id)} aria-haspopup="dialog">
                  <Icon name="settings" className="manage-button-icon" />
                  <span>{t('accounting.manage')}</span>
                </button>
              </td>
            </tr>)}
            {visibleAudit.length === 0 ? <tr><td colSpan={6}><div className="audit-empty">{audit.length === 0 ? t('accounting.noAuditItems') : t('accounting.noQueueResults')}</div></td></tr> : null}
          </tbody>
        </table>
      </div>
    </section>
    </div>

    {auditModalItem ? <Modal open onClose={() => setAuditModalId(null)} labelledBy="audit-manage-title" className="audit-manage-modal">
      <div className="section-heading details-modal-heading audit-manage-head">
        <div>
          <span className="eyebrow">{t('accounting.audit')}</span>
          <h2 id="audit-manage-title">{t('accounting.manageTitle')}</h2>
        </div>
        <button type="button" className="secondary compact-button audit-manage-close" onClick={() => setAuditModalId(null)} aria-label={t('common.close')}>
          <Icon name="close" className="action-button-icon" />
          <span>{t('common.close')}</span>
        </button>
      </div>

      <div className="audit-manage-body">
        <p className="muted audit-manage-hint">{t('accounting.manageHint')}</p>

        <div className="audit-manage-summary">
          <div className="audit-card-top">
            <div className="audit-ident">
              <strong>{auditModalItem.reference}</strong>
              <small>{auditModalItem.public_id}</small>
            </div>
            <div className="audit-manage-badges">
              <span className="badge">{statusLabel(t(`status.${auditModalItem.status}`), auditModalItem.status)}</span>
              <span className={`badge ${auditModalItem.flagged_at ? 'audit-flagged-counter' : ''}`}>{auditModalItem.flagged_at ? t('accounting.flagged') : t('accounting.notFlagged')}</span>
            </div>
          </div>
          <div className="audit-manage-stats">
            <div className="audit-manage-stat">
              <span>{t('accounting.routeAmounts')}</span>
              <strong>{money(auditModalItem.send_amount, auditModalItem.send_currency)} → {money(auditModalItem.receive_amount, auditModalItem.receive_currency)}</strong>
              <small>{t('accounting.rate')}: {auditModalItem.exchange_rate}</small>
            </div>
            <div className="audit-manage-stat">
              <span>{t('accounting.commission')}</span>
              <strong>{money(auditModalItem.fee_amount, auditModalItem.fee_currency)}</strong>
              <small>{new Date(auditModalItem.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</small>
            </div>
          </div>
          {auditModalItem.flagged_at ? <div className="audit-manage-flag-note">
            <Icon name="shield" />
            <div><strong>{auditModalItem.flag_reason}</strong><small>{t('accounting.flagged')}</small></div>
          </div> : null}
        </div>

        <section className="audit-manage-section">
          <div className="audit-manage-section-head">
            <span className="pf-card-icon"><Icon name="shield" /></span>
            <div><strong>{t('accounting.review')}</strong><small>{t('accounting.flagReasonPlaceholder')}</small></div>
          </div>
          <div className="audit-field">
            <label htmlFor={`flag-${auditModalItem.public_id}`}>{t('accounting.flagReasonPlaceholder')}</label>
            <div className="quick-actions">
              <input id={`flag-${auditModalItem.public_id}`} value={flagReasons[auditModalItem.public_id] ?? ''} onChange={(event) => setFlagReasons((current) => ({ ...current, [auditModalItem.public_id]: event.target.value }))} placeholder={t('accounting.flagReasonPlaceholder')} />
              <button type="button" className={auditModalItem.flagged_at ? 'secondary' : ''} onClick={() => toggleFlag(auditModalItem)}>{auditModalItem.flagged_at ? t('accounting.unflag') : t('accounting.flag')}</button>
            </div>
          </div>
        </section>

        <section className="audit-manage-section">
          <div className="audit-manage-section-head">
            <span className="pf-card-icon"><Icon name="receipt" /></span>
            <div><strong>{t('accounting.notes')}</strong><small>{auditModalItem.notes.length} {t('accounting.notesCount')}</small></div>
          </div>
          {auditModalItem.notes.length > 0 ? <div className="audit-notes-list">{auditModalItem.notes.map((note) => <div key={note.id} className="audit-note">
            <header><span>{note.author}</span><time>{new Date(note.created_at).toLocaleString(language === 'ru' ? 'ru-RU' : 'es-ES')}</time></header>
            <p>{note.note}</p>
          </div>)}</div> : <div className="audit-empty audit-manage-empty">{t('accounting.noNotes')}</div>}
          <div className="audit-field">
            <label htmlFor={`note-${auditModalItem.public_id}`}>{t('accounting.notePlaceholder')}<RequiredMark /></label>
            <textarea id={`note-${auditModalItem.public_id}`} rows={3} value={noteDrafts[auditModalItem.public_id] ?? ''} onChange={(event) => setNoteDrafts((current) => ({ ...current, [auditModalItem.public_id]: event.target.value }))} placeholder={t('accounting.notePlaceholder')} required aria-required="true" />
            <div className="audit-field-actions">
              <button type="button" onClick={() => addNote(auditModalItem.public_id)} disabled={!(noteDrafts[auditModalItem.public_id] ?? '').trim()}><Icon name="check" className="action-button-icon" /> {t('accounting.addNote')}</button>
            </div>
          </div>
        </section>
      </div>
    </Modal> : null}
  </div>;
}
