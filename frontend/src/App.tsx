import { ChangeEvent, FormEvent, KeyboardEvent as ReactKeyboardEvent, ReactNode, Suspense, createContext, useContext, useEffect, useId, lazy, useRef, useState } from 'react';
import QRCode from 'qrcode';
import { api, AdminDashboard, AdminOperation, AdminRate, AdminSummary, AdminUser, AppNotification, ApiError, Beneficiary, ExchangeRate, ExchangeRateHistoryPoint, FundingAccount, FundingMethod, PlatformSetting, Quote, Remittance, RemittanceDetail, User, UserSession, isDevelopmentAuth, isOidcMode, isHybridAuth, showTraditionalAuth, paymentMethods, isLoginChallenge, isEmailVerificationRequired, SecurityStatus, TwoFactorSetup, clearAccessToken, getApiBase } from './api';
import { getInitialLanguage, isLanguage, Language, languageNames, translate } from './i18n';
import { Icon } from './icons';
import { ToastHost } from './ToastHost';
import { notify, notifyError, notifySuccess } from './toast';
import { getButtonMode, onButtonModeChange, setButtonMode, ButtonMode } from './buttonMode';
import { ThemeId, THEMES, THEME_EVENT, THEME_SETTING_KEY, applyTheme, fetchPlatformTheme, getInitialTheme, getStoredOverride, normalizeTheme, themeById, toggleMode } from './theme';
import { Logo } from './brand/Logo';
import { LogoContext } from './brand/logoAssets';
import { variationArrow, variationFromApi, variationFromHistory, variationText } from './rateVariation';
import { AccountingPanel } from './AccountingPanel';
import { RequiredMark, RequiredLegend, CheckboxField, Modal } from './forms';
import { Select } from './Select';
import { DatePicker } from './DatePicker';
import { buildTransfermovilDeepLink, buildTransfermovilOpenIntent, createClassicTransferQrDataUrl, isAndroidDevice } from './transfermovil';

// Lightweight Charts (~171 kB) viaja en su propio chunk: se descarga solo al
// montar el historial de tasas, no al abrir la aplicacion.
const RateChart = lazy(() => import('./RateChart'));

// -----------------------------------------------------------------------------
// Modo de botones (texto / iconos) y boton de accion reutilizable
// -----------------------------------------------------------------------------
const useButtonMode = (): [ButtonMode, (mode: ButtonMode) => void] => {
  const [mode, setMode] = useState<ButtonMode>(getButtonMode);
  useEffect(() => onButtonModeChange(() => setMode(getButtonMode())), []);
  return [mode, setButtonMode];
};

function ActionButton({ icon, label, className = 'secondary', disabled = false, title, onClick, type = 'button' }: { icon: string; label: string; className?: string; disabled?: boolean; title?: string; onClick?: () => void; type?: 'button' | 'submit' }): JSX.Element {
  const [mode] = useButtonMode();
  const accessibleLabel = title ?? label;
  return <button type={type} className={className} disabled={disabled} title={accessibleLabel} aria-label={accessibleLabel} onClick={onClick}>{mode === 'icons' ? <Icon name={icon} className="action-button-icon" /> : label}</button>;
}

// Traduce los errores tecnicos del backend sobre la subida de documentos KYC
// a mensajes que el cliente entiende.
function kycUploadErrorKey(message: string): string {
  const lower = (message ?? '').toLowerCase();
  if (lower.includes('exceeds the maximum allowed size') || lower.includes('exceeds 5 mb') || lower.includes('5 mb')) return 'kyc.fileTooLarge';
  if (lower.includes('does not match its declared file type')) return 'kyc.fileTypeMismatch';
  if (lower.includes('only pdf, jpg and png')) return 'kyc.fileTypeNotAllowed';
  if (lower.includes('flagged as malware')) return 'kyc.fileRejected';
  if (lower.includes('malware scanning service is unavailable') || lower.includes('malware scan could not be completed')) return 'kyc.scanUnavailable';
  if (lower.includes('valid document upload is required') || lower.includes('invalid document signature')) return 'kyc.uploadFailed';
  return '';
}

// Barra de filtro por columna (estilo GridView de kartik-v): una fila de
// entradas de filtro justo debajo de los encabezados de la tabla.
function ColumnFilterInput({ value, onChange, label }: { value: string; onChange: (value: string) => void; label: string }): JSX.Element {
  return <input type="search" className="table-filter-input" value={value} onChange={(event) => onChange(event.target.value)} placeholder="…" title={label} aria-label={label} />;
}

// Selector global del modo de presentacion de los botones (texto / iconos).
function ButtonModeToggle(): JSX.Element {
  const t = useT();
  const [mode, setMode] = useButtonMode();
  return <div className="button-mode-toggle">
    <label htmlFor="button-mode-select">{t('admin.buttonMode')}</label>
    <Select id="button-mode-select" value={mode} onChange={(value) => setMode(value as ButtonMode)} options={[
      { value: 'text', label: t('admin.buttonModeText') },
      { value: 'icons', label: t('admin.buttonModeIcons') },
    ]} />
    <p className="muted">{t('admin.buttonModeHelp')}</p>
  </div>;
}


const LanguageContext = createContext<Language>('es');
const useLanguage = () => useContext(LanguageContext);
const useT = () => { const language = useLanguage(); return (key: string) => translate(language, key); };
const localeFor = (language: Language) => language === 'ru' ? 'ru-RU' : language === 'en' ? 'en-US' : 'es-ES';

type View = 'summary' | 'beneficiaries' | 'quote' | 'remittances' | 'profile' | 'security' | 'kyc' | 'admin' | 'funding' | 'accounting' | 'notifications';
const storedUserId = showTraditionalAuth ? localStorage.getItem('sederg_user') ?? '' : '';

export function App() {
  const [language, setLanguage] = useState<Language>(getInitialLanguage);
  const [theme, setTheme] = useState<ThemeId>(getInitialTheme);
  const changeLanguage = (next: Language) => {
    setLanguage(next);
    localStorage.setItem('sederg_language', next);
    document.documentElement.lang = next;
  };
  // Permite que otras vistas (por ejemplo, la ficha de perfil) cambien el
  // idioma activo sin acoplarse al estado interno de este componente.
  useEffect(() => {
    const handler = (event: Event) => {
      const next = (event as CustomEvent).detail;
      if (isLanguage(next)) changeLanguage(next);
    };
    window.addEventListener('sederg:language', handler);
    return () => window.removeEventListener('sederg:language', handler);
  }, []);
  // El conmutador de la cabecera guarda una preferencia personal (override).
  const changeTheme = (next: ThemeId) => {
    setTheme(applyTheme(next, { persist: 'user' }));
  };
  useEffect(() => { document.documentElement.lang = language; }, [language]);
  // Sincroniza el estado con cualquier cambio de tema hecho fuera de React
  // (selector de administración, otra pestaña, etc.).
  useEffect(() => {
    const sync = () => setTheme((current) => {
      const applied = document.documentElement.dataset.theme;
      return (applied && applied !== current ? applied as ThemeId : current);
    });
    window.addEventListener(THEME_EVENT, sync);
    return () => window.removeEventListener(THEME_EVENT, sync);
  }, []);
  // Tema global publicado por administración: solo se aplica si el usuario no
  // ha elegido una preferencia personal.
  useEffect(() => {
    if (getStoredOverride()) {
      setTheme(applyTheme(getInitialTheme()));
      return;
    }
    fetchPlatformTheme().then((platformTheme) => {
      if (platformTheme) setTheme(applyTheme(platformTheme, { persist: 'platform' }));
      else setTheme(applyTheme(getInitialTheme()));
    });
  }, []);
  useEffect(() => { document.documentElement.dataset.theme = theme; }, [theme]);
  return <LanguageContext.Provider value={language}><AppContent language={language} onLanguageChange={changeLanguage} theme={theme} onThemeChange={changeTheme} /></LanguageContext.Provider>;
}

function AppContent({ language, onLanguageChange, theme, onThemeChange }: { language: Language; onLanguageChange: (language: Language) => void; theme: ThemeId; onThemeChange: (theme: ThemeId) => void }) {
  const t = useT();
  const [user, setUser] = useState<User | null>(null);
  const [authReady, setAuthReady] = useState(!storedUserId);
  const [publicView, setPublicView] = useState<'landing' | 'auth'>(() => {
    const params = new URLSearchParams(window.location.search);
    return params.has('verify_email') || params.has('token') || params.get('access') ? 'auth' : 'landing';
  });
  const [authView, setAuthView] = useState<'login' | 'register'>(() => new URLSearchParams(window.location.search).get('access') === 'register' ? 'register' : 'login');
  const [view, setView] = useState<View>('summary');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const [unreadNotifications, setUnreadNotifications] = useState(0);
  const [menuOpen, setMenuOpen] = useState(false);
  const returnHandled = useRef(false);

  const navigate = (next: View) => { setView(next); setMenuOpen(false); };

  // Cambiar el idioma guarda la preferencia en el perfil del usuario cuando
  // hay una sesión activa, de modo que se aplique en el próximo inicio.
  const changeLanguage = (next: Language) => {
    onLanguageChange(next);
    if (user) {
      setUser({ ...user, preferred_language: next });
      api.updateProfile(user.public_id, { preferred_language: next }).catch(() => undefined);
    }
  };

  // Aplica el idioma guardado en el perfil al iniciar sesión o restaurar sesión.
  useEffect(() => {
    if (user?.preferred_language && isLanguage(user.preferred_language)) {
      onLanguageChange(user.preferred_language);
    }
  }, [user?.preferred_language]);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const authError = params.get('auth_error');
    if (authError) {
      const map: Record<string, string> = {
        oidc_callback: 'Error en el callback OIDC. Intenta iniciar sesión nuevamente.',
        oidc_state: 'La sesión OIDC expiró o es inválida. Intenta nuevamente.',
        oidc_token: 'No se pudo obtener el token de OIDC. Verifica la configuración.',
        oidc_nonce: 'Validación OIDC fallida (nonce). Intenta nuevamente.',
        oidc_not_provisioned: 'Tu cuenta del proveedor de identidad no está vinculada a un usuario de SEDERG_PAY. Contacta al administrador.',
      };
      setMessage(map[authError] ?? `Error de autenticación: ${authError}`);
      params.delete('auth_error');
      const q = params.toString();
      window.history.replaceState({}, document.title, `${window.location.pathname}${q ? `?${q}` : ''}${window.location.hash}`);
    }
    const authOk = params.get('auth');
    if (authOk === 'ok') {
      params.delete('auth');
      const q = params.toString();
      window.history.replaceState({}, document.title, `${window.location.pathname}${q ? `?${q}` : ''}${window.location.hash}`);
    }

    if (showTraditionalAuth) {
      // Hybrid mode can restore the local session by HttpOnly cookie.
      const tryMe = () => api.me(storedUserId || undefined).then((u) => { setUser(u); if (authOk === 'ok') { setPublicView('auth'); setView('summary'); setMessage('Sesión iniciada correctamente.'); } }).catch(() => { if (storedUserId) localStorage.removeItem('sederg_user'); });
      tryMe().finally(() => setAuthReady(true));
      return;
    }

    // Production: restore session from HttpOnly cookie (BFF).
    setAuthReady(false);
    api.me()
      .then((u) => {
        setUser(u);
        if (authOk === 'ok') setMessage('Sesión iniciada correctamente.');
      })
      .catch(() => { /* no active session */ })
      .finally(() => setAuthReady(true));
  }, []);

  useEffect(() => {
    if (!user) { setUnreadNotifications(0); return; }
    let cancelled = false;
    const load = () => api.notificationsUnreadCount(user.public_id).then((r) => { if (!cancelled) setUnreadNotifications(r.unread_count || 0); }).catch(() => undefined);
    void load();
    const id = window.setInterval(load, 30000);
    return () => { cancelled = true; window.clearInterval(id); };
  }, [user?.public_id]);

  // Retorno desde YooKassa: el SPA limpia la URL y pide al backend que
  // re-consulte la pasarela antes de mostrar cualquier mensaje al usuario.
  useEffect(() => {
    if (!authReady || !user || returnHandled.current) return;
    const params = new URLSearchParams(window.location.search);
    if (params.get('yookassa_return') !== '1') return;
    returnHandled.current = true;
    const depositId = params.get('deposit') ?? '';
    params.delete('yookassa_return');
    params.delete('deposit');
    const query = params.toString();
    window.history.replaceState(
      {},
      document.title,
      `${window.location.pathname}${query ? `?${query}` : ''}${window.location.hash}`
    );
    if (!/^[0-9a-fA-F-]{36}$/.test(depositId)) {
      notifyError(t('payment.returnInvalid'));
      return;
    }
    void (async () => {
      try {
        const result = await api.yookassaReturn(user.public_id, depositId);
        if (result.status === 'confirmed') {
          notifySuccess(t('payment.returnSuccess'));
        } else if (result.status === 'pending') {
          notify(t('payment.returnPending'), 'info');
        } else {
          notifyError(t('payment.returnFailed'));
        }
        api.notificationsUnreadCount(user.public_id)
          .then((r) => setUnreadNotifications(r.unread_count || 0))
          .catch(() => undefined);
        setView('remittances');
      } catch {
        notifyError(t('payment.returnFailed'));
      }
    })();
  }, [authReady, user?.public_id]);

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setMessage('');
    try { await action(); } catch (error) { const message=(error as Error).message; const lower=message.toLowerCase(); const field=lower.includes('phone')||lower.includes('telefono') ? 'phone_e164' : lower.includes('card')||lower.includes('tarjeta') ? 'payout_card_number' : lower.includes('account')||lower.includes('cuenta') ? 'payout_account_number' : lower.includes('provider')||lower.includes('banco') ? 'payout_provider' : ''; if(field){window.dispatchEvent(new CustomEvent('sederg:beneficiary-field-error',{detail:{field,message}}));}else{setMessage(message);} notifyError(message); } finally { setBusy(false); }
  };

  const signOut = () => {
    localStorage.removeItem('sederg_user');
    clearAccessToken();
    void api.logout().catch(() => undefined);
    setUser(null);
    setView('summary');
    setMenuOpen(false);
    // Tras cerrar sesión, la plataforma vuelve al idioma por defecto.
    onLanguageChange('es');
  };

  useEffect(() => {
    if (!menuOpen) return;
    const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape') setMenuOpen(false); };
    document.addEventListener('keydown', onKey);
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.removeEventListener('keydown', onKey); document.body.style.overflow = previous; };
  }, [menuOpen]);

  if (!authReady) return <main className="shell narrow"><Header language={language} onLanguageChange={changeLanguage} theme={theme} onThemeChange={onThemeChange} /><section className="card brand-state"><Logo context="loading" decorative /><p className="muted">{t('app.restoringSession')}</p></section></main>;
  if (!user && publicView === 'landing') return <Landing language={language} onLanguageChange={changeLanguage} theme={theme} onThemeChange={onThemeChange} onLogin={() => { setAuthView('login'); setPublicView('auth'); }} onRegister={() => { setAuthView('register'); setPublicView('auth'); }} />;
  if (!user) return <AuthScreen language={language} onLanguageChange={changeLanguage} theme={theme} onThemeChange={onThemeChange} mode={authView} setMode={setAuthView} busy={busy} message={message} run={run} onBack={() => setPublicView('landing')} onAuthenticated={(next) => {
    localStorage.setItem('sederg_user', next.public_id);
    setUser(next);
  }} />;

  return <main className="shell" id="app-main">
    <a className="skip-link" href="#app-main">{t('common.skipToContent')}</a>
    <ToastHost />
    <Header language={language} onLanguageChange={changeLanguage} theme={theme} onThemeChange={onThemeChange} notification={{ userId: user.public_id, unreadCount: unreadNotifications, onUnreadChange: setUnreadNotifications, onViewAll: () => setView('notifications') }} menuControl={{ open: menuOpen, toggle: () => setMenuOpen((v) => !v) }} />
    <RateTicker />
    <section className="hero">
      <div><div className="eyebrow">{t('app.operationsPanel')}</div><h1>{t('app.hello')}, {user.first_name}.</h1><p>{t('app.welcomeDescription')}</p></div>
      <div className="hero-mark" aria-hidden="true">↗</div>
    </section>
    <div className="workspace">
      <div className={`menu-overlay ${menuOpen ? 'is-open' : ''}`} onClick={() => setMenuOpen(false)} aria-hidden="true" />
      <nav id="app-menu" className={`menu ${menuOpen ? 'is-open' : ''}`} aria-label={t("nav.platform")}>
        <div className="menu-head"><Logo context="sidebar" decorative /><strong>{t('nav.platform')}</strong><button type="button" className="menu-close" aria-label={t('nav.closeMenu')} onClick={() => setMenuOpen(false)}>×</button></div>
        <div className="menu-appearance"><LanguageSelect language={language} onChange={changeLanguage} /><ThemeToggle theme={theme} onChange={onThemeChange} /></div>
        <NavButton icon="home" active={view === 'summary'} onClick={() => navigate('summary')}>{translate(language, 'nav.summary')}</NavButton>
        <NavButton icon="users" active={view === 'beneficiaries'} onClick={() => navigate('beneficiaries')}>{translate(language, 'nav.beneficiaries')}</NavButton>
        <NavButton icon="send" active={view === 'quote'} onClick={() => navigate('quote')}>{translate(language, 'nav.quote')}</NavButton>
        {user.role !== 'admin' && <NavButton icon="history" active={view === 'remittances'} onClick={() => navigate('remittances')}>{translate(language, 'nav.remittances')}</NavButton>}<NavButton icon="user" active={view === 'profile'} onClick={() => navigate('profile')}>{t('nav.profile')}</NavButton><NavButton icon="lock" active={view === 'security'} onClick={() => navigate('security')}>{t('nav.security')}</NavButton>{user.role !== 'admin' && <NavButton icon="shield" active={view === 'kyc'} onClick={() => navigate('kyc')}>{t('nav.kyc')}</NavButton>}
        <NavButton icon="bell" active={view === 'notifications'} onClick={() => navigate('notifications')}>{translate(language, 'nav.notifications')}{unreadNotifications > 0 ? <span className="nav-badge">{unreadNotifications > 99 ? '99+' : unreadNotifications}</span> : null}</NavButton>
        {user.role === 'admin' && <><NavButton icon="settings" active={view === 'admin'} onClick={() => navigate('admin')}>{translate(language, 'nav.admin')}</NavButton><NavButton icon="settings" active={view === 'funding'} onClick={() => navigate('funding')}>{t('nav.funding')}</NavButton></>}
        {(user.role === 'admin' || user.role === 'remittance_manager') && <NavButton icon="shield" active={view === 'accounting'} onClick={() => navigate('accounting')}>{translate(language, 'nav.accounting')}</NavButton>}
        <button className="secondary menu-exit" onClick={signOut}>{translate(language, 'nav.logout')}</button>
      </nav>
      <section className="content">
        <div className="toolbar"><span className="toolbar-user">{user.email} · <span className="role">{t('role.' + user.role)}</span></span><span className="sandbox"><i /> {t('common.sandbox')}</span></div>
        {view === 'summary' && <Summary userId={user.public_id} isAdmin={user.role === 'admin'} setView={setView} run={run} />}
        {view === 'beneficiaries' && <Beneficiaries userId={user.public_id} run={run} />}
        {view === 'quote' && <QuotePanel userId={user.public_id} run={run} onGoToRemittances={() => setView('remittances')} />}
        {view === 'remittances' && <Remittances userId={user.public_id} run={run} />}{view === 'profile' && <ProfilePanel userId={user.public_id} run={run} />}{view === 'security' && <SecurityPanel userId={user.public_id} run={run} />}{view === 'kyc' && <KycPanel userId={user.public_id} run={run} />}
        {view === 'notifications' && <NotificationsPanel userId={user.public_id} run={run} onUnreadChange={setUnreadNotifications} />}
        {view === 'admin' && user.role === 'admin' && <AdminOperations userId={user.public_id} run={run} />}{view === 'funding' && user.role === 'admin' && <AdminFundingPanel userId={user.public_id} run={run} />}
        {view === 'accounting' && (user.role === 'admin' || user.role === 'remittance_manager') && <AccountingPanel userId={user.public_id} role={user.role} language={language} run={run} />}
        {message && <Alert text={message} />}
      </section>
    </div>
    <footer>{t('app.footerSandbox')}</footer>
  </main>;
}


function LandingRateCard({ language }: { language: Language }) {
  const text = (key: string) => translate(language, key);
  const locale = localeFor(language);
  const cacheKey = 'sederg_rate_both_last_valid';
  const [rates, setRates] = useState<{ rubToCup: ExchangeRate; cupToRub: ExchangeRate } | null>(null);
  const [history, setHistory] = useState<{ rubToCup: ExchangeRateHistoryPoint[]; cupToRub: ExchangeRateHistoryPoint[] }>({ rubToCup: [], cupToRub: [] });
  const [historyLoading, setHistoryLoading] = useState(true);
  const [chartSettings, setChartSettings] = useState<{ show_admin_rates: boolean; show_legend: boolean; show_hover: boolean; show_crosshair: boolean; show_admin_markers: boolean; history_days: number; default_pair: 'RUB_CUP' | 'CUP_RUB'; height: number }>({ show_admin_rates: true, show_legend: true, show_hover: true, show_crosshair: true, show_admin_markers: true, history_days: 60, default_pair: 'RUB_CUP', height: 220 });
  const chartSettingsRef = useRef(chartSettings);
  useEffect(() => { chartSettingsRef.current = chartSettings; }, [chartSettings]);
  const [historyPair, setHistoryPair] = useState<'RUB_CUP' | 'CUP_RUB'>('RUB_CUP');
  const [staleReason, setStaleReason] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const loadChartSettings = async () => {
    try {
      const settings = await api.platformChartSettings();
      setChartSettings(settings);
      if (settings.default_pair === 'CUP_RUB') setHistoryPair((prev) => (prev === 'RUB_CUP' ? 'CUP_RUB' : prev));
    } catch {
      // se conservan los valores por defecto
    }
  };

  const readCache = (): { rubToCup: ExchangeRate; cupToRub: ExchangeRate } | null => {
    try {
      const raw = localStorage.getItem(cacheKey);
      if (!raw) return null;
      const parsed = JSON.parse(raw) as { rubToCup?: ExchangeRate; cupToRub?: ExchangeRate };
      return parsed.rubToCup && parsed.cupToRub ? { rubToCup: parsed.rubToCup, cupToRub: parsed.cupToRub } : null;
    } catch {
      return null;
    }
  };
  const writeCache = (value: { rubToCup: ExchangeRate; cupToRub: ExchangeRate }) => {
    try { localStorage.setItem(cacheKey, JSON.stringify(value)); } catch { /* ignore */ }
  };

  const load = async (silent = false) => {
    if (!silent) setLoading(true);
    setError('');
    try {
      const [rubToCup, cupToRub] = await api.bothExchangeRates();
      const next = { rubToCup, cupToRub };
      setRates(next);
      const anyStale = rubToCup.stale || cupToRub.stale;
      const reason = rubToCup.stale_reason || cupToRub.stale_reason || (anyStale ? translate(language, 'landing.rateStaleHint') : null);
      setStaleReason(reason);
      if (!anyStale) writeCache(next);
    } catch (reason) {
      const cached = readCache();
      if (cached) {
        setRates(cached);
        setStaleReason((reason as Error)?.message || translate(language, 'landing.rateStaleHint'));
      } else {
        setError((reason as Error)?.message || translate(language, 'landing.rateUnavailable'));
      }
    } finally {
      setLoading(false);
    }
  };

  const loadHistory = async () => {
    try {
      const limit = chartSettingsRef.current.history_days || 60;
      const [rubCup, cupRub] = await Promise.all([
        api.exchangeRateHistory('RUB', 'CUP', limit),
        api.exchangeRateHistory('CUP', 'RUB', limit),
      ]);
      setHistory({ rubToCup: rubCup.points || [], cupToRub: cupRub.points || [] });
    } catch {
      // se conserva el historial previo si la recarga falla
    } finally {
      setHistoryLoading(false);
    }
  };

  useEffect(() => {
    void (async () => { await loadChartSettings(); void load(false); void loadHistory(); })();
    const id = window.setInterval(() => { void load(true); void loadHistory(); void loadChartSettings(); }, 60000);
    const onUpdate = () => { try { localStorage.removeItem(cacheKey); } catch {} void load(true); void loadHistory(); };
    window.addEventListener('sederg:rates-updated', onUpdate);
    return () => { window.clearInterval(id); window.removeEventListener('sederg:rates-updated', onUpdate); };
  }, []);

  if (loading && !rates) return <section className="landing-rate-card-wrap" aria-live="polite"><div className="exchange-rate-card exchange-rate-card-loading"><span className="exchange-rate-capsule">{text('landing.rate')}</span><p className="muted">{text('landing.rateLoading')}</p></div></section>;
  if (!rates) return <section className="landing-rate-card-wrap" aria-live="polite"><div className="exchange-rate-card exchange-rate-card-error"><span className="exchange-rate-capsule">{text('landing.rate')}</span><p className="alert">{error || text('landing.rateUnavailable')}</p></div></section>;

  const { rubToCup, cupToRub } = rates;
  const isStale = !!staleReason || !!rubToCup.stale || !!cupToRub.stale;
  const primary = rubToCup;
  const sourceType = (primary.source_type === 'administrative' || primary.manual_override) ? 'administrative' : 'official';
  const sourceTypeLabel = sourceType === 'administrative' ? text('landing.rateAdministrative') : text('landing.rateOfficial');
  const provenance = primary.provenance || primary.source_label || '—';
  const updatedAt = primary.updated_at || primary.valid_from;
  const updatedText = updatedAt ? new Date(updatedAt).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' }) : primary.effective_date;
  const statusText = isStale ? text('landing.rateCached') : text('landing.rateLive');
  const flagBase = `${import.meta.env.BASE_URL}assets/sederg-pay/flags`;

  const renderPair = (pair: ExchangeRate, historyPoints: ExchangeRateHistoryPoint[], fromFlag: string, toFlag: string, fromAlt: string, toAlt: string) => {
    // Tanto el badge como el grafico usan la misma definicion: variacion entre
    // las dos ultimas tasas distintas del historial de la fuente vigente.
    const fromHistory = variationFromHistory(historyPoints, pair.source);
    const variation = fromHistory.direction !== 'unknown' ? fromHistory : variationFromApi(pair);
    const direction = variation.direction;
    const shownText = variationText(variation, locale, text('landing.rateNoVariation'));
    const directionHint = direction === 'up' ? text('landing.rateVariationUp')
      : direction === 'down' ? text('landing.rateVariationDown')
        : direction === 'flat' ? text('landing.rateVariationFlat')
          : text('landing.rateVariationUnknown');
    return (
      <div className="exchange-rate-pair" aria-label={`${pair.base_currency} a ${pair.quote_currency}`}>
        <div className="exchange-rate-main">
          <div className="exchange-rate-leg"><img className="exchange-rate-flag" src={`${flagBase}/${fromFlag}`} alt={fromAlt} /><div><strong>1 {pair.base_currency}</strong></div></div>
          <div className="exchange-rate-symbol" aria-hidden="true">⇒</div>
          <div className="exchange-rate-leg"><div><strong className="exchange-rate-value">{Number(pair.rate).toLocaleString(locale, { minimumFractionDigits: 2, maximumFractionDigits: 6 })} {pair.quote_currency}</strong></div><img className="exchange-rate-flag" src={`${flagBase}/${toFlag}`} alt={toAlt} /></div>
        </div>
        <div className={`exchange-rate-variation ${direction}`} title={directionHint}><span className="exchange-rate-arrow" aria-hidden="true">{variationArrow(direction)}</span><span>{shownText}</span></div>
        <div className="exchange-rate-pair-meta"><span>{text('landing.rateUpdatedAt')}: {pair.effective_date}</span><span className="exchange-rate-sep">·</span><span>{pair.provenance || pair.source_label || '—'}</span></div>
      </div>
    );
  };

  const chartPoints = historyPair === 'RUB_CUP' ? history.rubToCup : history.cupToRub;
  const chartBase = historyPair === 'RUB_CUP' ? 'RUB' : 'CUP';
  const chartQuote = historyPair === 'RUB_CUP' ? 'CUP' : 'RUB';

  return <section className="landing-rate-card-wrap" aria-live="polite">
    <article className={`exchange-rate-card${isStale ? ' is-stale' : ''}`}>
      <header className="exchange-rate-header"><span className="exchange-rate-capsule">{text('landing.rate')}</span><span className={`exchange-rate-source-badge ${sourceType}`}>{sourceTypeLabel}</span></header>
      <p className="exchange-rate-subtitle"><span>{text('landing.rateUpdatedAt')}: {primary.effective_date}</span><span className="exchange-rate-sep">·</span><span>{provenance}</span></p>
      {isStale && <p className="exchange-rate-stale" role="status"><strong>{text('landing.rateStale')}:</strong> {staleReason || text('landing.rateStaleHint')}</p>}
      <div className="exchange-rate-pairs">
        {renderPair(rubToCup, history.rubToCup, 'russia.svg', 'cuba.svg', 'Rusia', 'Cuba')}
        {renderPair(cupToRub, history.cupToRub, 'cuba.svg', 'russia.svg', 'Cuba', 'Rusia')}
      </div>
      <div className="rate-chart-section">
        <div className="rate-chart-section-head">
          <h3>{text('chart.title')}</h3>
          <div className="rate-chart-tabs" role="tablist" aria-label={text('chart.title')}>
            <button type="button" role="tab" aria-selected={historyPair === 'RUB_CUP'} className={historyPair === 'RUB_CUP' ? 'rate-chart-tab active' : 'rate-chart-tab'} onClick={() => setHistoryPair('RUB_CUP')}>RUB → CUP</button>
            <button type="button" role="tab" aria-selected={historyPair === 'CUP_RUB'} className={historyPair === 'CUP_RUB' ? 'rate-chart-tab active' : 'rate-chart-tab'} onClick={() => setHistoryPair('CUP_RUB')}>CUP → RUB</button>
          </div>
        </div>
        <Suspense fallback={<div className="rate-chart"><div className="rate-chart-canvas is-empty"><div className="rate-chart-empty muted">{text('chart.loading')}</div></div></div>}>
          <RateChart
            points={chartPoints}
            base={chartBase}
            quote={chartQuote}
            loading={historyLoading}
            locale={locale}
            activeSource={historyPair === 'RUB_CUP' ? rates?.rubToCup.active_source : rates?.cupToRub.active_source}
            showAdmin={chartSettings.show_admin_rates}
            showLegend={chartSettings.show_legend}
            showHover={chartSettings.show_hover}
            showCrosshair={chartSettings.show_crosshair}
            showAdminMarkers={chartSettings.show_admin_markers}
            height={chartSettings.height}
            labels={{
              title: text('chart.title'),
              loading: text('chart.loading'),
              empty: text('chart.notEnoughData'),
              official: text('chart.sourceOfficial'),
              admin: text('chart.sourceAdmin'),
              active: text('chart.sourceActive'),
            }}
          />
        </Suspense>
      </div>
      <footer className="exchange-rate-meta">
        <span><strong>{text('landing.rateUpdatedAt')}:</strong> {updatedText}</span>
        <span><strong>{text('landing.rateSource')}:</strong> {provenance}</span>
        <span className={`exchange-rate-status ${isStale ? 'cached' : 'live'}`}><i /> {text('landing.rateConnection')}: {statusText}</span>
      </footer>
    </article>
  </section>;
}
function Landing({ language, onLanguageChange, onLogin, onRegister, theme, onThemeChange }: { language: Language; onLanguageChange: (language: Language) => void; onLogin: () => void; onRegister: () => void; theme: ThemeId; onThemeChange: (theme: ThemeId) => void }) {
  const text = (key: string) => translate(language, key);
  const [rubToCup, setRubToCup] = useState<ExchangeRate | null>(null);
  const [cupToRub, setCupToRub] = useState<ExchangeRate | null>(null);
  useEffect(() => {
    const loadRates = () => api.bothExchangeRates().then(([r2c, c2r]) => { setRubToCup(r2c); setCupToRub(c2r); }).catch(() => undefined);
    loadRates();
    window.addEventListener('sederg:rates-updated', loadRates);
    return () => window.removeEventListener('sederg:rates-updated', loadRates);
  }, []);
  const [amount, setAmount] = useState('10000');
  const [from, setFrom] = useState<'RUB' | 'CUP'>('RUB');
  const [to, setTo] = useState<'RUB' | 'CUP'>('CUP');
  const currentRate = rubToCup ? Number(rubToCup.rate).toFixed(5) : '—';
  const receiveExample = rubToCup ? (10000 * Number(rubToCup.rate)).toLocaleString(localeFor(language), { maximumFractionDigits: 2 }) : '—';
  const rateValue = from === to ? null : (from === 'RUB' && to === 'CUP' ? rubToCup : from === 'CUP' && to === 'RUB' ? cupToRub : null);
  const rate = rateValue ? Number(rateValue.rate) : null;
  const amountNumber = Number(amount);
  const canConvert = rate !== null && Number.isFinite(amountNumber) && amountNumber > 0;
  const receivedAmount = canConvert && rate !== null ? amountNumber * rate : null;
  const receivedText = receivedAmount !== null ? receivedAmount.toLocaleString(localeFor(language), { maximumFractionDigits: 2 }) : '—';
  const rateText = rate !== null ? `${Number(rate).toFixed(5)} ${to} por ${from}` : '—';
  const swapCurrencies = () => { setFrom(to); setTo(from); };
  return <main className="landing">
    <header className="landing-header">
      <Header
        language={language}
        onLanguageChange={onLanguageChange}
        theme={theme}
        onThemeChange={onThemeChange}
        actions={<nav className="landing-actions" aria-label={text('nav.accessLabel')}>
          <button className="landing-login" onClick={onLogin}>{text('common.login')}</button>
          <button onClick={onRegister}>{text('common.register')} <span aria-hidden="true">→</span></button>
        </nav>}
      />
    </header>
    <RateTicker />
    <section className="landing-hero">
      <div className="landing-copy">
        <div className="landing-brand"><Logo context="landing" theme="auto" responsive /></div>
        <div className="eyebrow">{text('landing.eyebrow')}</div>
        <h1>{text('landing.title')} <em>{text('landing.titleAccent')}</em></h1>
        <p>{text('landing.description')}</p>
        <div className="landing-cta"><button onClick={onRegister}>{text('landing.start')} <span aria-hidden="true">↗</span></button><button className="secondary" onClick={onLogin}>{text('landing.existing')}</button></div>
        <div className="landing-proof"><span className="proof-icon">✓</span><span>{text('landing.proofOne')}</span><span className="proof-icon">✓</span><span>{text('landing.proofTwo')}</span></div>
      </div>
      <div className="landing-visual" aria-label={text("landing.quote") }>
        <div className="visual-orbit orbit-one" /><div className="visual-orbit orbit-two" />
        <div className="transfer-card">
          <div className="transfer-head"><span>{text('landing.quote')}</span><span className="live-dot">{text('landing.live')}</span></div>
          <div className="transfer-route"><strong>RUB</strong><span>→</span><strong className="route-cup">CUP</strong></div>
          <div className="transfer-amount">10,000 <small>RUB</small></div>
          <div className="transfer-divider" />
          <div className="transfer-detail"><span>{text('landing.receive')}</span><strong>{receiveExample} CUP</strong></div>
          <div className="transfer-detail"><span>{text('landing.currentRate')}</span><strong>{currentRate}</strong></div>
          <button onClick={onRegister}>{text('landing.quoteAction')} <span aria-hidden="true">→</span></button>
        </div>
      </div>
    </section>
    <LandingRateCard language={language} />
    <section className="landing-calculator">
      <div className="section-intro"><span className="eyebrow">{text('landing.calculatorEyebrow')}</span><h2>{text('landing.calculatorTitle')}<br /><em>{text('landing.calculatorAccent')}</em></h2><p>{text('landing.calculatorDescription')}</p></div>
      <div className="calculator">
        <div className="calculator-top">
          <label className="calculator-field"><span>{text('landing.calcAmount')}</span><input className="calculator-amount" inputMode="decimal" value={amount} onChange={(event) => setAmount(event.target.value.replace(/[^0-9.,]/g, ''))} placeholder="10000" /></label>
          <label className="calculator-field"><span>{text('landing.calcFrom')}</span><Select className="calculator-select" value={from} onChange={(value) => setFrom(value as 'RUB' | 'CUP')} options={[{ value: 'RUB', label: 'RUB' }, { value: 'CUP', label: 'CUP' }]} /></label>
          <button className="calculator-swap" type="button" onClick={swapCurrencies} aria-label={text('landing.calcSwap')}><svg className="calculator-swap-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M17 8l4 4-4 4" /><path d="M21 12H3" /></svg></button>
          <label className="calculator-field"><span>{text('landing.calcTo')}</span><Select className="calculator-select" value={to} onChange={(value) => setTo(value as 'RUB' | 'CUP')} options={[{ value: 'RUB', label: 'RUB' }, { value: 'CUP', label: 'CUP' }]} /></label>
        </div>
        <div className="calculator-result">
          <div><span>{text('landing.calcYouReceive')}</span><strong className="calculator-result-value">{canConvert ? `${receivedText} ${to}` : '—'}</strong><small>{canConvert && rateValue ? `${rateText} · ${rateValue.source_label}` : text('landing.calcInvalid')}</small></div>
        </div>
      </div>
    </section>
    <section className="landing-section">
      <div className="section-intro"><span className="eyebrow">{text('landing.featuresEyebrow')}</span><h2>{text('landing.featuresTitle')}<br /><em>{text('landing.featuresAccent')}</em></h2><p>{text('landing.featuresDescription')}</p></div>
      <div className="feature-grid"><Feature icon="transfer" title={text('landing.featureClear')} text={text('landing.featureClearText')} /><Feature icon="shield" title={text('landing.featureSecure')} text={text('landing.featureSecureText')} /><Feature icon="history" title={text('landing.featureTrack')} text={text('landing.featureTrackText')} /></div>
    </section>
    <section className="landing-steps"><div className="section-intro"><span className="eyebrow">{text('landing.stepsEyebrow')}</span><h2>{text('landing.stepsTitle')}<br /><em>{text('landing.stepsAccent')}</em></h2></div><div className="steps"><Step number="01" title={text('landing.stepOne')} text={text('landing.stepOneText')} /><Step number="02" title={text('landing.stepTwo')} text={text('landing.stepTwoText')} /><Step number="03" title={text('landing.stepThree')} text={text('landing.stepThreeText')} /></div></section>
    <footer className="landing-footer"><Brand context="footer" /><span>{text('brand.slogan')}</span><span>© 2026 SEDERG_PAY</span></footer>
  </main>;
}

function Feature({ icon, title, text }: { icon: string; title: string; text: string }) { return <article className="feature"><span className="feature-icon"><Icon name={icon} /></span><h3>{title}</h3><p>{text}</p></article>; }
function Step({ number, title, text }: { number: string; title: string; text: string }) { return <article className="step"><span>{number}</span><div><h3>{title}</h3><p>{text}</p></div></article>; }

function AuthScreen({ language, onLanguageChange, theme, onThemeChange, mode, setMode, busy, message, run, onBack, onAuthenticated }: {
  language: Language; onLanguageChange: (language: Language) => void; theme: ThemeId; onThemeChange: (theme: ThemeId) => void;
  mode: 'login' | 'register'; setMode: (mode: 'login' | 'register') => void; busy: boolean;
  message: string; run: (action: () => Promise<void>) => Promise<void>; onBack: () => void; onAuthenticated: (user: User) => void;
}) {
  const text = (key: string) => translate(language, key);
  const [verificationEmail, setVerificationEmail] = useState('');
  const [notification, setNotification] = useState('');
  const [activationState, setActivationState] = useState<'idle' | 'activating' | 'success' | 'error'>('idle');
  const [authMode, setAuthMode] = useState<'login' | 'register' | 'forgot' | 'reset'>(mode);
  const [twoFactor, setTwoFactor] = useState<{ challenge: string } | null>(null);
  const [twoFactorCode, setTwoFactorCode] = useState('');
  const [resetEmail, setResetEmail] = useState('');
  const [resetToken, setResetToken] = useState('');
  const [localBusy, setLocalBusy] = useState(false);
  const [localMessage, setLocalMessage] = useState('');
  // Ventana de verificacion: se abre cuando el login detecta una cuenta
  // registrada cuyo correo todavia no ha sido verificado.
  const [verifyPrompt, setVerifyPrompt] = useState<{ email: string } | null>(null);
  const [verifyEmail, setVerifyEmail] = useState('');
  const [verifyNotice, setVerifyNotice] = useState('');
  const [verifyBusy, setVerifyBusy] = useState(false);

  useEffect(() => { if (!twoFactor && (authMode === 'login' || authMode === 'register')) setAuthMode(mode); }, [mode]);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const verifyEmail = params.get('verify_email');
    const token = params.get('token');
    if (params.get('reset_password') === '1' && token) {
      setAuthMode('reset');
      setResetEmail(params.get('email') || '');
      setResetToken(token);
      return;
    }
    if (!verifyEmail || !token) return;
    setVerificationEmail(verifyEmail);
    setActivationState('activating');
    void run(async () => {
      try {
        await api.verifyEmail(verifyEmail, token);
        setActivationState('success');
        setNotification(text('auth.activationSuccess'));
        setVerificationEmail('');
        window.history.replaceState({}, '', '/?access=login');
        setMode('login'); setAuthMode('login');
      } catch (error) {
        setActivationState('error');
        throw error;
      }
    });
  }, []);

  const showMessage = localMessage || message;
  const effectiveBusy = busy || localBusy;

  const doLocal = async (fn: () => Promise<void>) => {
    setLocalBusy(true); setLocalMessage('');
    try { await fn(); }
    catch (e) { setLocalMessage((e as Error).message); }
    finally { setLocalBusy(false); }
  };

  const authTitle = authMode === 'forgot' ? text('auth.forgotPasswordTitle') : authMode === 'reset' ? text('auth.resetPasswordTitle') : authMode === 'register' ? text('auth.create') : text('auth.welcome');
  const authLead = authMode === 'forgot' ? text('auth.forgotPasswordHint') : authMode === 'reset' ? text('auth.resetPasswordHint') : (isDevelopmentAuth ? text('auth.description') : text('auth.oidcDescription'));

  return <main className="auth-page"><ToastHost />
    <div className="auth-shell">
      <aside className="auth-aside" aria-label="SEDERG_PAY">
        <div className="auth-aside-top">
          <div className="auth-brand" aria-label="SEDERG_PAY">
            <Logo variant="full" theme="auto" size={57} />
          </div>
          <h1>{text('auth.heroTitle')} <span className="accent">{text('auth.heroAccent')}</span></h1>
          <p className="auth-aside-lead">{text('auth.heroLead')}</p>
          <ul className="auth-trust">
            <li><span className="auth-trust-icon"><Icon name="shield" /></span><span>{text('auth.trustSecurity')}</span></li>
            <li><span className="auth-trust-icon"><Icon name="check" /></span><span>{text('auth.trustTraceable')}</span></li>
            <li><span className="auth-trust-icon"><Icon name="lock" /></span><span>{text('auth.trustSupport')}</span></li>
          </ul>
        </div>
        <div className="auth-aside-bottom">
          <div className="auth-aside-stat"><strong>{text('auth.secureConnection')}</strong><span>TLS / CSRF / OIDC</span></div>
        </div>
      </aside>

      <section className="auth-main">
        <div className="auth-main-top">
          <button className="back-link" type="button" onClick={onBack}>{text('common.backHome')}</button>
          <div className="auth-top-actions">
            <LanguageSelect language={language} onChange={onLanguageChange} />
            <ThemeToggle theme={theme} onChange={onThemeChange} />
          </div>
        </div>

        <div className="auth-form-wrap">
          <div className="auth-form-header">
            <div className="eyebrow"><Icon name="shield" /> {text('auth.secure')}</div>
            <h2>{authTitle}</h2>
            <p>{authLead}</p>
          </div>

          {showTraditionalAuth && (authMode === 'login' || authMode === 'register') && !twoFactor && <div className="tabs"><button className={authMode === 'login' ? 'tab active' : 'tab'} onClick={() => { setAuthMode('login'); setMode('login'); setLocalMessage(''); }}>{text('common.login')}</button><button className={authMode === 'register' ? 'tab active' : 'tab'} onClick={() => { setAuthMode('register'); setMode('register'); setLocalMessage(''); }}>{text('common.register')}</button></div>}

    {activationState === 'activating' && <div className="activation-panel"><span className="activation-spinner" /><strong>{text('auth.activating')}</strong><p>{text('auth.verifyingLink')}</p></div>}
    {activationState === 'error' && <div className="notice-box notice-error" role="alert"><Icon name="alert-circle"/><strong>{text('auth.invalidLink')}</strong></div>}
    {verificationEmail && activationState === 'idle' && <div className="verification-panel"><div className="notice-box notice-info" role="status">{notification || <>{text('auth.verificationSent')} <strong>{verificationEmail}</strong>. {text('auth.checkInbox')}</>}</div><p className="muted">{text('auth.openActivationLink')}</p><button type="button" className="secondary" disabled={effectiveBusy} onClick={() => void run(async () => { await api.resendVerification(verificationEmail); setNotification(text('auth.resent')); })}>{text('auth.resendLink')}</button></div>}
    {notification && activationState === 'success' && <div className="notice-box notice-success" role="status"><Icon name="check"/><strong>{notification || text('auth.activationSuccess')}</strong></div>}

    {showTraditionalAuth && twoFactor && <form onSubmit={(e) => {
      e.preventDefault();
      void doLocal(async () => {
        const user = await api.login2FA(twoFactor.challenge, twoFactorCode);
        setTwoFactor(null); setTwoFactorCode('');
        onAuthenticated(user);
      });
    }}><div className="notice-box notice-info" role="status"><Icon name="shield" /><strong>{text('auth.twoFactorTitle')}</strong></div><p className="muted">{text('auth.twoFactorHint')}</p><Field name="code" label={text('auth.twoFactorCode')} value={twoFactorCode} onChange={(e) => setTwoFactorCode((e.target as HTMLInputElement).value)} inputMode="text" placeholder="123456" /><div className="form-actions"><button type="button" className="secondary" onClick={() => { setTwoFactor(null); setTwoFactorCode(''); setLocalMessage(''); }}>{text('auth.backToLogin')}</button><button disabled={effectiveBusy || twoFactorCode.trim().length < 6}>{effectiveBusy ? text('common.validating') : text('auth.verifyCode')}</button></div></form>}

    {!verificationEmail && showTraditionalAuth && !twoFactor && authMode === 'login' && <><form onSubmit={(event) => {
      event.preventDefault(); const data = new FormData(event.currentTarget);
      void doLocal(async () => {
        const email = String(data.get('email'));
        const password = String(data.get('password'));
        try {
          const result = await api.login(email, password);
          if (isLoginChallenge(result)) { setTwoFactor({ challenge: result.challenge }); setTwoFactorCode(''); setLocalMessage(''); return; }
          onAuthenticated(result);
        } catch (error) {
          if (isEmailVerificationRequired(error)) {
            // La cuenta existe pero el correo no esta verificado: se abre la
            // ventana para reenviar la verificacion.
            setLocalMessage('');
            setVerifyNotice('');
            setVerifyEmail(email);
            setVerifyPrompt({ email });
            return;
          }
          throw error;
        }
      });
    }}><RequiredLegend label={text('form.requiredLegend')} /><Field name="email" label={text('field.email')} type="email" autoComplete="username" /><Field name="password" label={text('field.password')} type="password" autoComplete="current-password" /><button disabled={effectiveBusy}>{effectiveBusy ? text('common.validating') : text('common.login')}</button></form><p style={{ marginTop: 12 }}><button type="button" className="text-button" onClick={() => { setAuthMode('forgot'); setLocalMessage(''); setNotification(''); }}>{text('auth.forgotPassword')}</button></p></>}

    {!verificationEmail && showTraditionalAuth && !twoFactor && authMode === 'register' && <form onSubmit={(event) => {
      event.preventDefault(); const data = new FormData(event.currentTarget);
      void run(async () => {
        const email = String(data.get('email')); const password = String(data.get('password'));
        const acceptTerms = data.get('accept_terms') === 'on';
        const acceptPrivacy = data.get('accept_privacy') === 'on';
        const result = await api.register({ email, password, first_name: data.get('first_name'), last_name: data.get('last_name'), residence_country_code: data.get('country'), preferred_language: language, consent_policy_version: 'v1', accept_terms: acceptTerms, accept_privacy: acceptPrivacy });
        setVerificationEmail(email);
        setNotification(`${text('auth.accountCreated')} ${result.email}.`);
      });
    }}><RequiredLegend label={text('form.requiredLegend')} /><Field name="first_name" label={text('field.firstName')} autoComplete="given-name" maxLength={100} /><Field name="last_name" label={text('field.lastName')} autoComplete="family-name" maxLength={100} /><Field name="email" label={text('field.email')} type="email" autoComplete="email" /><Field name="password" label={text('field.passwordMin')} type="password" autoComplete="new-password" /><label htmlFor="register-country">{text('field.residenceCountry')}<RequiredMark /><CountrySelect name="country" defaultValue="RU" required /></label><CheckboxField name="accept_terms" required label={<>{text('auth.acceptTerms')} <a href="/terms" target="_blank" rel="noreferrer noopener">{text('auth.acceptTermsLink')}</a></>} /><CheckboxField name="accept_privacy" required label={<>{text('auth.acceptPrivacy')} <a href="/privacy" target="_blank" rel="noreferrer noopener">{text('auth.acceptPrivacyLink')}</a></>} /><button disabled={effectiveBusy}>{effectiveBusy ? text('common.creating') : text('common.register')}</button></form>}

    {showTraditionalAuth && authMode === 'forgot' && <form onSubmit={(e) => {
      e.preventDefault(); const email = String(new FormData(e.currentTarget).get('email') || '');
      void doLocal(async () => {
        const res = await api.forgotPassword(email);
        setNotification(res.dev_reset_url ? `${text('auth.resetLinkSent')} ${res.dev_reset_url}` : text('auth.resetLinkSent'));
      });
    }}><Field name="email" label={text('field.email')} type="email" defaultValue={resetEmail} /><div className="form-actions"><button type="button" className="secondary" onClick={() => { setAuthMode('login'); setMode('login'); setLocalMessage(''); setNotification(''); }}>{text('auth.backToLogin')}</button><button disabled={effectiveBusy}>{text('auth.sendResetLink')}</button></div></form>}

    {authMode === 'reset' && <form onSubmit={(e) => {
      e.preventDefault(); const d = new FormData(e.currentTarget); const email = String(d.get('email') || resetEmail); const token = String(d.get('token') || resetToken); const password = String(d.get('password') || '');
      void doLocal(async () => {
        await api.resetPassword(email, token, password);
        setNotification(text('auth.resetSuccess'));
        window.history.replaceState({}, '', '/?access=login');
        setAuthMode('login'); setMode('login'); setResetToken('');
      });
    }}><input type="hidden" name="token" value={resetToken} /><Field name="email" label={text('field.email')} type="email" defaultValue={resetEmail} /><Field name="password" label={text('auth.newPassword')} type="password" /><div className="form-actions"><button type="button" className="secondary" onClick={() => { setAuthMode('login'); setMode('login'); window.history.replaceState({}, '', '/?access=login'); }}>{text('auth.backToLogin')}</button><button disabled={effectiveBusy}>{text('auth.resetPassword')}</button></div></form>}

          {(isOidcMode || isHybridAuth) && showTraditionalAuth && authMode !== 'reset' && !twoFactor && (authMode === 'login' || authMode === 'register') && <div className="auth-divider">{text('auth.orContinueWith')}</div>}
          {(isOidcMode || isHybridAuth) && authMode !== 'reset' && !twoFactor && <div className="auth-oidc">
            <div className="auth-oidc-head">
              <div className="auth-oidc-icon"><Icon name="shield" /></div>
              <div>
                <strong>{text('auth.continueWithProvider')}</strong>
                <p>{text('auth.oidcDescription')}</p>
              </div>
            </div>
            <button type="button" className="auth-oidc-btn" onClick={() => { const base = getApiBase(); window.location.href = `${base}/api/v1/auth/oidc/start`; }}>
              <span className="oidc-dot" aria-hidden="true" />
              {text('auth.continueWithProvider')}
            </button>
          </div>}

    {notification && !verificationEmail && activationState !== 'success' && <div className="notice-box notice-success" role="status"><Icon name="check"/><strong style={{ wordBreak: 'break-word' }}>{notification}</strong></div>}
    {showMessage && <Alert text={showMessage} />}
          <div className="auth-secure-note"><Icon name="lock" /> {text('auth.secureConnection')}</div>
        </div>
      </section>
    </div>

    {verifyPrompt && <Modal onClose={() => { setVerifyPrompt(null); setVerifyNotice(''); }} labelledBy="verify-required-title">
        <div className="section-heading details-modal-heading">
          <div><span className="eyebrow">{text('auth.verifyAccount')}</span><h2 id="verify-required-title">{text('auth.verifyRequiredTitle')}</h2></div>
          <button type="button" className="secondary compact-button" onClick={() => { setVerifyPrompt(null); setVerifyNotice(''); }}>{text('common.close')}</button>
        </div>
        <p className="muted">{text('auth.verifyRequiredHint')}</p>
        <form className="modern-form" onSubmit={(event) => {
          event.preventDefault();
          const email = verifyEmail.trim();
          if (!email) return;
          setVerifyBusy(true); setVerifyNotice('');
          void api.resendVerification(email)
            .then((result) => {
              setVerifyNotice(result.dev_verification_url
                ? `${text('auth.verificationSent')} ${email}. ${text('auth.checkInbox')} ${result.dev_verification_url}`
                : `${text('auth.verificationRequested')} ${email}.`);
            })
            .catch((error) => { setVerifyNotice((error as Error).message); })
            .finally(() => setVerifyBusy(false));
        }}>
          <Field name="verify_email" label={text('field.email')} type="email" value={verifyEmail} onChange={(event) => setVerifyEmail((event.target as HTMLInputElement).value)} placeholder="nombre@correo.com" />
          <div className="form-actions">
            <button disabled={verifyBusy || !verifyEmail.trim()}>{verifyBusy ? text('common.validating') : text('auth.sendVerification')}</button>
            <button type="button" className="secondary" onClick={() => { setVerifyPrompt(null); setVerifyNotice(''); }}>{text('common.cancel')}</button>
          </div>
        </form>
        {verifyNotice && <div className="notice-box notice-success" role="status"><Icon name="check"/><strong style={{ wordBreak: 'break-word' }}>{verifyNotice}</strong></div>}
    </Modal>}
  </main>;
}

function ProfileInfoRow({ icon, label, value, mono = false }: { icon: string; label: string; value: ReactNode; mono?: boolean }): JSX.Element {
  return <div className="pf-row">
    <span className="pf-row-icon" aria-hidden="true"><Icon name={icon} /></span>
    <span className="pf-row-label">{label}</span>
    <span className={`pf-row-value${mono ? ' pf-mono' : ''}`}>{value}</span>
  </div>;
}

function ProfilePanel({userId,run}:{userId:string;run:(action:()=>Promise<void>)=>Promise<void>}){
  const t = useT();
  const language = useLanguage();
  const [profile,setProfile]=useState<any>(null);
  const [editing,setEditing]=useState(false);
  const [notification,setNotification]=useState('');
  const [notificationType,setNotificationType]=useState<'success'|'error'|'info'>('info');
  const [fieldErrors,setFieldErrors]=useState<Record<string,string>>({});
  const [saving,setSaving]=useState(false);
  const [languageSaving,setLanguageSaving]=useState(false);
  useEffect(()=>{void run(async()=>setProfile(await api.profile(userId)));},[userId]);
  if(!profile)return <section className="card pf-loading"><span className="pf-loading-orb" aria-hidden="true"/><p className="muted">{t('common.loadingProfile')}</p></section>;
  const currentLanguage:Language=isLanguage(profile.preferred_language)?profile.preferred_language:language;
  const fullName=[profile.first_name,profile.middle_name,profile.last_name].filter(Boolean).join(' ').replace(/\s+/g,' ').trim()||profile.email;
  const initials=`${profile.first_name?.[0]??''}${profile.last_name?.[0]??''}`.toUpperCase()||'U';
  const countryName=(code:string|null|undefined)=>code==='RU'?t('country.russia'):code==='CU'?t('country.cuba'):(code||'—');
  // Formatea AAAA-MM-DD sin pasar por UTC para no desplazar el día.
  const formatBirthDate=(value:string|null|undefined):string=>{
    if(!value)return '—';
    const [y,m,d]=value.split('-').map(Number);
    if(!y||!m||!d)return value;
    return new Date(y,m-1,d).toLocaleDateString(language==='ru'?'ru-RU':'es-ES',{day:'2-digit',month:'short',year:'numeric'});
  };
  const statusKey=`status.${profile.status}`;
  const translatedStatus=t(statusKey);
  const statusText=translatedStatus===statusKey?String(profile.status||''):translatedStatus;
  const statusLabelText=statusText?statusText.charAt(0).toUpperCase()+statusText.slice(1):'—';
  const handleLanguageChoice=async(next:Language)=>{
    if(next===currentLanguage||languageSaving)return;
    setLanguageSaving(true);
    try{
      const updated=await api.updateProfile(userId,{preferred_language:next});
      setProfile(updated);
      // Cambia el idioma global de inmediato; la preferencia ya quedó guardada.
      window.dispatchEvent(new CustomEvent('sederg:language',{detail:next}));
      notifySuccess(t('profile.languageSaved'));
    }catch(error){
      notifyError((error as Error).message);
    }finally{
      setLanguageSaving(false);
    }
  };
  const validate=():boolean=>{
    const errors:Record<string,string>={};
    const firstName=String(profile.first_name||'').trim();
    const lastName=String(profile.last_name||'').trim();
    if(!firstName) errors.first_name=t('profile.validation.firstNameRequired');
    if(!lastName) errors.last_name=t('profile.validation.lastNameRequired');
    const phone=String(profile.phone_e164||'').trim();
    if(phone!=='' && !/^\+[1-9]\d{7,14}$/.test(phone)) errors.phone_e164=t('profile.validation.phoneInvalid');
    const dob=String(profile.date_of_birth||'');
    if(dob!=='' && !/^\d{4}-\d{2}-\d{2}$/.test(dob)) errors.date_of_birth=t('profile.validation.dateInvalid');
    setFieldErrors(errors);
    return Object.keys(errors).length===0;
  };
  const handleSave=async(e:FormEvent)=>{
    e.preventDefault();
    setNotification('');
    setFieldErrors({});
    if(!validate())return;
    const d=new FormData(e.currentTarget as HTMLFormElement);
    const body={first_name:d.get('first_name'),last_name:d.get('last_name'),middle_name:d.get('middle_name'),phone_e164:d.get('phone_e164'),date_of_birth:d.get('date_of_birth')||null,residence_country_code:d.get('residence_country_code'),nationality_country_code:d.get('nationality_country_code'),address_line:d.get('address_line'),city:d.get('city'),postal_code:d.get('postal_code'),preferred_language:d.get('preferred_language')};
    setSaving(true);
    try{
      const updated=await api.updateProfile(userId,body);
      setProfile(updated);
      if (isLanguage(updated.preferred_language) && updated.preferred_language !== language) {
        window.dispatchEvent(new CustomEvent('sederg:language', { detail: updated.preferred_language }));
      }
      setEditing(false);
      setNotification(t('profile.saveSuccess'));
      setNotificationType('success');
      notifySuccess(t('toast.profileSaved'));
      setTimeout(()=>setNotification(''),3500);
    }catch(error){
      const message=(error as Error).message;
      setNotification(message);
      setNotificationType('error');
      const lower=message.toLowerCase();
      if(lower.includes('phone'))setFieldErrors(prev=>({...prev,phone_e164:message}));
      else if(lower.includes('first name')||lower.includes('last name'))setFieldErrors(prev=>({...prev,first_name:message,last_name:message}));
      else if(lower.includes('date of birth'))setFieldErrors(prev=>({...prev,date_of_birth:message}));
      else if(lower.includes('country'))setFieldErrors(prev=>({...prev,residence_country_code:message,nationality_country_code:message}));
    }finally{
      setSaving(false);
    }
  };
  return <div className="feature-view">
    <section className="pf-hero">
      <div className="pf-hero-main">
        <div className="pf-avatar" aria-hidden="true">
          <span>{initials}</span>
          <span className="pf-avatar-check"><Icon name="check" /></span>
        </div>
        <div className="pf-identity">
          <span className="pf-kicker">{t('profile.personalAccount')}</span>
          <h2>{fullName}</h2>
          <p>{profile.email}</p>
          <div className="pf-chips">
            <span className="pf-chip"><Icon name="shield" />{statusLabelText}</span>
            <span className="pf-chip"><Icon name="globe" />{languageNames[currentLanguage]}</span>
            <span className="pf-chip"><Icon name="location" />{countryName(profile.residence_country_code)}</span>
          </div>
        </div>
      </div>
      <div className="pf-hero-side">
        <span className="pf-hero-id">{t('common.userId')}: {profile.public_id}</span>
        <button type="button" className="pf-edit-button" onClick={()=>setEditing(true)} disabled={saving}>
          <Icon name="edit" />
          <span>{t('profile.edit')}</span>
        </button>
      </div>
    </section>

    {notification&&<div className={`notice-box notice-${notificationType||'info'}`} role="status"><Icon name={notificationType==='error'?'alert-circle':notificationType==='success'?'check':'info'}/><strong>{notification}</strong></div>}

    {!editing?(
      <div className="pf-grid">
        <article className="card pf-card">
          <header className="pf-card-head">
            <span className="pf-card-icon"><Icon name="user" /></span>
            <div><strong>{t('profile.accountInfo')}</strong><small>{t('profile.emailImmutable')}</small></div>
          </header>
          <div className="pf-rows">
            <ProfileInfoRow icon="globe" label={t('field.email')} value={<span className="pf-email">{profile.email}</span>} />
            <ProfileInfoRow icon="transfer" label={t('field.preferredLanguage')} value={languageNames[currentLanguage]} />
            <ProfileInfoRow icon="home" label={t('field.residenceCountry')} value={countryName(profile.residence_country_code)} />
          </div>
        </article>

        <article className="card pf-card">
          <header className="pf-card-head">
            <span className="pf-card-icon"><Icon name="user" /></span>
            <div><strong>{t('profile.personalData')}</strong><small>{t('profile.personalInformation')}</small></div>
          </header>
          <div className="pf-rows">
            <ProfileInfoRow icon="user" label={t('field.firstName')} value={profile.first_name||'—'} />
            <ProfileInfoRow icon="user" label={t('field.lastName')} value={profile.last_name||'—'} />
            <ProfileInfoRow icon="user" label={t('field.middleName')} value={profile.middle_name||'—'} />
            <ProfileInfoRow icon="calendar" label={t('field.birthDate')} value={formatBirthDate(profile.date_of_birth)} />
            <ProfileInfoRow icon="globe" label={t('field.nationality')} value={countryName(profile.nationality_country_code)} />
          </div>
        </article>

        <article className="card pf-card">
          <header className="pf-card-head">
            <span className="pf-card-icon"><Icon name="location" /></span>
            <div><strong>{t('field.contact')}</strong><small>{t('field.address')}</small></div>
          </header>
          <div className="pf-rows">
            <ProfileInfoRow icon="receipt" label={t('field.phone')} value={profile.phone_e164||'—'} mono />
            <ProfileInfoRow icon="location" label={t('field.address')} value={profile.address_line||'—'} />
            <ProfileInfoRow icon="home" label={t('field.city')} value={profile.city||'—'} />
            <ProfileInfoRow icon="location" label={t('field.postalCode')} value={profile.postal_code||'—'} />
          </div>
        </article>

        <article className="card pf-card pf-language-card">
          <header className="pf-card-head">
            <span className="pf-card-icon"><Icon name="globe" /></span>
            <div><strong>{t('profile.languageTitle')}</strong><small>{t('profile.languageDescription')}</small></div>
          </header>
          <div className="pf-language-grid" role="radiogroup" aria-label={t('profile.languageTitle')} aria-busy={languageSaving}>
            {(Object.keys(languageNames) as Language[]).map((option)=>{
              const selected=option===currentLanguage;
              return <button key={option} type="button" role="radio" aria-checked={selected} className={`pf-language-choice${selected?' is-selected':''}`} onClick={()=>handleLanguageChoice(option)} disabled={languageSaving}>
                <span className="pf-language-flag" aria-hidden="true"><LanguageFlag language={option}/></span>
                <span className="pf-language-name">{languageNames[option]}</span>
                <span className="pf-language-check" aria-hidden="true">{selected?<Icon name="check"/>:null}</span>
              </button>;
            })}
          </div>
          <small className="pf-language-hint">{t('profile.languageHint')}</small>
        </article>
      </div>
    ):(
      <section className="card pf-card pf-edit-card">
        <header className="pf-edit-head">
          <div className="pf-edit-identity">
            <div className="pf-avatar pf-avatar-sm" aria-hidden="true">{initials}</div>
            <div>
              <span className="eyebrow">{t('profile.personalInformation')}</span>
              <h3>{fullName}</h3>
              <small>{t('profile.emailImmutable')}</small>
            </div>
          </div>
          <button type="button" className="pf-cancel-button" onClick={()=>setEditing(false)} disabled={saving}><Icon name="close" />{t('profile.cancel')}</button>
        </header>
        <form className="modern-form" onSubmit={handleSave}>
          <RequiredLegend label={t('form.requiredLegend')} />
          <div className="form-grid">
            <Field name="first_name" label={t('field.firstName')} defaultValue={profile.first_name} error={fieldErrors.first_name} maxLength={100}/>
            <Field name="last_name" label={t('field.lastName')} defaultValue={profile.last_name} error={fieldErrors.last_name} maxLength={100}/>
            <Field name="middle_name" label={t('field.middleName')} required={false} defaultValue={profile.middle_name||''} error={fieldErrors.middle_name}/>
            <label htmlFor="profile-email">{t('field.email')}<input id="profile-email" type="email" value={profile.email} disabled readOnly/></label>
            <label>{t('field.preferredLanguage')}<Select name="preferred_language" defaultValue={isLanguage(profile.preferred_language)?profile.preferred_language:'es'} options={(Object.keys(languageNames) as Language[]).map((option)=>({ value: option, label: languageNames[option] }))} /></label>
            <Field name="phone_e164" label={t('field.phone')} type="tel" required={false} defaultValue={profile.phone_e164||''} error={fieldErrors.phone_e164} autoComplete="tel"/>
            <Field name="date_of_birth" label={t('field.birthDate')} type="date" required={false} defaultValue={profile.date_of_birth||''} error={fieldErrors.date_of_birth} max={new Date().toISOString().slice(0,10)}/>
            <label className={fieldErrors.residence_country_code ? 'field-error' : undefined}>{t('field.residenceCountry')}<CountrySelect name="residence_country_code" defaultValue={(profile.residence_country_code as any)||'RU'} error={fieldErrors.residence_country_code} />{fieldErrors.residence_country_code && <small className="field-error-message" id="residence_country_code-error" role="alert">{fieldErrors.residence_country_code}</small>}</label>
            <label className={fieldErrors.nationality_country_code ? 'field-error' : undefined}>{t('field.nationality')}<CountrySelect name="nationality_country_code" defaultValue={(profile.nationality_country_code as any)||'CU'} error={fieldErrors.nationality_country_code} />{fieldErrors.nationality_country_code && <small className="field-error-message" id="nationality_country_code-error" role="alert">{fieldErrors.nationality_country_code}</small>}</label>
            <Field name="address_line" label={t('field.address')} required={false} defaultValue={profile.address_line||''} error={fieldErrors.address_line}/>
            <Field name="city" label={t('field.city')} required={false} defaultValue={profile.city||''} error={fieldErrors.city}/>
            <Field name="postal_code" label={t('field.postalCode')} required={false} defaultValue={profile.postal_code||''} error={fieldErrors.postal_code}/>
          </div>
          <div className="form-actions">
            <button type="button" className="secondary" onClick={()=>setEditing(false)} disabled={saving}>{t('profile.cancel')}</button>
            <button type="submit" disabled={saving}>{saving?t('common.saving'):<><Icon name="check"/>{t('common.saveChanges')}</>}</button>
          </div>
        </form>
      </section>
    )}
  </div>;
}

function SecurityPanel({ userId, run }: { userId: string; run: (action: () => Promise<void>) => Promise<void> }) {
  const t = useT();
  const [status, setStatus] = useState<SecurityStatus | null>(null);
  const [sessions, setSessions] = useState<UserSession[]>([]);
  const [notice, setNotice] = useState('');
  const [noticeType, setNoticeType] = useState<'success' | 'error' | 'info'>('info');
  const [busy, setBusy] = useState(false);
  const [setup, setSetup] = useState<TwoFactorSetup | null>(null);
  const [qrDataUrl, setQrDataUrl] = useState('');
  const [confirmCode, setConfirmCode] = useState('');
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const [showDisable, setShowDisable] = useState(false);

  const refreshSessions = async () => { try { const r = await api.sessions(userId); setSessions(r.sessions); } catch { setSessions([]); } };
  const refresh = () => run(async () => { const [s] = await Promise.all([api.securityStatus(userId), refreshSessions()]); setStatus(s); });
  useEffect(() => { void refresh(); }, [userId]);
  useEffect(() => {
    if (!setup?.otpauth_uri) { setQrDataUrl(''); return; }
    void QRCode.toDataURL(setup.otpauth_uri, { width: 220, margin: 1 }).then(setQrDataUrl).catch(() => setQrDataUrl(''));
  }, [setup?.otpauth_uri]);

  const act = async (fn: () => Promise<void>) => {
    setBusy(true); setNotice('');
    try { await fn(); }
    catch (e) { setNotice((e as Error).message); setNoticeType('error'); }
    finally { setBusy(false); }
  };

  if (!status) return <section className="card"><p className="muted">{t('common.loading')}</p></section>;

  return <div className="feature-view">
    <div className="view-heading"><div><span className="eyebrow">{t('nav.security')}</span><h2>{t('security.title')}</h2><p className="muted">{t('security.description')}</p></div><span className={`status-pill ${status.two_factor_enabled ? 'status-success' : 'status-warning'}`}><Icon name="shield" /> {status.two_factor_enabled ? t('security.twoFactorEnabled') : t('security.twoFactorDisabled')}</span></div>
    {notice && <div className={`notice-box notice-${noticeType}`} role="status"><Icon name={noticeType === 'error' ? 'alert-circle' : 'check'} /><strong>{notice}</strong></div>}
    {recoveryCodes.length > 0 && <section className="card"><div className="section-heading"><div><span className="eyebrow">2FA</span><h3>{t('security.recoveryCodes')}</h3></div></div><p className="muted">{t('security.recoveryCodesHint')}</p><div className="form-grid" style={{ gridTemplateColumns: 'repeat(auto-fit,minmax(140px,1fr))', marginTop: 12 }}>{recoveryCodes.map(c => <code key={c} style={{ padding: '8px 10px', borderRadius: 8, border: '1px solid var(--border, #e2e8f0)', textAlign: 'center' }}>{c}</code>)}</div><div className="form-actions"><button type="button" className="secondary" onClick={() => setRecoveryCodes([])}>OK</button></div></section>}

    <section className="card">
      <div className="section-heading"><div><span className="eyebrow">{t('security.password')}</span><h3>{t('security.changePassword')}</h3></div><span className="section-icon"><Icon name="lock" /></span></div>
      {!status.password_change_available ? <p className="muted">{t('security.oidcPasswordNote')}</p> : <form className="modern-form" onSubmit={(e) => {
        e.preventDefault(); const d = new FormData(e.currentTarget); const current = String(d.get('current_password') || ''); const next = String(d.get('new_password') || '');
        void act(async () => { await api.changePassword(userId, current, next); (e.target as HTMLFormElement).reset(); setNotice(t('security.passwordChanged')); setNoticeType('success'); });
      }}><div className="form-grid"><Field name="current_password" label={t('security.currentPassword')} type="password" autoComplete="current-password" /><Field name="new_password" label={t('security.newPassword')} type="password" placeholder="••••••••••••" autoComplete="new-password" /></div><div className="form-actions"><button disabled={busy}>{t('security.changePassword')}</button></div></form>}
    </section>

    <section className="card">
      <div className="section-heading"><div><span className="eyebrow">2FA</span><h3>{t('security.twoFactor')}</h3></div><span className="section-icon"><Icon name="shield" /></span></div>
      {!status.two_factor_enabled ? <>
        {!setup ? <div className="form-actions"><button disabled={busy} onClick={() => void act(async () => { setSetup(await api.twoFactorSetup(userId)); setConfirmCode(''); setNotice(''); })}>{t('security.enable2fa')}</button></div>
          : <div><p className="muted">{t('security.setup2faHint')}</p>{qrDataUrl && <img src={qrDataUrl} alt="2FA QR" width={220} height={220} style={{ borderRadius: 12, background: '#fff', padding: 8 }} />}<p><small>{t('security.manualKey')}: <code style={{ wordBreak: 'break-all' }}>{setup.secret}</code></small></p>
            <form className="modern-form" onSubmit={(e) => { e.preventDefault(); void act(async () => { const res = await api.twoFactorConfirm(userId, confirmCode); setRecoveryCodes(res.recovery_codes); setSetup(null); setConfirmCode(''); setNotice(t('security.twoFactorEnabled')); setNoticeType('success'); await refresh(); }); }}><div className="form-grid"><Field name="code" label={t('auth.twoFactorCode')} value={confirmCode} onChange={(e) => setConfirmCode((e.target as HTMLInputElement).value)} inputMode="numeric" placeholder="123456" autoComplete="one-time-code" maxLength={8} /></div><div className="form-actions"><button type="button" className="secondary" onClick={() => setSetup(null)}>{t('common.cancel')}</button><button disabled={busy || confirmCode.trim().length < 6}>{t('security.confirm2fa')}</button></div></form></div>}
      </> : <>
        {!showDisable ? <div className="form-actions"><button className="secondary" disabled={busy} onClick={() => setShowDisable(true)}>{t('security.disable2fa')}</button></div>
          : <form className="modern-form" onSubmit={(e) => {
            e.preventDefault(); const d = new FormData(e.currentTarget); const password = String(d.get('password') || ''); const code = String(d.get('code') || '');
            void act(async () => { await api.twoFactorDisable(userId, password, code); setShowDisable(false); setNotice(t('security.twoFactorDisabled')); setNoticeType('success'); await refresh(); });
          }}><p className="muted">{t('security.disableHint')}</p><div className="form-grid"><Field name="password" label={t('security.currentPassword')} type="password" autoComplete="current-password" /><Field name="code" label={t('auth.twoFactorCode')} inputMode="text" placeholder="123456 / XXXXX-XXXXX" autoComplete="one-time-code" /></div><div className="form-actions"><button type="button" className="secondary" onClick={() => setShowDisable(false)}>{t('common.cancel')}</button><button disabled={busy}>{t('security.disable2fa')}</button></div></form>}
      </>}
    </section>

    <section className="card">
      <div className="section-heading"><div><span className="eyebrow">{t('security.sessions')}</span><h3>{t('security.sessions')}</h3></div><span className="section-icon"><Icon name="shield" /></span></div>
      <p className="muted">{t('security.sessionsHint')}</p>
      {sessions.length === 0 ? <p className="muted">{t('security.noSessions')}</p> : <div className="document-list" style={{ marginTop: 12 }}>
        {sessions.map((s) => <div className="document-item" key={s.id} style={{ alignItems: 'flex-start' }}>
          <span className="document-icon"><Icon name="lock" /></span>
          <div style={{ flex: 1, minWidth: 0 }}>
            <strong style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
              <span style={{ overflow: 'hidden', textOverflow: 'ellipsis' }}>{s.user_agent || 'Unknown device'}</span>
              {s.current && <span className="status-pill status-success">{t('security.currentSession')}</span>}
              {s.revoked_at && <span className="status-pill status-warning">{t('security.revoked')}</span>}
            </strong>
            <small style={{ display: 'block', color: 'var(--text-muted, #64748b)' }}>
              {[s.ip_address, s.last_seen_at ? `last seen ${s.last_seen_at}` : null, s.created_at ? `created ${s.created_at}` : null].filter(Boolean).join(' · ')}
            </small>
          </div>
          {!s.revoked_at && !s.current && <button type="button" className="secondary" disabled={busy} onClick={() => void act(async () => { await api.revokeSession(userId, s.id); setNotice(t('security.sessionRevoked')); setNoticeType('success'); await refreshSessions(); })}>{t('security.revokeSession')}</button>}
        </div>)}
      </div>}
    </section>
  </div>;
}

function KycPanel({userId,run}:{userId:string;run:(action:()=>Promise<void>)=>Promise<void>}){
  const t = useT();
 const [kyc,setKyc]=useState<any>(null);const refresh=()=>run(async()=>setKyc(await api.kyc(userId)));useEffect(()=>{refresh();},[userId]);
 const hasIdentity=Boolean(kyc?.documents?.some((d:any)=>d.document_type==='identity'));const hasAddress=Boolean(kyc?.documents?.some((d:any)=>d.document_type==='address'));const limit=kyc?.daily_limit;
 return <div className="feature-view"><div className="view-heading"><div><span className="eyebrow">{t('kyc.accountProtection')}</span><h2>{t('kyc.title')}</h2><p className="muted">{t('kyc.description')}</p></div><span className="status-pill status-info"><Icon name="shield"/> KYC</span></div>
 {limit?.limited&&<div className="notice-box notice-info" role="status"><Icon name="info"/><strong>{t('toast.dailyLimit')}</strong><span>{` · ${limit.used} / ${limit.limit} RUB utilizados hoy`}</span></div>}
 <section className="card kyc-card"><div className={`kyc-status-banner ${kyc?.status||'pending'}`}><span className="kyc-shield"><Icon name="shield"/></span><div><small>{t('kyc.verificationStatus')}</small><strong>{kyc?.status||t('common.loading')}</strong><p>{kyc?.review_reason||t('kyc.uploadPrompt')}</p></div><StatusBadge status={kyc?.status||'pending'}/></div>
 <div className="kyc-checklist"><div className={hasIdentity?'kyc-check complete':'kyc-check'}><Icon name={hasIdentity?'check':'receipt'}/><span><strong>{t('kyc.identityDocument')}</strong><small>{hasIdentity?t('kyc.documentReceived'):t('kyc.pendingUpload')}</small></span></div><div className={hasAddress?'kyc-check complete':'kyc-check'}><Icon name={hasAddress?'check':'location'}/><span><strong>{t('kyc.addressProof')}</strong><small>{hasAddress?t('kyc.documentReceived'):t('kyc.pendingUpload')}</small></span></div></div>
 <form className="modern-form kyc-upload" onSubmit={e=>{e.preventDefault();const form=e.currentTarget;const d=new FormData(form);const file=d.get('file') as File;void run(async()=>{if(!file||!file.size)throw new Error(t('kyc.selectFile'));if(file.size>5*1024*1024)throw new Error(t('kyc.fileTooLarge'));const mime=(file.type||'').toLowerCase();if(mime&&!['application/pdf','image/jpeg','image/png'].includes(mime))throw new Error(t('kyc.fileTypeNotAllowed'));try{await api.uploadKycDocument(userId,file,String(d.get('document_type')));}catch(error){const key=kycUploadErrorKey((error as Error).message);throw new Error(key?t(key):(error as Error).message);}setKyc(await api.kyc(userId));form.reset();notifySuccess(t('toast.kycDocumentUploaded'));});}}><RequiredLegend label={t('form.requiredLegend')} /><div className="form-grid"><label htmlFor="kyc-document-type">{t('kyc.documentType')}<RequiredMark/><Select id="kyc-document-type" name="document_type" required options={[{ value: 'identity', label: t('kyc.identityDocument') }, { value: 'address', label: t('kyc.addressProof') }, { value: 'selfie', label: t('kyc.selfieOptional') }]} /></label><label htmlFor="kyc-file">{t('kyc.fileTypes')}<RequiredMark/><input id="kyc-file" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required aria-required="true"/></label></div><button><Icon name="plus"/> {t('kyc.uploadDocument')}</button></form>
 <h3 className="subsection-title">{t('kyc.submittedDocuments')}</h3>{!kyc?.documents?.length?<p className="muted">{t('kyc.noDocuments')}</p>:<div className="document-list">{kyc.documents.map((d:any)=><div className="document-item" key={d.public_id}><span className="document-icon"><Icon name="receipt"/></span><div><strong>{d.document_type}</strong><small>{d.original_name} · {(d.file_size/1024).toFixed(0)} KB</small></div><StatusBadge status={d.status||'received'}/></div>)}</div>}
 <div className="form-actions"><button disabled={!hasIdentity||!hasAddress||['approved','pending_review'].includes(kyc?.status)} onClick={()=>void run(async()=>{await api.submitKyc(userId);setKyc(await api.kyc(userId));notifySuccess(t('toast.kycSubmitted'));})}>{t('kyc.submitForReview')}</button></div><p className="secure-note"><Icon name="lock"/> {t('kyc.secureStorage')}</p></section></div>;
}
function Summary({ userId, isAdmin, setView, run }: { userId: string; isAdmin: boolean; setView: (view: View) => void; run: (action: () => Promise<void>) => Promise<void> }) {
  const t = useT();
  const locale = localeFor(useLanguage());
  const [remittances, setRemittances] = useState<Remittance[]>([]);
  const [platformSummary, setPlatformSummary] = useState<AdminSummary | null>(null);
  useEffect(() => {
    if (isAdmin) {
      void run(async () => setPlatformSummary(await api.adminSummary(userId)));
      return;
    }
    void run(async () => setRemittances(await api.remittances(userId)));
  }, [userId, isAdmin]);
  const completed = remittances.filter(item => item.status === 'completed').length;
  const pending = remittances.filter(item => !['completed','cancelled','rejected'].includes(item.status)).length;
  const recent = [...remittances].slice(0, 5);
  const attentionItems = remittances.filter((item) => item.status === 'awaiting_payment');
  // Los administradores ven agregados de toda la plataforma; el resto de
  // usuarios conserva el resumen de sus propias operaciones.
  const formatAmount = (amount: string): string =>
    Number(amount).toLocaleString(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  // Una tarjeta por importe y divisa: RUB y CUP nunca comparten tarjeta.
  const amountCards = (items: Array<{ currency: string; amount: string }>, label: string, hint: string): Array<{ label: string; value: string; hint: string }> =>
    items.length === 0
      ? [{ label, value: '—', hint }]
      : items.map((item) => ({ label: `${label} · ${item.currency}`, value: formatAmount(item.amount), hint }));
  const totals = platformSummary?.totals;
  const adminKpis: Array<{ label: string; value: string | number; hint: string; icon: string; amount?: boolean }> = totals ? [
    { label: t('admin.users'), value: totals.total_users, hint: `${t('dashboard.activeUsers')}: ${totals.active_users}`, icon: 'users' },
    { label: t('nav.remittances'), value: totals.total_remittances, hint: `${t('dashboard.quotes')}: ${totals.total_quotes}`, icon: 'history' },
    { label: t('common.completed'), value: totals.completed_remittances, hint: `${t('common.inProgress')}: ${totals.pending_remittances}`, icon: 'check' },
    ...amountCards(platformSummary?.amounts.sent ?? [], t('dashboard.sentAmount'), t('dashboard.platformPayments')).map((card) => ({ ...card, icon: 'send', amount: true })),
  ] : [];
  const adminGroups: Array<{ id: string; title: string; icon: string; metrics: Array<{ label: string; value: string | number; hint: string }> }> = totals ? [
    { id: 'users', title: t('dashboard.groupUsers'), icon: 'users', metrics: [
      { label: t('dashboard.customers'), value: totals.customer_users, hint: `${t('dashboard.managers')}: ${totals.manager_users}` },
      { label: t('nav.beneficiaries'), value: totals.total_beneficiaries, hint: t('dashboard.platformUsers') },
    ] },
    { id: 'operations', title: t('dashboard.groupOperations'), icon: 'transfer', metrics: [
      { label: t('dashboard.deposits'), value: totals.total_deposits, hint: `${t('dashboard.confirmedDeposits')}: ${totals.confirmed_deposits}` },
      { label: t('dashboard.payouts'), value: totals.total_payouts, hint: `${t('dashboard.paidPayouts')}: ${totals.paid_payouts}` },
    ] },
    { id: 'finance', title: t('dashboard.groupFinance'), icon: 'wallet', metrics: [
      ...amountCards(platformSummary?.amounts.received ?? [], t('dashboard.receivedAmount'), t('dashboard.platformPayments')),
      ...amountCards(platformSummary?.amounts.fees ?? [], t('dashboard.fees'), t('dashboard.platformPayments')),
    ] },
    { id: 'compliance', title: t('dashboard.groupCompliance'), icon: 'shield', metrics: [
      { label: t('admin.kycReview'), value: totals.total_kyc_cases, hint: `${t('dashboard.pendingKycCases')}: ${totals.pending_kyc_cases}` },
      { label: t('dashboard.kycDocuments'), value: totals.total_kyc_documents, hint: `${t('status.approved')}: ${totals.approved_kyc_cases}` },
      { label: t('dashboard.complianceChecks'), value: totals.total_compliance_checks, hint: t('admin.compliance') },
      { label: t('dashboard.reconciliationCases'), value: totals.total_reconciliation_cases, hint: `${t('dashboard.openReconciliationCases')}: ${totals.open_reconciliation_cases}` },
    ] },
    { id: 'system', title: t('dashboard.groupSystem'), icon: 'settings', metrics: [
      { label: t('nav.notifications'), value: totals.total_notifications, hint: `${t('dashboard.unreadNotifications')}: ${totals.unread_notifications}` },
      { label: t('nav.accounting'), value: totals.total_accounting_postings, hint: `${t('dashboard.reviewFlags')}: ${totals.total_review_flags}` },
      { label: t('admin.tabAudit'), value: totals.total_audit_logs, hint: t('admin.operationsPerformed') },
      { label: t('dashboard.fundingMethods'), value: totals.active_funding_methods, hint: `${t('dashboard.fundingAccounts')}: ${totals.active_funding_accounts}` },
      { label: t('dashboard.bankConnections'), value: totals.active_bank_connections, hint: t('dashboard.platformSystem') },
    ] },
  ] : [];
  return <div className="dashboard-view">
    <div className="view-heading"><div>
      <span className="eyebrow">{t(isAdmin ? 'dashboard.platformActivity' : 'dashboard.activity')}</span>
      <h2>{t(isAdmin ? 'dashboard.platformTitle' : 'dashboard.title')}</h2>
      <p className="muted">{t(isAdmin ? 'dashboard.platformDescription' : 'dashboard.description')}</p>
    </div>{isAdmin
      ? <span className="status-pill status-info"><Icon name="shield" /> {t('dashboard.platformScope')}</span>
      : <span className="status-pill status-success"><Icon name="shield" /> {t('dashboard.accountActive')}</span>}</div>
    {isAdmin ? (!platformSummary ? <p className="muted">{t('common.loading')}</p> : <>
      <section className="adm-hero" aria-label={t('dashboard.executiveSummary')}>
        <div className="adm-hero-head">
          <div className="adm-hero-title"><strong>{t('dashboard.executiveSummary')}</strong></div>
          <span className="adm-hero-badge"><Icon name="shield" /> {t('dashboard.platformScope')}</span>
        </div>
        <div className="adm-kpis">{adminKpis.map((kpi) => <article className={kpi.amount ? 'adm-kpi adm-kpi-amount' : 'adm-kpi'} key={kpi.label}>
          <span>{kpi.label}</span><strong>{kpi.value}</strong><small><Icon name={kpi.icon} /> {kpi.hint}</small>
        </article>)}</div>
      </section>
      {(() => {
        const adminAttention: Array<{icon:string; title:string; hint:string; actionLabel:string; onClick:()=>void}> = [];
        if (totals && totals.pending_kyc_cases > 0) adminAttention.push({icon:'shield', title: `${t('dashboard.pendingKycCases')}: ${totals.pending_kyc_cases}`, hint: t('admin.kycReview'), actionLabel: t('dashboard.openAdmin'), onClick: ()=>setView('admin')});
        if (totals && totals.open_reconciliation_cases > 0) adminAttention.push({icon:'alert-circle', title: `${t('dashboard.openReconciliationCases')}: ${totals.open_reconciliation_cases}`, hint: t('nav.accounting'), actionLabel: t('dashboard.openAccounting'), onClick: ()=>setView('accounting')});
        if (totals && (totals.total_review_flags ?? 0) > 0) adminAttention.push({icon:'alert-circle', title: `${t('dashboard.reviewFlags')}: ${totals.total_review_flags}`, hint: t('nav.accounting'), actionLabel: t('dashboard.openAccounting'), onClick: ()=>setView('accounting')});
        if (totals && totals.pending_remittances > 0) adminAttention.push({icon:'clock', title: `${t('common.inProgress')}: ${totals.pending_remittances}`, hint: t('nav.remittances'), actionLabel: t('dashboard.openAdmin'), onClick: ()=>setView('admin')});
        if (adminAttention.length === 0) return null;
        return <section className="card dashboard-attention"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.attention')}</span><h2>{t('dashboard.attention')}</h2><p className="muted">{t('dashboard.attentionDescription')}</p></div><span className="count-chip">{adminAttention.length}</span></div><div className="activity-list">{adminAttention.map((item, idx) => <div className="activity-item" key={idx}><span className="activity-symbol"><Icon name={item.icon}/></span><div className="activity-main"><strong>{item.title}</strong><small>{item.hint}</small></div><button className="secondary compact-button" type="button" onClick={item.onClick}>{item.actionLabel}</button></div>)}</div></section>;
      })()}
      <div className="adm-groups">{adminGroups.map((group) => <section className="adm-group" key={group.id}>
        <header className="adm-group-head">
          <span className="adm-group-icon"><Icon name={group.icon} /></span>
          <div><strong>{group.title}</strong><small>{group.metrics.length} {t('dashboard.groupMetrics')}</small></div>
        </header>
        <div className="adm-group-grid">{group.metrics.map((metric) => <article className="adm-metric" key={metric.label}>
          <span>{metric.label}</span><strong>{metric.value}</strong><small>{metric.hint}</small>
        </article>)}</div>
      </section>)}</div>
      <section className="card dashboard-actions"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.quickAccess')}</span><h2>{t('dashboard.whatNext')}</h2></div></div><div className="action-grid">
        <button className="action-tile" onClick={() => setView('admin')}><span className="action-icon"><Icon name="settings"/></span><strong>{t('dashboard.openAdmin')}</strong><small>{t('dashboard.openAdminDescription')}</small><span className="action-arrow">→</span></button>
        <button className="action-tile" onClick={() => setView('accounting')}><span className="action-icon action-green"><Icon name="receipt"/></span><strong>{t('dashboard.openAccounting')}</strong><small>{t('dashboard.openAccountingDescription')}</small><span className="action-arrow">→</span></button>
        <button className="action-tile" onClick={() => setView('notifications')}><span className="action-icon action-coral"><Icon name="bell"/></span><strong>{t('dashboard.openNotifications')}</strong><small>{t('dashboard.openNotificationsDescription')}</small><span className="action-arrow">→</span></button>
      </div></section>
      <section className="card recent-activity"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.platformPayments')}</span><h2>{t('admin.transferredByDirection')}</h2></div></div>
        <div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.direction')}</th><th>{t('admin.operations')}</th><th>{t('admin.sent')}</th><th>{t('admin.received')}</th></tr></thead><tbody>
          {platformSummary.directions.map((item) => <tr key={`${item.direction}-${item.currency}`}><td data-label={t('admin.direction')}>{t('direction.'+item.direction) === 'direction.'+item.direction ? item.direction : t('direction.'+item.direction)}</td><td data-label={t('admin.operations')}>{item.operations}</td><td data-label={t('admin.sent')}>{item.sent_amount} {item.currency}</td><td data-label={t('admin.received')}>{item.received_amount} {item.receive_currency}</td></tr>)}
          {platformSummary.directions.length === 0 && <tr><td colSpan={4}><em>{t('dashboard.platformNoOperations')}</em></td></tr>}
        </tbody></table></div>
        <h3>{t('admin.amountsByStatus')}</h3>
        <div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.status')}</th><th>{t('admin.operations')}</th><th>{t('admin.amountInFlow')}</th></tr></thead><tbody>
          {platformSummary.statuses.map((item) => <tr key={`${item.status}-${item.currency}`}><td data-label={t('admin.status')}>{t('status.'+item.status) === 'status.'+item.status ? item.status : t('status.'+item.status)}</td><td data-label={t('admin.operations')}>{item.operations}</td><td data-label={t('admin.amountInFlow')}>{item.send_amount} {item.currency}</td></tr>)}
          {platformSummary.statuses.length === 0 && <tr><td colSpan={3}><em>{t('dashboard.platformNoOperations')}</em></td></tr>}
        </tbody></table></div>
      </section>
      <section className="card recent-activity"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.recentActivity')}</span><h2>{t('dashboard.platformActivityTitle')}</h2></div><button className="text-button" onClick={() => setView('admin')}>{t('common.viewAll')} <span>→</span></button></div>
        {platformSummary.recent_operations.length === 0
          ? <div className="empty-state"><span className="empty-icon"><Icon name="receipt"/></span><strong>{t('dashboard.noOperations')}</strong><p>{t('dashboard.platformNoOperations')}</p></div>
          : <div className="activity-list">{platformSummary.recent_operations.map((item) => <div className="activity-item" key={item.public_id}><span className="activity-symbol"><Icon name="transfer"/></span><div className="activity-main"><strong>{item.reference}</strong><small>{item.customer_name || item.customer_email} · {item.created_at ? new Date(item.created_at).toLocaleString(locale) : 'Fecha no disponible'}</small></div><div className="activity-amount"><strong>{item.send_amount} {item.send_currency}</strong><small>→ {item.receive_amount} {item.receive_currency}</small></div><StatusBadge status={item.status}/></div>)}</div>}
      </section>
    </>) : <>
      <section className="card dashboard-attention"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.attention')}</span><h2>{t('dashboard.attention')}</h2><p className="muted">{t('dashboard.attentionDescription')}</p></div>{attentionItems.length > 0 && <span className="count-chip">{attentionItems.length}</span>}</div>
        {attentionItems.length === 0
          ? <div className="empty-state"><span className="empty-icon"><Icon name="check"/></span><strong>{t('dashboard.attentionEmpty')}</strong></div>
          : <div className="activity-list">{attentionItems.slice(0, 5).map((item) => <div className="activity-item" key={item.public_id}><span className="activity-symbol"><Icon name="clock"/></span><div className="activity-main"><strong>{item.reference}</strong><small>{t('dashboard.attentionPayHint')}</small></div><div className="activity-amount"><strong>{item.send_amount} {item.send_currency}</strong><small>→ {item.receive_amount} {item.receive_currency}</small></div><button className="secondary compact-button" type="button" onClick={() => setView('remittances')}>{t('dashboard.attentionPay')}</button></div>)}</div>}
      </section>
      <div className="dashboard-stats">
        <article className="metric-card metric-primary"><span>{t('dashboard.remittancesCreated')}</span><strong>{remittances.length}</strong><small><Icon name="receipt" /> {t('dashboard.operationsRegistered')}</small></article>
        <article className="metric-card"><span>{t('common.completed')}</span><strong>{completed}</strong><small className="metric-positive"><Icon name="check" /> {t('dashboard.deliveriesCompleted')}</small></article>
        <article className="metric-card"><span>{t('common.inProgress')}</span><strong>{pending}</strong><small><Icon name="clock" /> {t('dashboard.needTracking')}</small></article>
      </div>
      <section className="card dashboard-actions"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.quickAccess')}</span><h2>{t('dashboard.whatNext')}</h2></div></div><div className="action-grid">
        <button className="action-tile" onClick={() => setView('quote')}><span className="action-icon"><Icon name="send"/></span><strong>{t('nav.quote')}</strong><small>{t('dashboard.quoteDescription')}</small><span className="action-arrow">→</span></button>
        <button className="action-tile" onClick={() => setView('beneficiaries')}><span className="action-icon action-green"><Icon name="users"/></span><strong>{t('dashboard.manageBeneficiaries')}</strong><small>{t('dashboard.beneficiariesDescription')}</small><span className="action-arrow">→</span></button>
        <button className="action-tile" onClick={() => setView('remittances')}><span className="action-icon action-coral"><Icon name="history"/></span><strong>{t('dashboard.trackRemittances')}</strong><small>{t('dashboard.trackingDescription')}</small><span className="action-arrow">→</span></button>
      </div></section>
      <section className="card recent-activity"><div className="section-heading"><div><span className="eyebrow">{t('dashboard.recentActivity')}</span><h2>{t('dashboard.latestOperations')}</h2></div><button className="text-button" onClick={() => setView('remittances')}>{t('common.viewAll')} <span>→</span></button></div>
        {recent.length===0?<div className="empty-state"><span className="empty-icon"><Icon name="receipt"/></span><strong>{t('dashboard.noOperations')}</strong><p>{t('dashboard.noOperationsDescription')}</p><button onClick={() => setView('quote')}>{t('dashboard.createFirstQuote')}</button></div>:<div className="activity-list">{recent.map(item=><div className="activity-item" key={item.public_id}><span className="activity-symbol"><Icon name="transfer"/></span><div className="activity-main"><strong>{item.reference}</strong><small>{item.created_at ? new Date(item.created_at).toLocaleString(locale) : 'Fecha no disponible'}</small></div><div className="activity-amount"><strong>{item.send_amount} {item.send_currency}</strong><small>→ {item.receive_amount} {item.receive_currency}</small></div><StatusBadge status={item.status}/></div>)}</div>}
      </section>
    </>}
  </div>;
}
function Beneficiaries({ userId, run }: { userId: string; run: (action: () => Promise<void>) => Promise<void> }) {
  const t = useT();
 const [items,setItems]=useState<Beneficiary[]>([]); const [method,setMethod]=useState('cash_pickup'); const [editing,setEditing]=useState<Beneficiary|null>(null); const [fieldErrors,setFieldErrors]=useState<Record<string,string>>({}); const [benefCountry,setBenefCountry]=useState<'CU'|'RU'>('CU'); const [benefProvider,setBenefProvider]=useState('');
 const refresh=()=>run(async()=>setItems(await api.beneficiaries(userId))); useEffect(()=>{refresh();},[userId]); useEffect(()=>{const handler=(event:Event)=>{const detail=(event as CustomEvent<{field:string;message:string}>).detail;setFieldErrors((current)=>({...current,[detail.field]:detail.message}));};window.addEventListener('sederg:beneficiary-field-error',handler);return()=>window.removeEventListener('sederg:beneficiary-field-error',handler);},[]);
 const submit=(event:FormEvent<HTMLFormElement>)=>{event.preventDefault();const form=event.currentTarget;const d=new FormData(form);const phone=String(d.get('phone_e164')||'').replace(/\D/g,'');const account=String(d.get('payout_account_number')||'').replace(/\D/g,'');const card=String(d.get('payout_card_number')||'').replace(/\D/g,'');const provider=String(d.get('payout_provider')||'').trim();const errors:Record<string,string>={};if(phone.length<8||phone.length>15)errors.phone_e164='Introduce un teléfono internacional válido (entre 8 y 15 dígitos).';if(method==='bank_account'&&!provider)errors.payout_provider='Indica el banco o proveedor de la cuenta.';if(method==='bank_account'&&(!editing||account)&&(account.length<6||account.length>34))errors.payout_account_number='La cuenta debe contener entre 6 y 34 dígitos.';if(method==='card_transfer'&&(!editing||card)&&!isValidCardNumber(card))errors.payout_card_number='Introduce un número de tarjeta válido (12–19 dígitos y checksum correcto).';setFieldErrors(errors);if(Object.keys(errors).length)return;void run(async()=>{const body={country_code:d.get('country'),first_name:d.get('first_name'),last_name:d.get('last_name'),phone_e164:phone ? '+' + phone : '',email:d.get('email'),payout_method_code:method,payout_provider:provider||undefined,payout_account_number:account||undefined,payout_card_number:card||undefined};if(editing){await api.updateBeneficiary(userId,editing.public_id,body);notifySuccess(t('toast.beneficiaryUpdated'));}else{await api.createBeneficiary(userId,body);notifySuccess(t('toast.beneficiaryCreated'));}setEditing(null);setMethod('cash_pickup');setFieldErrors({});setBenefCountry('CU');setBenefProvider('');form.reset();await refresh();});};
 const [pendingDelete,setPendingDelete]=useState<Beneficiary|null>(null);
 const remove=(item:Beneficiary)=>setPendingDelete(item);
 const confirmDelete=()=>{if(!pendingDelete)return;const target=pendingDelete;setPendingDelete(null);void run(async()=>{await api.deleteBeneficiary(userId,target.public_id);notifySuccess(t('toast.beneficiaryDeleted'));await refresh();});};
 return <div className="feature-view"><div className="view-heading"><div><span className="eyebrow">{t('beneficiaries.eyebrow')}</span><h2>{t('nav.beneficiaries')}</h2><p className="muted">{t('beneficiaries.description')}</p></div><span className="count-chip">{items.length} {t('common.registered')}</span></div>
 <div className="beneficiary-layout"><section className="card form-card"><div className="section-heading"><div><span className="eyebrow">{editing?t('common.updateData'):t('beneficiaries.newRecipient')}</span><h3>{editing?t('beneficiaries.edit'):t('beneficiaries.add')}</h3></div><span className="section-icon"><Icon name="user"/></span></div><p className="muted">{t('beneficiaries.editSecurity')}</p><form className="modern-form" key={editing?.public_id ?? 'new-beneficiary'} onSubmit={submit}><RequiredLegend label={t('form.requiredLegend')} /><div className="form-grid"><Field name="first_name" label={t('field.firstName')} defaultValue={editing?.first_name}/><Field name="last_name" label={t('field.lastName')} defaultValue={editing?.last_name}/><Field name="phone_e164" label={t('field.phone')} type="tel" mask="phone" error={fieldErrors.phone_e164} placeholder="+7 999 123-45-67 / +53 5 123 4567" defaultValue={editing?.phone_e164??''} required={false}/><Field name="email" label={t('field.email')} type="email" defaultValue={editing?.email??''} required={false}/><label>{t('field.country')}<RequiredMark/><CountrySelect name="country" value={benefCountry} onChange={(c: 'CU' | 'RU')=>{setBenefCountry(c);setBenefProvider('');}} required /></label><label>{t('field.payoutMethod')}<RequiredMark/><Select name="payout_method_code" value={method} onChange={setMethod} required options={paymentMethods.map(m=>({ value: m.code, label: t('payout.'+m.code) }))} /></label></div>
 <div className="conditional-fields"><label>{t('field.bankProvider')}{method==='bank_account'&&<RequiredMark/>}{method==='bank_account' ? <BankSelect banks={BANKS_BY_COUNTRY[benefCountry]} value={benefProvider} valueKey="name" name="payout_provider" onChange={(val)=>setBenefProvider(val)} placeholder={t('quote.selectBank')} allowEmptyOption emptyLabel={t('quote.selectBank')} error={fieldErrors.payout_provider} /> : <input name="payout_provider" value={benefProvider} onChange={e=>setBenefProvider(e.target.value)} placeholder={t('field.bankProvider')} />}{fieldErrors.payout_provider && method!=='bank_account' && <span className="field-error-message" role="alert">{fieldErrors.payout_provider}</span>}{fieldErrors.payout_provider && method==='bank_account' && <span className="field-error-message" role="alert">{fieldErrors.payout_provider}</span>}</label><Field name="payout_account_number" label={t('field.accountNumberKeep')} error={fieldErrors.payout_account_number} mask="account" placeholder="0000 0000 0000 0000" inputMode="numeric" pattern="[0-9 ]{6,34}" required={method==='bank_account'&&!editing}/><Field name="payout_card_number" label={t('field.cardNumberKeep')} error={fieldErrors.payout_card_number} mask="card" placeholder="0000 0000 0000 0000" inputMode="numeric" pattern="[0-9 ]{12,19}" required={method==='card_transfer'&&!editing}/></div><p className="muted">{t('beneficiaries.payoutHelp')}</p><p className="secure-note"><Icon name="lock"/> {t('beneficiaries.encryptedData')}</p><div className="form-actions"><button>{editing?t('common.saveChanges'):t('beneficiaries.save')}</button>{editing&&<button type="button" className="secondary" onClick={()=>{setEditing(null);setMethod('cash_pickup');setBenefCountry('CU');setBenefProvider('');setFieldErrors({});}}>{t('common.cancel')}</button>}</div></form></section>
 <section className="card beneficiary-list-card"><div className="section-heading"><div><span className="eyebrow">{t('beneficiaries.addressBook')}</span><h3>{t('beneficiaries.registeredPeople')}</h3></div><span className="section-icon"><Icon name="users"/></span></div>{items.length===0?<div className="empty-state"><span className="empty-icon"><Icon name="users"/></span><strong>{t('beneficiaries.empty')}</strong><p>{t('beneficiaries.emptyDescription')}</p></div>:<div className="beneficiary-list">{items.map(item=><article className="beneficiary-item" key={item.public_id}><div className="beneficiary-avatar">{(item.first_name?.[0]||'B').toUpperCase()}{(item.last_name?.[0]||'')[0]?.toUpperCase()}</div><div className="beneficiary-info"><strong>{item.first_name} {item.last_name}</strong><span><Icon name="globe"/> {item.country_code==='CU'?t('country.cuba'):t('country.russia')} · {item.phone_e164||item.email||t('common.noContact')}</span><small>{t('payout.'+item.payout_method_code)} {item.payout_provider??''} {item.payout_account_last4?'· '+t('beneficiaries.accountInline')+item.payout_account_last4:''} {item.payout_card_last4?'· '+t('beneficiaries.cardInline')+item.payout_card_last4:''}</small></div><div className="beneficiary-actions"><StatusBadge status={item.status}/><button className="secondary compact-button" type="button" onClick={()=>{setEditing(item);setMethod(item.payout_method_code);setBenefCountry((item.country_code as 'CU'|'RU')||'CU');setBenefProvider(item.payout_provider||'');setFieldErrors({});}}><Icon name="edit"/> {t('common.edit')}</button><button className="secondary compact-button danger" type="button" onClick={()=>remove(item)}><Icon name="delete"/> {t('common.delete')}</button></div></article>)}</div>}</section></div>
 {pendingDelete&&<Modal onClose={()=>setPendingDelete(null)} labelledBy="delete-beneficiary-title"><div className="section-heading details-modal-heading"><div><span className="eyebrow">{t('common.confirm')}</span><h2 id="delete-beneficiary-title">{t('toast.deleteBeneficiaryTitle')}</h2></div><button type="button" className="secondary compact-button" onClick={()=>setPendingDelete(null)}>{t('common.close')}</button></div><p className="muted">{t('toast.deleteBeneficiaryHint')} <strong>{pendingDelete.first_name} {pendingDelete.last_name}</strong>.</p><div className="form-actions"><button type="button" className="danger" onClick={confirmDelete}>{t('common.delete')}</button><button type="button" className="secondary" onClick={()=>setPendingDelete(null)}>{t('common.cancel')}</button></div></Modal>}
 </div>;
}
function CountryFlag({ country, className = '' }: { country: 'CU' | 'RU'; className?: string }) {
  const t = useT();
  if (country === 'RU') {
    return <svg className={className} viewBox="0 0 30 20" role="img" aria-label={t('country.flagRu')} xmlns="http://www.w3.org/2000/svg">
      <rect width="30" height="20" rx="2" fill="#fff" />
      <path d="M0 6.67h30v6.66H0z" fill="#0039A6" />
      <path d="M0 13.33h30V20H0z" fill="#D52B1E" />
    </svg>;
  }
  return <svg className={className} viewBox="0 0 30 20" role="img" aria-label={t('country.flagCu')} xmlns="http://www.w3.org/2000/svg">
    <rect width="30" height="20" rx="2" fill="#fff" />
    <path d="M0 0h30v4H0zM0 8h30v4H0zM0 16h30v4H0z" fill="#002A8F" />
    <path d="M0 0 15 10 0 20z" fill="#CF142B" />
    <path d="m5.1 6.8 1.1 2.3 2.5.3-1.8 1.7.5 2.5-2.3-1.2-2.2 1.2.4-2.5-1.8-1.7 2.5-.3z" fill="#fff" />
  </svg>;
}

const COUNTRIES: { code: 'CU' | 'RU'; name: string; flag: string }[] = [
  { code: 'CU', name: 'Cuba', flag: `${import.meta.env.BASE_URL}assets/sederg-pay/flags/cuba.svg` },
  { code: 'RU', name: 'Rusia', flag: `${import.meta.env.BASE_URL}assets/sederg-pay/flags/russia.svg` },
];

function CountrySelect({
  value,
  defaultValue,
  onChange,
  name,
  error,
  placeholder,
  required,
}: {
  value?: 'CU' | 'RU' | string;
  defaultValue?: 'CU' | 'RU' | string;
  onChange?: (value: 'CU' | 'RU') => void;
  name?: string;
  error?: string;
  placeholder?: string;
  required?: boolean;
}) {
  const [open, setOpen] = useState(false);
  const [internal, setInternal] = useState<'CU' | 'RU' | string>((defaultValue ?? 'CU') as 'CU' | 'RU');
  const current = (value !== undefined ? value : internal) as 'CU' | 'RU';
  const ref = useRef<HTMLDivElement | null>(null);
  const selected = COUNTRIES.find((c) => c.code === current);
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false); };
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('mousedown', onDoc); document.removeEventListener('keydown', onKey); };
  }, [open]);
  const select = (code: 'CU' | 'RU') => {
    if (value === undefined) setInternal(code);
    onChange?.(code);
    setOpen(false);
  };
  const onTriggerKey = (e: ReactKeyboardEvent<HTMLButtonElement>) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setOpen((o) => !o); }
    if (!open) return;
    const list = COUNTRIES;
    const cur = list.findIndex((c) => c.code === current);
    if (e.key === 'ArrowDown') { e.preventDefault(); select(list[(cur + 1) % list.length].code); setOpen(true); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); select(list[(cur - 1 + list.length) % list.length].code); setOpen(true); }
    else if (e.key === 'Home') { e.preventDefault(); select(list[0].code); }
    else if (e.key === 'End') { e.preventDefault(); select(list[list.length - 1].code); }
  };
  return <div className={`bank-select country-select${open ? ' open' : ''}${error ? ' has-error' : ''}`} ref={ref}>
    {name && <input type="hidden" name={name} value={current} />}
    <button type="button" className="bank-select-trigger" role="combobox" aria-haspopup="listbox" aria-expanded={open} aria-required={required || undefined} aria-controls={name ? `${name}-listbox` : undefined} onKeyDown={onTriggerKey} onClick={() => setOpen((o) => !o)}>
      {selected ? <><img className="country-flag-icon" src={selected.flag} alt="" /><span className="bank-select-label">{selected.name}</span></> : <span className="bank-select-placeholder">{placeholder || 'Selecciona un país'}</span>}
      <span className="bank-select-caret" aria-hidden="true"><svg viewBox="0 0 24 24" width="14" height="14"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" /></svg></span>
    </button>
    {open && <div className="bank-select-list" id={name ? `${name}-listbox` : undefined} role="listbox">
      {COUNTRIES.map((c) => {
        const isSel = c.code === current;
        return <button key={c.code} type="button" role="option" aria-selected={isSel} className={`bank-select-option${isSel ? ' selected' : ''}`} onClick={() => select(c.code)}>
          <img className="country-flag-icon" src={c.flag} alt="" /><span className="bank-select-label">{c.name}</span>
        </button>;
      })}
    </div>}
  </div>;
}

function QuotePanel({ userId, run, onGoToRemittances }: { userId: string; run: (action: () => Promise<void>) => Promise<void>; onGoToRemittances: () => void }) {
  const t = useT();
  const locale = localeFor(useLanguage());
  const [step, setStep] = useState(0);
  const [quote, setQuote] = useState<Quote | null>(null);
  const [created, setCreated] = useState<Remittance | null>(null);
  const [beneficiaries, setBeneficiaries] = useState<Beneficiary[]>([]);
  const [method, setMethod] = useState('cash_pickup');
  const [beneficiaryId, setBeneficiaryId] = useState('');
  const [missingDetails, setMissingDetails] = useState(false);
  const [pendingAmount, setPendingAmount] = useState('');
  const [accountNumber, setAccountNumber] = useState('');
  const [cardNumber, setCardNumber] = useState('');
  const [bankProvider, setBankProvider] = useState('');
  const [modalErrors, setModalErrors] = useState<Record<string, string>>({});
  const [direction, setDirection] = useState<'RU-CU'|'CU-RU'>('RU-CU');
  const [feeMode, setFeeMode] = useState<'add_to_send'|'deduct_from_receive'>('add_to_send');
  const [amount, setAmount] = useState('15000.00');
  const [wizardError, setWizardError] = useState('');
  useEffect(() => { void run(async () => setBeneficiaries(await api.beneficiaries(userId))); }, [userId]);
  useEffect(() => {
    const handler = (event: Event) => {
      const detail = (event as CustomEvent<{field:string;message:string}>).detail;
      const key = detail.field === 'payout_provider' ? 'bank_provider' : detail.field === 'payout_account_number' ? 'account_number' : detail.field === 'payout_card_number' ? 'card_number' : detail.field;
      setModalErrors(current => ({...current,[key]:detail.message}));
    };
    window.addEventListener('sederg:beneficiary-field-error', handler);
    return () => window.removeEventListener('sederg:beneficiary-field-error', handler);
  }, []);
  const sourceCountry = direction === 'RU-CU' ? 'RU' : 'CU';
  const destinationCountry = direction === 'RU-CU' ? 'CU' : 'RU';
  const sendCurrency = direction === 'RU-CU' ? 'RUB' : 'CUP';
  const receiveCurrency = direction === 'RU-CU' ? 'CUP' : 'RUB';
  const matchingBeneficiaries = beneficiaries.filter(item => item.country_code === destinationCountry);
  const selectedBeneficiary = beneficiaries.find(item => item.public_id === beneficiaryId);
  useEffect(() => {
    if (selectedBeneficiary && selectedBeneficiary.country_code === destinationCountry) setMethod(selectedBeneficiary.payout_method_code);
    else if (!beneficiaryId && matchingBeneficiaries.length) setBeneficiaryId(matchingBeneficiaries[0].public_id);
  }, [beneficiaries, beneficiaryId, destinationCountry]);
  const calculateQuote = async (value: string) => {
    if (!beneficiaryId || !selectedBeneficiary) throw new Error(t('quote.errSelectBeneficiary'));
    if (!/^\d+(?:[.,]\d{1,2})?$/.test(value) || Number(value.replace(',', '.')) <= 0) throw new Error(t('quote.errAmount'));
    const needsBank = method === 'bank_account' && !selectedBeneficiary.payout_account_last4;
    const needsCard = method === 'card_transfer' && !selectedBeneficiary.payout_card_last4;
    if (needsBank || needsCard) {
      setPendingAmount(value);
      setMissingDetails(true);
      return false;
    }
    const result = await api.quote(userId, {
      source_country_code: sourceCountry,
      destination_country_code: destinationCountry,
      send_amount: value.replace(',', '.'),
      send_currency: sendCurrency,
      receive_currency: receiveCurrency,
      payout_method_code: method,
      fee_mode: feeMode,
      beneficiary_public_id: beneficiaryId,
    });
    setQuote(result);
    return true;
  };
  const goNext = () => {
    setWizardError('');
    if (step === 0) {
      if (!beneficiaryId || !selectedBeneficiary) { setWizardError('Selecciona un beneficiario del país de destino.'); return; }
      setStep(1);
    } else if (step === 1) {
      void run(async () => { if (await calculateQuote(amount)) setStep(2); });
    } else if (step === 2) {
      if (!quote) { setWizardError('Calcula primero una cotización actualizada.'); return; }
      setStep(3);
    }
  };
  const stepLabels = [t('wizard.stepDestination'),t('wizard.stepAmount'),t('wizard.stepDelivery'),t('wizard.stepConfirm')];
  return <div className="feature-view">
    <div className="view-heading"><div><span className="eyebrow">{t('quote.route')}</span><h2>{t('nav.quote')}</h2><p className="muted">{t('quote.description')}</p></div><span className="status-pill status-info"><Icon name="shield"/> {t('quote.transparent')}</span></div>
    <section className="card remittance-wizard">
      <div className="wizard-progress" role="list" aria-label={t('wizard.progress')}>
        {stepLabels.map((label,index)=><div key={label} className={index===step?'wizard-step active':index<step?'wizard-step completed':'wizard-step'} aria-current={index===step?'step':undefined}><span>{index<step?'✓':index+1}</span><small>{label}</small></div>)}
      </div>
      <div className="wizard-heading"><div><span className="eyebrow">{t('wizard.stepLabel')} {step+1} {t('wizard.of')} 4</span><h3>{[t('wizard.headingDestination'),t('wizard.headingAmount'),t('wizard.headingDelivery'),t('wizard.headingConfirm')][step]}</h3><p className="muted">{[t('wizard.leadDestination'),t('wizard.leadAmount'),t('wizard.leadDelivery'),t('wizard.leadConfirm')][step]}</p></div></div>
      {step===0 && <form className="wizard-panel modern-form" noValidate onSubmit={(e)=>{e.preventDefault();goNext();}}>
        <label>{t('quote.direction')}<RequiredMark/><Select value={direction} required onChange={value=>{setDirection(value as 'RU-CU'|'CU-RU');setBeneficiaryId('');setQuote(null);setWizardError('');}} options={[{ value: 'RU-CU', label: '🇷🇺 Rusia → 🇨🇺 Cuba' }, { value: 'CU-RU', label: '🇨🇺 Cuba → 🇷🇺 Rusia' }]} /></label>
        <label>{t('field.beneficiary')}<RequiredMark/><Select value={beneficiaryId} required onChange={value=>{setBeneficiaryId(value);setQuote(null);}} options={[{ value: '', label: t('quote.selectBeneficiary') }, ...matchingBeneficiaries.map(item=>({ value: item.public_id, label: `${item.first_name} ${item.last_name} · ${item.phone_e164||item.email||item.country_code}` }))]} /></label>
        {matchingBeneficiaries.length===0 && <div className="alert">{t('quote.noMatchingBeneficiary')}</div>}
        <label>{t('quote.deliveryMethod')}<RequiredMark/><Select value={method} required onChange={value=>{setMethod(value);setQuote(null);}} options={paymentMethods.map(item=>({ value: item.code, label: t('payout.'+item.code) }))} /></label>
        <div className="quote-note"><Icon name="info"/> {t('quote.deliveryMethodHint')}</div>
      </form>}
      {step===1 && <form className="wizard-panel modern-form" noValidate onSubmit={(e)=>{e.preventDefault();goNext();}}>
        <div className="wizard-route-chip"><CountryFlag country={sourceCountry}/><strong>{sendCurrency}</strong><span>→</span><CountryFlag country={destinationCountry}/><strong>{receiveCurrency}</strong></div>
        <div className="amount-input-wrap"><Field name="wizard_amount" label={t('quote.sendAmount')} value={amount} onChange={(event:ChangeEvent<HTMLInputElement>)=>{setAmount(event.target.value);setQuote(null);}} inputMode="decimal" autoComplete="off"/><span>{sendCurrency}</span></div>
        <label>{t('quote.feeMode')}<RequiredMark/><Select value={feeMode} required onChange={value=>{setFeeMode(value as 'add_to_send'|'deduct_from_receive');setQuote(null);}} options={[{ value: 'add_to_send', label: t('quote.feeAdd') }, { value: 'deduct_from_receive', label: t('quote.feeDeduct') }]} /></label>
        <div className="quote-note"><Icon name="info"/> {t('quote.rateNote')}</div>
      </form>}
      {step===2 && quote && <div className="wizard-panel">
        <div className="wizard-recipient"><span className="beneficiary-avatar">{selectedBeneficiary?.first_name?.[0]}{selectedBeneficiary?.last_name?.[0]}</span><div><strong>{selectedBeneficiary?.first_name} {selectedBeneficiary?.last_name}</strong><small>{destinationCountry==='CU'?t('country.cuba'):t('country.russia')} · {selectedBeneficiary?.phone_e164||selectedBeneficiary?.email||t('quote.contactSaved')}</small></div><span className="status-pill status-success">{t('quote.selectedBeneficiary')}</span></div>
        <div className="wizard-delivery-card"><span className="section-icon"><Icon name="transfer"/></span><div><strong>{t('payout.'+method)}</strong><small>{t('quote.savedDeliveryNote')}</small></div><button type="button" className="text-button" onClick={()=>setStep(0)}>{t('quote.change')}</button></div>
        <div className="quote-amounts wizard-amounts"><div className="quote-total quote-total-receive"><span>{t('quote.beneficiaryReceives')}</span><strong>{quote.receive_amount} <small>{quote.receive_currency}</small></strong></div><div className="quote-total quote-total-pay"><span>{t('quote.totalToPay')}</span><strong>{quote.total_debit_amount} <small>{quote.send_currency}</small></strong><small>{quote.fee_mode==='deduct_from_receive'?t('quote.feeDeductNote'):t('quote.feeAddNote')}</small></div></div>
        <div className="quote-breakdown"><div><span>{t('quote.amountSent')}</span><strong>{quote.send_amount} {quote.send_currency}</strong></div><div><span>{t('quote.exchangeRate')}</span><strong>{quote.exchange_rate} {quote.receive_currency} / {quote.send_currency}</strong></div><div><span>{t('quote.fee')}</span><strong>{quote.fee_amount} {quote.fee_currency||(quote.fee_mode==='deduct_from_receive'?quote.receive_currency:quote.send_currency)}</strong></div><div><span>{t('quote.rateSource')}</span><strong>{quote.exchange_rate_source}</strong></div><div><span>{t('quote.validity')}</span><strong>{quote.exchange_rate_effective_date}</strong></div><div><span>{t('quote.expires')}</span><strong>{new Date(quote.expires_at).toLocaleString(locale)}</strong></div></div>
        {quote.limits && <div className="quote-breakdown quote-limits"><div><span>{t('quote.limitsTitle')}</span><strong>{quote.limits.minimum}–{quote.limits.maximum} RUB</strong></div><div><span>{t('quote.limitsEvaluated')}</span><strong>{quote.limits.evaluated_amount} RUB</strong></div></div>}
        <p className="muted">{t('quote.recalcHint')}</p>
      </div>}
      {step===3 && quote && <div className="wizard-panel">
        <div className="wizard-confirm-banner"><Icon name="shield"/><div><strong>{t('quote.reviewBeforeConfirm')}</strong><small>{t('quote.notCreatedYet')}</small></div></div>
        <div className="wizard-confirm-grid"><div><small>{t('quote.directionLabel')}</small><strong>{direction==='RU-CU'?'🇷🇺 ':'🇨🇺 '}{t(direction==='RU-CU'?'quote.directionRuCu':'quote.directionCuRu')}</strong></div><div><small>{t('quote.beneficiaryLabel')}</small><strong>{selectedBeneficiary?.first_name} {selectedBeneficiary?.last_name}</strong></div><div><small>{t('quote.deliveryMethodLabel')}</small><strong>{t('payout.'+method)}</strong></div><div><small>{t('quote.feeModeLabel')}</small><strong>{quote.fee_mode==='deduct_from_receive'?t('quote.feeDeducted'):t('quote.feeAdded')}</strong></div></div>
        <div className="quote-amounts wizard-amounts"><div className="quote-total quote-total-receive"><span>{t('quote.beneficiaryReceives')}</span><strong>{quote.receive_amount} <small>{quote.receive_currency}</small></strong></div><div className="quote-total quote-total-pay"><span>{t('quote.totalToPay')}</span><strong>{quote.total_debit_amount} <small>{quote.send_currency}</small></strong></div></div>
        <div className="quote-breakdown"><div><span>{t('quote.fee')}</span><strong>{quote.fee_amount} {quote.fee_currency||quote.send_currency}</strong></div><div><span>{t('quote.exchangeRate')}</span><strong>{quote.exchange_rate}</strong></div><div><span>{t('quote.expires')}</span><strong>{new Date(quote.expires_at).toLocaleString(locale)}</strong></div></div>
        {quote.limits && <div className="quote-breakdown quote-limits"><div><span>{t('quote.limitsTitle')}</span><strong>{quote.limits.minimum}–{quote.limits.maximum} RUB</strong></div><div><span>{t('quote.limitsEvaluated')}</span><strong>{quote.limits.evaluated_amount} RUB</strong></div></div>}
      </div>}
      {wizardError && <p className="field-error-message wizard-error" role="alert">{wizardError}</p>}
      <div className="wizard-actions">
        <button type="button" className="secondary" disabled={step===0} onClick={()=>{setWizardError('');setStep(current=>Math.max(0,current-1));}}>{t('common.back')||'Atrás'}</button>
        {step<3 ? <button type="button" disabled={step===0&&!beneficiaryId} onClick={goNext}>{step===1?t('wizard.calcAndContinue'):t('wizard.continue')} <span aria-hidden="true">→</span></button> :
          <button type="button" disabled={!quote} onClick={()=>void run(async()=>{if(!quote) return;const remittance=await api.createRemittance(userId,{quote_public_id:quote.public_id,beneficiary_public_id:beneficiaryId});setCreated(remittance);setQuote(null);setStep(0);notifySuccess(t('payment.createdTitle'));})}>{t('wizard.confirmCreate')} <span aria-hidden="true">✓</span></button>}
      </div>
    </section>
    <aside className="quote-side wizard-side"><div className="quote-side-head"><span className="eyebrow">{t('quote.yourTransfer')}</span><h3>{sendCurrency} <span>→</span> {receiveCurrency}</h3><p>{t(direction==='RU-CU'?'quote.directionRuCu':'quote.directionCuRu')}</p></div><div className="quote-side-route"><span className="flag-bubble"><CountryFlag country={sourceCountry}/></span><div><strong>{sourceCountry==='RU'?t('country.russia'):t('country.cuba')}</strong><small>{t('quote.origin')}</small></div><span className="route-line"/><span className="flag-bubble"><CountryFlag country={destinationCountry}/></span><div><strong>{destinationCountry==='RU'?t('country.russia'):t('country.cuba')}</strong><small>{t('quote.destination')}</small></div></div>{quote&&<div className="wizard-side-amount"><small>{t('quote.beneficiaryReceivesSide')}</small><strong>{quote.receive_amount} {quote.receive_currency}</strong><small>{t('quote.totalToPay')}</small><strong>{quote.total_debit_amount} {quote.send_currency}</strong></div>}<div className="quote-side-foot"><Icon name="lock"/> {t('quote.protectedData')}</div></aside>
    {missingDetails && <Modal onClose={()=>setMissingDetails(false)} labelledBy="missing-payout-title"><div className="section-heading details-modal-heading"><div><span className="eyebrow">{t('quote.beneficiaryData')}</span><h3 id="missing-payout-title">{t('quote.completeDeliveryData')}</h3></div><button type="button" className="secondary compact-button" onClick={()=>setMissingDetails(false)}>{t('common.close')}</button></div><p className="muted">{t('quote.completeDeliveryHelp')}</p><form className="modern-form" onSubmit={event=>{event.preventDefault();const errors:Record<string,string>={};if(method==='bank_account'&&!bankProvider.trim())errors.bank_provider=t('quote.errBank');if(method==='bank_account'&&accountNumber.replace(/\D/g,'').length<6)errors.account_number=t('quote.errAccount');if(method==='card_transfer'&&!isValidCardNumber(cardNumber))errors.card_number=t('quote.errCard');setModalErrors(errors);if(Object.keys(errors).length)return;void run(async()=>{const selected=beneficiaries.find(item=>item.public_id===beneficiaryId);if(!selected)throw new Error(t('quote.errBeneficiary'));await api.updateBeneficiary(userId,selected.public_id,{country_code:selected.country_code,first_name:selected.first_name,last_name:selected.last_name,phone_e164:selected.phone_e164,email:selected.email,payout_method_code:method,payout_provider:method==='bank_account'?bankProvider:selected.payout_provider,...(method==='bank_account'?{payout_account_number:accountNumber.replace(/\D/g,'')}:{payout_card_number:cardNumber.replace(/\D/g,'')})});setBeneficiaries(await api.beneficiaries(userId));setMissingDetails(false);const result=await api.quote(userId,{source_country_code:sourceCountry,destination_country_code:destinationCountry,send_amount:pendingAmount.replace(',', '.'),send_currency:sendCurrency,receive_currency:receiveCurrency,payout_method_code:method,fee_mode:feeMode,beneficiary_public_id:beneficiaryId});setQuote(result);setStep(2);setAccountNumber('');setCardNumber('');});}}><div className="form-grid">{method==='bank_account'&&<><label>{t('field.bankProvider')}<RequiredMark/><BankSelect banks={BANKS_BY_COUNTRY[destinationCountry]} value={bankProvider} valueKey="name" name="bank_provider" onChange={(val)=>setBankProvider(val)} placeholder={t('quote.selectBank')} allowEmptyOption emptyLabel={t('quote.selectBank')} error={modalErrors.bank_provider} />{modalErrors.bank_provider && <span className="field-error-message" role="alert">{modalErrors.bank_provider}</span>}</label><Field name="account_number" label={t('field.accountNumberKeep')} error={modalErrors.account_number} value={accountNumber} mask="account" placeholder="0000 0000 0000 0000" onChange={(event:ChangeEvent<HTMLInputElement>)=>setAccountNumber(event.target.value)} inputMode="numeric" pattern="[0-9 ]{6,34}"/></>}{method==='card_transfer'&&<Field name="card_number" label={t('field.cardNumberKeep')} error={modalErrors.card_number} value={cardNumber} mask="card" placeholder="0000 0000 0000 0000" onChange={(event:ChangeEvent<HTMLInputElement>)=>setCardNumber(event.target.value)} inputMode="numeric" pattern="[0-9 ]{12,19}"/>}</div><div className="form-actions"><button disabled={method==='bank_account'?!accountNumber||!bankProvider:!cardNumber}>{t('quote.saveAndContinue')}</button><button type="button" className="secondary" onClick={()=>setMissingDetails(false)}>{t('common.cancel')}</button></div></form></Modal>}
    {created&&<PaymentFlowModal
      userId={userId}
      remittance={created}
      run={run}
      justCreated
      onClose={()=>{setCreated(null);onGoToRemittances();}}
    />}
  </div>;
}
function Remittances({ userId, run }: { userId: string; run: (action: () => Promise<void>) => Promise<void> }) {
  const t = useT();
  const locale = localeFor(useLanguage());
  const [items, setItems] = useState<Remittance[]>([]);
  const [selected, setSelected] = useState<RemittanceDetail | null>(null);
  const [filter,setFilter]=useState('all');
  const [payingFor,setPayingFor]=useState<Remittance|null>(null);
  const refresh = () => run(async () => setItems(await api.remittances(userId)));
  useEffect(() => { refresh(); }, [userId]);
  const visible=items.filter(item=>filter==='all'||(filter==='active'&&!['completed','cancelled','rejected'].includes(item.status))||(filter==='completed'&&item.status==='completed'));
  const startPayment = (item:Remittance) => setPayingFor(item);
  return <div className="feature-view"><div className="view-heading"><div><span className="eyebrow">{t('remittances.eyebrow')}</span><h2>{t('nav.remittances')}</h2><p className="muted">{t('remittances.description')}</p></div><span className="count-chip">{items.length} {t('common.operations')}</span></div>
  <section className="card remittances-card"><div className="filter-tabs" role="group" aria-label={t('remittances.filter')}>{[['all',t('common.all')],['active',t('common.inProgress')],['completed',t('common.completed')]].map(([value,label])=><button key={value} className={filter===value?'filter-tab active':'filter-tab'} onClick={()=>setFilter(value)}>{label}</button>)}</div>
  {visible.length===0?<div className="empty-state"><span className="empty-icon"><Icon name="history"/></span><strong>{t('remittances.empty')}</strong><p>{t('remittances.emptyDescription')}</p></div>:<div className="remittance-list">{visible.map(item=><article className="remittance-item" key={item.public_id}><span className="remittance-icon"><Icon name="transfer"/></span><div className="remittance-main"><strong>{item.reference}</strong><small>{item.created_at?new Date(item.created_at).toLocaleString(locale):t('remittances.dateUnavailable')}</small><span>{item.send_amount} {item.send_currency} <b>→</b> {item.receive_amount} {item.receive_currency}</span></div><div className="remittance-status"><StatusBadge status={item.status}/><button className="text-button" onClick={() => void run(async () => setSelected(await api.remittance(userId, item.public_id)))}>{t('common.viewDetails')} <span>→</span></button></div>
  <div className="remittance-operations">{item.status === 'awaiting_payment' && (item.deposit_public_id ? <button className="secondary compact-button" onClick={() => void run(async () => setSelected(await api.remittance(userId, item.public_id)))}>{t('remittances.viewPaymentOrder')}</button> : <button className="secondary compact-button" onClick={() => startPayment(item)}>{t('remittances.registerDeposit')}</button>)}{item.status === 'liquidity_review' && <span className="muted">{t('remittances.pendingLiquidityReview')}</span>}{item.status === 'approved' && <span className="muted">{t('remittances.pendingAdminExecution')}</span>}</div></article>)}</div>}</section>
  {payingFor && <PaymentFlowModal
    userId={userId}
    remittance={payingFor}
    run={run}
    onClose={()=>setPayingFor(null)}
    onCompleted={()=>{void refresh();}}
  />}
  {selected && <RemittanceDetails detail={selected} userId={userId} onClose={() => setSelected(null)} onReported={async () => { setSelected(await api.remittance(userId, selected.public_id)); refresh(); }} />}
  </div>;
}
function fundingMethodLabel(method: FundingMethod): string {
  if (method.code === 'ru_yookassa_sbp') return 'СБП · QR YooKassa';
  if (method.code === 'ru_yookassa_card') return 'Tarjeta bancaria · YooKassa';
  if (method.code === 'ru_sbp_qr') return 'SBP C2B · QR dinámico de sandbox';
  if (method.code === 'ru_sbp_c2p') return 'SBP C2P · QR persona a persona (sandbox)';
  if (method.method_type === 'instant_qr') return 'QR dinámico de sandbox';
  return 'Transferencia bancaria';
}

/**
 * Ventana flotante de pago. Se abre al crear la remesa (y desde "Registrar
 * depósito"): elige el método, crea la orden y, según el método, abre la
 * pasarela alojada o muestra el QR/referencia sin salir de la aplicación.
 */
function PaymentFlowModal({
  userId, remittance, run, onClose, onCompleted, justCreated = false,
}: {
  userId: string;
  remittance: Remittance;
  run: (action: () => Promise<void>) => Promise<void>;
  onClose: () => void;
  onCompleted?: () => void;
  justCreated?: boolean;
}) {
  const t = useT();
  const [methods, setMethods] = useState<FundingMethod[]>([]);
  const [loading, setLoading] = useState(false);
  const [detail, setDetail] = useState<RemittanceDetail | null>(null);
  const blockedByLiquidity = remittance.status === 'liquidity_review';

  useEffect(() => {
    const previousOverflow = document.body.style.overflow;
    const previouslyFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    document.body.style.overflow = 'hidden';
    const handleKeyDown = (event: KeyboardEvent) => { if (event.key === 'Escape') onClose(); };
    document.addEventListener('keydown', handleKeyDown);
    return () => {
      document.body.style.overflow = previousOverflow;
      document.removeEventListener('keydown', handleKeyDown);
      previouslyFocused?.focus();
    };
  }, [onClose]);

  const country = remittance.send_currency.toUpperCase() === 'CUP' ? 'CU' : 'RU';
  useEffect(() => {
    let cancelled = false;
    if (blockedByLiquidity) {
      setMethods([]);
      setLoading(false);
      return () => { cancelled = true; };
    }
    setLoading(true);
    void run(async () => {
      const result = await api.fundingMethods(userId, country, remittance.direction);
      if (!cancelled) setMethods(result.methods);
    }).finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [userId, country, remittance.direction, remittance.public_id, blockedByLiquidity]);

  const selectMethod = (method: FundingMethod) => {
    void run(async () => {
      try {
        const instruction = await api.deposit(userId, remittance.public_id, method.code);
        if (instruction.confirmation_url) {
          // Tarjeta alojada: YooKassa devuelve al SPA con el deposit opaco.
          window.location.assign(instruction.confirmation_url);
          return;
        }
      } catch (error) {
        if (!(error instanceof ApiError && error.status === 409)) throw error;
        notify(t('payment.orderExists'), 'info');
      }
      const fresh = await api.remittance(userId, remittance.public_id);
      setDetail(fresh);
      onCompleted?.();
    });
  };

  const titleId = justCreated ? 'payment-created-title' : 'funding-method-title';
  return <div className="details-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose(); }}>
    <section className="details-modal card" role="dialog" aria-modal="true" aria-labelledby={titleId} onKeyDown={(event) => {
      if (event.key !== 'Tab') return;
      const focusable = Array.from(event.currentTarget.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'));
      if (focusable.length === 0) { event.preventDefault(); return; }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }}>
      <div className="section-heading details-modal-heading">
        <div>
          <span className="eyebrow">{justCreated ? t('payment.createdEyebrow') : t('payment.platformPayment')}</span>
          <h2 id={titleId}>{justCreated ? t('payment.createdTitle') : t('payment.chooseMethod')}</h2>
          <p className="muted">{justCreated ? t('payment.createdMessage') : `${remittance.total_debit_amount ?? remittance.send_amount} ${remittance.send_currency}`}</p>
        </div>
        <button className="secondary compact-button" type="button" autoFocus onClick={onClose}>{t('common.close')}</button>
      </div>
      {justCreated && <div className="wizard-confirm-banner"><Icon name="shield"/><div><strong>{remittance.reference}</strong><small>{remittance.total_debit_amount ?? remittance.send_amount} {remittance.send_currency} · {t('payment.chooseMethod')}</small></div></div>}
      {blockedByLiquidity ? <div className="alert"><Icon name="info"/> {t('payment.liquidityReviewMessage')}</div> : detail ? <div className="payment-flow-instructions">
        <h3>{t('payment.instructions')}</h3>
        <PaymentQr remittance={detail} userId={userId} onReported={async () => { const fresh = await api.remittance(userId, remittance.public_id); setDetail(fresh); onCompleted?.(); }} />
        <div className="form-actions">
          <button type="button" onClick={onClose}>{t('payment.goToRemittances')} <span aria-hidden="true">→</span></button>
        </div>
      </div> : loading ? <p className="muted">{t('payment.loadingMethods')}</p> : methods.length === 0 ? <div className="alert">{t('payment.noMethodsForCurrency')}</div> : <>
        <div className="payment-method-options">{methods.map((method) => <button key={method.code} className="payment-method-option" type="button" onClick={() => selectMethod(method)}>
          <strong>{method.name}</strong>
          <small>{fundingMethodLabel(method)} · {method.provider_code || 'Canal manual'}</small>
          <span>{t('payment.payNow')} →</span>
        </button>)}</div>
        <p className="muted">{t('payment.methodsHelp')}</p>
      </>}
    </section>
  </div>;
}

function CopyIcon() {
  return <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false"><rect x="9" y="9" width="12" height="12" rx="2.5" /><path d="M5 15V5.5A2.5 2.5 0 0 1 7.5 3H17" /></svg>;
}

function PaymentQr({ remittance, userId, onReported }: { remittance: Remittance; userId?: string; onReported?: () => Promise<void> }) {
  const t = useT();
  const language = useLanguage();
  const [src, setSrc] = useState('');
  const [showReport, setShowReport] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [reportError, setReportError] = useState('');
  const instructions = remittance.payment_instructions ?? {};
  const amount = String(instructions.amount ?? remittance.deposit_expected_amount ?? remittance.send_amount ?? '');
  const currency = String(instructions.currency_code ?? remittance.deposit_currency ?? remittance.send_currency ?? '');
  const isTransfermovil = remittance.payment_qr_type === 'transfermovil_etecsa';
  const tmQrFormat = String(instructions.qr_format ?? 'transfermovil_etecsa').trim().toLowerCase();
  const cupAccount = String(instructions.cup_account_number ?? instructions.account_mask ?? '').trim();
  const confirmPhone = String(instructions.confirmation_phone ?? remittance.payee_phone ?? '').trim();
  const [transferNumber, setTransferNumber] = useState(() => String(remittance.deposit_sender_transfer_reference ?? ''));
  const [reportAmount, setReportAmount] = useState(() => String(remittance.deposit_sender_reported_amount ?? amount));
  const [transferDate, setTransferDate] = useState(() => String(remittance.deposit_sender_reported_transfer_date ?? new Date().toISOString().slice(0, 10)));
  const [copiedField, setCopiedField] = useState('');
  const [tmAppWarning, setTmAppWarning] = useState(false);
  useEffect(() => {
    setSrc('');
    const payload = remittance.payment_qr_payload;

    // Para el formato clásico, construir el QR directamente con los valores
    // incluidos en la instantánea del método de pago Cuba (cuenta CUP y móvil).
    if (isTransfermovil && tmQrFormat === 'transfermovil_etecsa') {
      const cuenta = cupAccount.replace(/\D/g, '');
      const movilConfirmacion = confirmPhone.replace(/\D/g, '');
      if (/^\d{16}$/.test(cuenta) && /^(\d{8}|\d{10})$/.test(movilConfirmacion)) {
        void createClassicTransferQrDataUrl({ cuenta, movilConfirmacion })
          .then(setSrc)
          .catch(() => setSrc(''));
        return;
      }
    }

    if (!payload) return;

    // Compatibilidad con depósitos anteriores que solo incluyen el payload.
    if (payload.startsWith('TRANSFERMOVIL_ETECSA,TRANSFERENCIA,')) {
      const [, , cuentaRaw, movilRaw] = payload.split(',');
      const cuenta = cuentaRaw ?? '';
      const movilConfirmacion = movilRaw ?? '';
      if (/^\d{16}$/.test(cuenta) && /^(\d{8}|\d{10})$/.test(movilConfirmacion)) {
        void createClassicTransferQrDataUrl({ cuenta, movilConfirmacion })
          .then(setSrc)
          .catch(() => setSrc(''));
        return;
      }
    }

    void QRCode.toDataURL(payload, { width: 280, margin: 1, color: { dark: '#0B1B33', light: '#FFFFFF' } }).then(setSrc).catch(() => setSrc(''));
  }, [remittance.payment_qr_payload, isTransfermovil, tmQrFormat, cupAccount, confirmPhone]);
  useEffect(() => { if (!remittance.deposit_sender_reported_amount) setReportAmount(amount); }, [amount, remittance.deposit_sender_reported_amount]);
  const confirmationUrl = typeof instructions.confirmation_url === 'string' ? instructions.confirmation_url : '';
  const received = remittance.deposit_status === 'received';
  const senderReported = remittance.deposit_status === 'sender_reported';
  const canReport = isTransfermovil && !received && remittance.status === 'awaiting_payment' && !!remittance.deposit_public_id && !!userId;

  const copyField = async (field: string, value: string) => {
    const text = value.trim();
    if (!text || text === '—') return;
    try {
      await navigator.clipboard.writeText(text);
      setCopiedField(field);
      window.setTimeout(() => setCopiedField((current) => (current === field ? '' : current)), 1800);
    } catch { /* el portapapeles puede estar bloqueado por el navegador */ }
  };

  const submitReport = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!userId || !remittance.deposit_public_id) return;
    setReportError('');
    setSubmitting(true);
    try {
      await api.reportDeposit(userId, remittance.deposit_public_id, {
        transfer_number: transferNumber.trim(),
        amount: reportAmount.trim(),
        transfer_date: transferDate,
      });
      setShowReport(false);
      await onReported?.();
    } catch (err) {
      setReportError(err instanceof Error ? err.message : t('pay.reportFailed'));
    } finally {
      setSubmitting(false);
    }
  };

  const downloadQr = () => {
    if (!src) return;
    const a = document.createElement('a');
    a.href = src;
    a.download = `QR-${remittance.reference}.png`;
    document.body.appendChild(a);
    a.click();
    a.remove();
  };

  const shareQr = async () => {
    if (!src) return;
    try {
      const res = await fetch(src);
      const blob = await res.blob();
      const file = new File([blob], `QR-${remittance.reference}.png`, { type: blob.type || 'image/png' });
      if (navigator.canShare?.({ files: [file] }) && navigator.share) {
        await navigator.share({ files: [file], title: `QR ${remittance.reference}`, text: `QR de pago ${remittance.reference}` });
        return;
      }
    } catch {
      /* fallback a descarga */
    }
    downloadQr();
  };

  if (confirmationUrl) return <div className="payment-panel payment-panel-modern"><div><span className="eyebrow">{t('payment.platformPayment')}</span><h3>{t('payment.transferCreated')}: {remittance.reference}</h3><p>{t('payment.amountToPay')}: <strong>{amount} {currency}</strong></p><p>{t('payment.yookassaRedirect')}</p><div className="form-actions"><a className="button" href={confirmationUrl}>{t('payment.goToPay')}</a></div><p className="muted">{t('payment.pendingRefreshHint')}</p></div></div>;

  const isAndroid = isAndroidDevice();
  const tmProviderRaw = String(instructions.tm_provider_number ?? instructions.numero_proveedor ?? '').trim();
  const tmProviderNumber = /^\d{1,12}$/.test(tmProviderRaw) ? String(Number(tmProviderRaw)) : '';
  const tmAmount = String(amount).trim().replace(',', '.');
  const tmIsCompraEnLinea = tmQrFormat === 'tm_json' || tmQrFormat === 'tm_plain';
  const tmDeepLink = (() => {
    // La apertura del launcher no necesita cuenta ni importe; esos datos ya
    // están en la instrucción y en el QR clásico.
    if (!tmIsCompraEnLinea) return buildTransfermovilOpenIntent();

    // La compra en línea sí requiere todos los campos del deep link oficial.
    if (!/^\d{16}$/.test(cupAccount) || !tmAmount || Number(tmAmount) <= 0 || !tmProviderNumber) return '';
    try {
      return buildTransfermovilDeepLink({
        idTransaccion: cupAccount,
        importe: tmAmount,
        moneda: 'CUP',
        numeroProveedor: tmProviderNumber,
        descripcion: `SEDERG_PAY ${remittance.reference}`,
      });
    } catch {
      return '';
    }
  })();
  const tmDownloadUrl = 'https://www.etecsa.cu/es/aplicaciones/transfermovil';
  const showTmOpenAppButton = instructions.show_open_app_button !== false;

  if (isTransfermovil) return <section className="tm-card" aria-label={t('payment.transfermovilTitle')}>
    <header className="tm-head">
      <div className="tm-brand">
        <span className="tm-logo"><img src={`${import.meta.env.BASE_URL}assets/sederg-pay/apps/transfermovil.png`} alt="Transfermóvil" /></span>
        <div className="tm-brand-text">
          <span className="tm-kicker">{t('payment.tmEyebrow')}</span>
          <h3>{t('payment.transfermovilTitle')}</h3>
        </div>
      </div>
      <div className="tm-amount">
        <small>{t('payment.tmAmountLabel')}</small>
        <strong>{amount} <em>{currency}</em></strong>
      </div>
    </header>
    {received
      ? <div className="tm-received">
          <span className="tm-received-icon"><Icon name="check"/></span>
          <div>
            <strong>{t('payment.transferReceived')}</strong>
            {remittance.deposit_transfer_reference && <small>{remittance.deposit_transfer_reference}</small>}
          </div>
        </div>
      : <>
          {senderReported && <div className="tm-received" role="status">
            <span className="tm-received-icon"><Icon name="clock"/></span>
            <div>
              <strong>{t('payment.reportSentPending')}</strong>
              <small>{t('payment.reportSentHelp')}</small>
              {remittance.deposit_sender_transfer_reference && <small>{t('payment.reportNumber')} {remittance.deposit_sender_transfer_reference} · {remittance.deposit_sender_reported_amount} {currency} · {remittance.deposit_sender_reported_transfer_date}</small>}
            </div>
          </div>}
          <div className="tm-body">
            <div className="tm-info">
              <ol className="tm-steps">
                <li><span>1</span>{t('payment.tmStepScan')}</li>
                <li><span>2</span>{t('payment.tmStepPay')}</li>
                <li><span>3</span>{t('payment.tmStepReport')}</li>
              </ol>
              <div className="tm-fields">
                <button type="button" className={`tm-field${copiedField === 'account' ? ' is-copied' : ''}`} onClick={() => void copyField('account', cupAccount)}>
                  <span className="tm-field-label">{t('payment.cupAccount')}</span>
                  <strong className="tm-field-value">{cupAccount || '—'}</strong>
                  <span className="tm-copy">{copiedField === 'account' ? <><Icon name="check"/>{t('payment.tmCopied')}</> : <><CopyIcon/>{t('payment.tmCopy')}</>}</span>
                </button>
                <button type="button" className={`tm-field${copiedField === 'phone' ? ' is-copied' : ''}`} onClick={() => void copyField('phone', confirmPhone)}>
                  <span className="tm-field-label">{t('payment.confirmationPhone')}</span>
                  <strong className="tm-field-value">{confirmPhone || '—'}</strong>
                  <span className="tm-copy">{copiedField === 'phone' ? <><Icon name="check"/>{t('payment.tmCopied')}</> : <><CopyIcon/>{t('payment.tmCopy')}</>}</span>
                </button>
                <button type="button" className={`tm-field${copiedField === 'reference' ? ' is-copied' : ''}`} onClick={() => void copyField('reference', String(instructions.reference ?? remittance.payment_reference ?? ''))}>
                  <span className="tm-field-label">{t('accounting.reference')}</span>
                  <strong className="tm-field-value">{String(instructions.reference ?? remittance.payment_reference ?? '—')}</strong>
                  <span className="tm-copy">{copiedField === 'reference' ? <><Icon name="check"/>{t('payment.tmCopied')}</> : <><CopyIcon/>{t('payment.tmCopy')}</>}</span>
                </button>
              </div>
              <p className="tm-note"><Icon name="clock"/> {t('payment.waitingTransfer')}</p>
            </div>
            <div className="tm-qr">
              <div className="tm-qr-frame">
                {src ? <img src={src} alt={`QR Transfermóvil ${remittance.reference}`} /> : <span className="tm-qr-loading" aria-hidden="true" />}
              </div>
              <p className="tm-qr-caption">{isAndroid ? t('payment.tmQrHintAndroid') : t('payment.tmQrHint')}</p>
              {src && <div className="tm-qr-actions" style={{ display: 'flex', gap: 8, justifyContent: 'center', marginTop: 10, flexWrap: 'wrap' }}>
                <button type="button" className="secondary compact-button" onClick={downloadQr}><Icon name="download"/> {t('payment.qrDownload')}</button>
                <button type="button" className="secondary compact-button" onClick={() => void shareQr()}><Icon name="share"/> {t('payment.qrShare')}</button>
              </div>}
            </div>
          </div>
          {isAndroid && showTmOpenAppButton && (tmDeepLink
            ? <a className="tm-cta" href={tmDeepLink} onClick={() => { setTmAppWarning(false); window.setTimeout(() => { if (!document.hidden) setTmAppWarning(true); }, 1800); }}>
                <span className="tm-cta-logo"><img src={`${import.meta.env.BASE_URL}assets/sederg-pay/apps/transfermovil.png`} alt="" aria-hidden="true" /></span>
                <span className="tm-cta-text">
                  <strong>{t('payment.tmOpenApp')}</strong>
                  <small>{tmIsCompraEnLinea ? t('payment.tmOpenAppHint') : t('payment.tmOpenTransferAppHint')}</small>
                </span>
                <span className="tm-cta-arrow" aria-hidden="true">→</span>
              </a>
            : <button type="button" className="tm-cta" onClick={() => setTmAppWarning(true)}>
                <span className="tm-cta-logo"><img src={`${import.meta.env.BASE_URL}assets/sederg-pay/apps/transfermovil.png`} alt="" aria-hidden="true" /></span>
                <span className="tm-cta-text">
                  <strong>{t('payment.tmOpenApp')}</strong>
                  <small>{t('payment.tmOpenAppMissingConfig')}</small>
                </span>
                <span className="tm-cta-arrow" aria-hidden="true">→</span>
              </button>)}
          {isAndroid && showTmOpenAppButton && !tmIsCompraEnLinea && <p className="tm-note" style={{ margin: '0 24px 20px' }}>
            <Icon name="info"/>
            <span>{t('payment.tmClassicNoDeepLink')}</span>
          </p>}
          {isAndroid && showTmOpenAppButton && tmAppWarning && <p className="tm-note tm-note-warning" role="status">
            <Icon name="clock"/>
            <span>{!tmDeepLink ? t('payment.tmOpenAppMissingConfigDetail') : t('payment.tmOpenAppNotInstalled')} <a href={tmDownloadUrl} target="_blank" rel="noreferrer noopener">{t('payment.tmDownloadApp')}</a></span>
          </p>}
          {canReport && !showReport && <div className="tm-actions"><button type="button" className="secondary" onClick={() => setShowReport(true)}>{senderReported ? t('payment.updateReport') : t('payment.tmReportCta')}</button></div>}
        </>}
    {canReport && showReport && <form className="tm-form" onSubmit={submitReport}>
      <div className="tm-form-head">
        <span className="tm-form-icon"><Icon name="receipt"/></span>
        <div>
          <h4>{senderReported ? t('payment.updateReportTitle') : t('payment.tmReportTitle')}</h4>
          <p>{senderReported ? t('payment.updateReportHelp') : t('payment.tmReportHelp')}</p>
        </div>
      </div>
      <RequiredLegend label={t('form.requiredLegend')} /><div className="tm-form-grid">
        <label>{t('payment.tmTransferNumber')}<RequiredMark/><input value={transferNumber} onChange={e => setTransferNumber(e.target.value)} required aria-required="true" maxLength={120} placeholder={t('payment.tmTransferNumberPlaceholder')} autoComplete="off" /></label>
        <label>{t('payment.tmTransferAmount')} ({currency})<RequiredMark/><input value={reportAmount} onChange={e => setReportAmount(e.target.value)} required aria-required="true" inputMode="decimal" placeholder={amount} autoComplete="off" /></label>
        <label>{t('payment.tmTransferDate')}<RequiredMark/><DatePicker language={language} value={transferDate} onChange={setTransferDate} required max={new Date().toISOString().slice(0, 10)} /></label>
      </div>
      {reportError && <p className="field-error-message" role="alert">{reportError}</p>}
      <div className="tm-form-actions">
        <button type="submit" disabled={submitting}>{submitting ? t('payment.tmSending') : (senderReported ? t('payment.updateReport') : t('payment.tmSubmitReport'))}</button>
        <button type="button" className="secondary" disabled={submitting} onClick={() => { setShowReport(false); setReportError(''); }}>{t('common.cancel')}</button>
      </div>
    </form>}
  </section>;

  return <div className="payment-panel payment-panel-modern"><div><span className="eyebrow">{t('payment.platformPayment')}</span><h3>{t('payment.transferCreated')}: {remittance.reference}</h3><p>{t('payment.transfer')} <strong>{amount} {currency}</strong></p><div className="payment-bank-details"><p><span>{t('pay.bank')}</span><strong>{instructions.bank_name ?? '—'}</strong></p><p><span>{t('pay.holder')}</span><strong>{instructions.account_holder_name ?? 'SEDERG_PAY'}</strong></p><p><span>{t('pay.account')}</span><strong>{instructions.account_mask ?? '—'}</strong></p><p><span>{t('pay.bic')}</span><strong>{instructions.routing_mask ?? '—'}</strong></p><p><span>{t('pay.requiredRef')}</span><strong>{instructions.reference ?? remittance.payment_reference ?? '—'}</strong></p></div>{remittance.payment_qr_payload && <p className="sandbox-note">{remittance.payment_qr_type === 'yookassa_sbp' ? t('payment.qrYookassa') : remittance.payment_qr_type === 'sbp_c2b_sandbox' ? t('payment.qrSbpC2b') : remittance.payment_qr_type === 'sbp_c2p_sandbox' ? t('payment.qrSbpC2p') : t('payment.qrTest')}</p>}{!remittance.payment_qr_payload && <p className="muted">{t('payment.transferNoQr')}</p>}</div>{src && <div className="payment-qr-block"><img className="payment-qr" src={src} alt={`${t('pay.qrAlt')} ${remittance.reference}`} /><div className="payment-qr-actions" style={{ display: 'flex', gap: 8, justifyContent: 'center', marginTop: 10, flexWrap: 'wrap' }}><button type="button" className="secondary compact-button" onClick={downloadQr}><Icon name="download"/> {t('payment.qrDownload')}</button><button type="button" className="secondary compact-button" onClick={() => void shareQr()}><Icon name="share"/> {t('payment.qrShare')}</button></div></div>}</div>;
}
function RemittanceDetails({ detail, userId, onClose, onReported }: { detail: RemittanceDetail; userId?: string; onClose: () => void; onReported?: () => Promise<void> }) {
  const t = useT();
  const locale = localeFor(useLanguage());
  const events = detail.state_events || [];
  const direction = (detail.direction || '').toLowerCase();
  const isCubaToRussia = direction === 'cu_to_ru' ||
    (!['ru_to_cu', 'cu_to_ru'].includes(direction) && detail.send_currency.toUpperCase() === 'CUP');
  const originCountry = isCubaToRussia ? 'CU' : 'RU';
  const destinationCountry = isCubaToRussia ? 'RU' : 'CU';
  const countryName = (code: string) => code === 'CU' ? t('country.cuba') : t('country.russia');
  const countryFlag = (code: string) => code === 'CU' ? 'CU' : 'RU';
  useEffect(() => {
    const previousOverflow = document.body.style.overflow;
    const previouslyFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    document.body.style.overflow = 'hidden';
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose();
    };
    document.addEventListener('keydown', handleKeyDown);
    return () => {
      document.body.style.overflow = previousOverflow;
      document.removeEventListener('keydown', handleKeyDown);
      previouslyFocused?.focus();
    };
  }, [onClose]);

  return <div className="details-modal-backdrop" onMouseDown={(event) => {
    if (event.target === event.currentTarget) onClose();
  }}>
    <section className="details-modal card" role="dialog" aria-modal="true" aria-labelledby="remittance-details-title" onKeyDown={(event) => {
      if (event.key !== 'Tab') return;
      const focusable = Array.from(event.currentTarget.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'));
      if (focusable.length === 0) { event.preventDefault(); return; }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }}>
      <div className="section-heading details-modal-heading">
        <div><span className="eyebrow">{t('details.receipt')}</span><h2 id="remittance-details-title">{detail.reference}</h2><StatusBadge status={detail.status}/></div>
        <button className="secondary compact-button" type="button" autoFocus onClick={onClose}>{t('common.close')}</button>
      </div>
      {detail.status === 'cancelled' && detail.failure_reason_code === 'payment_window_expired' && <div className="alert" role="status">{t('details.cancelledWindow')}</div>}
      <div className="remittance-direction" aria-label={`${countryName(originCountry)} → ${countryName(destinationCountry)}`}>
        <div className="remittance-country"><span className="remittance-country-flag" role="img" aria-label={countryName(originCountry)}><CountryFlag country={countryFlag(originCountry)} /></span><div><small>{t('details.senderSends')}</small><strong>{countryName(originCountry)}</strong></div></div>
        <span className="remittance-direction-arrow" aria-hidden="true">→</span>
        <div className="remittance-country"><span className="remittance-country-flag" role="img" aria-label={countryName(destinationCountry)}><CountryFlag country={countryFlag(destinationCountry)} /></span><div><small>{t('quote.beneficiaryReceives')}</small><strong>{countryName(destinationCountry)}</strong></div></div>
      </div>
      <div className="detail-highlight"><div><span>{t('quote.beneficiaryReceives')}</span><strong>{detail.receive_amount} <small>{detail.receive_currency}</small></strong></div><div><span>{t('details.senderSends')}</span><strong>{detail.send_amount} <small>{detail.send_currency}</small></strong></div></div>
      <div className="detail-grid">
        <Detail label={t('details.compliance')} value={detail.compliance_status || '—'} />
        <Detail label={t('quote.fee')} value={`${detail.fee_amount} ${detail.fee_currency}`} />
        <Detail label={t('details.totalDebit')} value={`${detail.total_debit_amount} ${detail.send_currency}`} />
        <Detail label={t('quote.exchangeRate')} value={`${detail.exchange_rate} ${detail.receive_currency} / ${detail.send_currency}`} />
        <Detail label={t('details.created')} value={detail.created_at ? new Date(detail.created_at).toLocaleString(locale) : '—'} />
        <Detail label={t('field.beneficiary')} value={`${detail.beneficiary_first_name} ${detail.beneficiary_last_name}`} />
        <Detail label={t('field.contact')} value={detail.beneficiary_phone || detail.beneficiary_email || '—'} />
        <Detail label={t('field.payoutMethod')} value={`${t('payout.' + detail.payout_method_code)}${detail.payout_provider ? ` · ${detail.payout_provider}` : ''}`} />
        <Detail label={t('details.accountCard')} value={detail.payout_account_last4 ? `${t('details.accountMasked')}${detail.payout_account_last4}` : detail.payout_card_last4 ? `${t('details.cardMasked')}${detail.payout_card_last4}` : '—'} />
      </div>
      {detail.payout_method_code === 'cash_pickup' && (detail.payout_public_id || detail.payout_delivery_confirmed_at) && <section className="payment-panel payment-panel-modern" aria-labelledby="cash-delivery-title">
        <div className="section-heading"><div><span className="eyebrow">{t('details.cashDeliveryEyebrow')}</span><h3 id="cash-delivery-title">{t('details.cashDeliveryTitle')}</h3></div><StatusBadge status={detail.payout_delivery_confirmed_at ? 'received' : (detail.payout_status || 'pending')} /></div>
        <p className="muted">{t('details.cashDeliveryHelp')}</p>
        <div className="detail-grid">
          <Detail label={t('details.payout')} value={detail.payout_public_id || '—'} />
          <Detail label={t('details.deliveryConfirmation')} value={detail.payout_delivery_confirmed_at ? new Date(detail.payout_delivery_confirmed_at).toLocaleString(locale) : t('details.pending')} />
          <Detail label={t('details.receiptField')} value={detail.payout_delivery_receipt_reference || '—'} />
          <Detail label={t('details.recipient')} value={detail.payout_delivery_recipient_name || '—'} />
          <Detail label={t('details.document')} value={detail.payout_delivery_recipient_document_masked ? `${detail.payout_delivery_recipient_document_type || t('details.documentFallback')} ${detail.payout_delivery_recipient_document_masked}` : '—'} />
        </div>
        {!detail.payout_delivery_confirmed_at && detail.payout_method_code === 'cash_pickup' && <p className="muted">{t('details.cashPendingHelp')}</p>}
      </section>}
      {detail.deposit_public_id && <PaymentQr remittance={detail} userId={userId} onReported={onReported} />}
      <div className="timeline-heading"><span className="eyebrow">{t('details.traceability')}</span><h3>{t('details.statusHistory')}</h3></div>
      {events.length === 0 ? <p className="muted">{t('details.noEvents')}</p> : <div className="timeline timeline-modern">{events.map((event) => <div className="timeline-item" key={`${event.to_status}-${event.created_at}`}><span className="timeline-dot"><Icon name="check"/></span><div><strong>{event.to_status}</strong><span>{event.created_at}</span><small>{event.reason}</small></div></div>)}</div>}
    </section>
  </div>;
}
function Detail({ label, value }: { label: string; value: string }) { return <div className="detail-item"><span>{label}</span><strong>{value}</strong></div>; }

type AdminTabId = 'dashboard' | 'settings' | 'market' | 'users' | 'kyc' | 'audit';

const ADMIN_TAB_ORDER: AdminTabId[] = ['dashboard', 'settings', 'market', 'users', 'kyc', 'audit'];

// Iconos de 24 px dibujados en línea: no añaden peticiones ni dependencias y
// heredan el color del estado (activo / reposo) con `currentColor`.
function AdminTabIcon({ id }: { id: AdminTabId }) {
  const base = { viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round' as const, strokeLinejoin: 'round' as const, 'aria-hidden': true, focusable: false };
  if (id === 'dashboard') return <svg {...base}><rect x="3.2" y="3.2" width="7.4" height="7.4" rx="2.2" /><rect x="13.4" y="3.2" width="7.4" height="7.4" rx="2.2" /><rect x="3.2" y="13.4" width="7.4" height="7.4" rx="2.2" /><rect x="13.4" y="13.4" width="7.4" height="7.4" rx="2.2" /></svg>;
  if (id === 'settings') return <svg {...base}><path d="M4 7.2h8.2M17.6 7.2H20M4 16.8h3.4M12.8 16.8H20" /><circle cx="14.9" cy="7.2" r="2.3" /><circle cx="10.1" cy="16.8" r="2.3" /></svg>;
  if (id === 'market') return <svg {...base}><path d="M3.4 17.4l5.3-5.3 3.4 3.4 8.5-8.5" /><path d="M15.6 7h5v5" /></svg>;
  if (id === 'users') return <svg {...base}><circle cx="9.1" cy="8" r="3.1" /><path d="M3.6 19.8a5.5 5.5 0 0 1 11 0" /><path d="M16.2 5.3a3.1 3.1 0 0 1 0 5.4M17.9 19.8a5.7 5.7 0 0 0-2.3-4.5" /></svg>;
  if (id === 'kyc') return <svg {...base}><path d="M12 3.3l6.9 2.7v5.2c0 4.3-2.8 7.5-6.9 9.5-4.1-2-6.9-5.2-6.9-9.5V6z" /><path d="M9.2 12.1l2 2 3.7-3.9" /></svg>;
  return <svg {...base}><path d="M5.2 4.6h13.6v14.8H5.2z" /><path d="M8.6 9h6.8M8.6 12.4h6.8M8.6 15.8h4.1" /></svg>;
}

type AdminTabItem = { id: AdminTabId; label: string; hint: string; count?: number };

export function AdminTabs({ active, onChange, items, label, idPrefix = 'admin' }: { active: string; onChange: (id: any) => void; items: Array<{ id: string; label: string; hint: string; count?: number; icon?: ReactNode }>; label: string; idPrefix?: string }) {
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
    const buttonBox = button.getBoundingClientRect();
    const listBox = list.getBoundingClientRect();
    if (buttonBox.left < listBox.left || buttonBox.right > listBox.right) {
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
      {items.map((item) => <button
        key={item.id}
        type="button"
        role="tab"
        id={`${idPrefix}-tab-${item.id}`}
        aria-controls={`${idPrefix}-panel-${item.id}`}
        aria-selected={active === item.id}
        tabIndex={active === item.id ? 0 : -1}
        title={item.hint}
        className="admin-tab"
        ref={(node) => { buttonRefs.current[item.id] = node; }}
        onClick={() => onChange(item.id)}
      >
        {item.icon ?? <AdminTabIcon id={item.id as AdminTabId} />}
        <span className="admin-tab-label">{item.label}</span>
        {typeof item.count === 'number' && item.count > 0 ? <span className="admin-tab-count" aria-hidden="true">{item.count > 99 ? '99+' : item.count}</span> : null}
      </button>)}
    </div>
    <span className="sr-only" role="status" aria-live="polite">{items.find((item) => item.id === active)?.label ?? label}</span>
  </div>;
}

function AdminOperations({ userId, run }: { userId: string; run: (action: () => Promise<void>) => Promise<void> }) {
  const t = useT();
  const locale = localeFor(useLanguage());
  const [items, setItems] = useState<AdminOperation[]>([]);
  const [users, setUsers] = useState<AdminUser[]>([]);
  const [searchUsers, setSearchUsers] = useState('');
  const [filterDirections, setFilterDirections] = useState('');
  const [filterStatuses, setFilterStatuses] = useState('');
  const [filterRubHistory, setFilterRubHistory] = useState('');
  const [filterCupHistory, setFilterCupHistory] = useState('');
  const [filterUsers, setFilterUsers] = useState('');
  const [filterAudit, setFilterAudit] = useState('');
  const [rateHistory, setRateHistory] = useState<AdminRate[]>([]);
  const [cupToRubHistory, setCupToRubHistory] = useState<AdminRate[]>([]);
  const [rubHistoryPage, setRubHistoryPage] = useState(1);
  const [cupHistoryPage, setCupHistoryPage] = useState(1);
  const [dashboard, setDashboard] = useState<AdminDashboard | null>(null);
  const [rate, setRate] = useState<ExchangeRate | null>(null);
  const [cupToRub, setCupToRub] = useState<ExchangeRate | null>(null);
  const [rateValue, setRateValue] = useState('');
  const [cupToRubValue, setCupToRubValue] = useState('');
  const [settings, setSettings] = useState<PlatformSetting[]>([]);
  const [settingsMessage, setSettingsMessage] = useState('');
  const [rateSourceBusy, setRateSourceBusy] = useState(false);
  const [cupToRubSourceBusy, setCupToRubSourceBusy] = useState(false);
  const [rateMessage, setRateMessage] = useState('');
  const [kycCases, setKycCases] = useState<any[]>([]);
  const [kycReason, setKycReason] = useState<Record<string,string>>({});
  const [adminTab, setAdminTab] = useState<AdminTabId>(() => {
    try {
      const saved = sessionStorage.getItem('sederg_admin_tab');
      if (saved && ADMIN_TAB_ORDER.indexOf(saved as AdminTabId) >= 0) return saved as AdminTabId;
    } catch {}
    return 'dashboard';
  });
  useEffect(() => { try { sessionStorage.setItem('sederg_admin_tab', adminTab); } catch {} }, [adminTab]);
  useEffect(() => { void run(async () => setItems(await api.adminOperations(userId))); }, [userId]);
  useEffect(() => { void run(async () => { const [userResult, rubResult, cupResult, dashboardResult] = await Promise.all([api.adminUsers(userId), api.adminRateHistory(userId, 'RUB', 'CUP'), api.adminRateHistory(userId, 'CUP', 'RUB'), api.adminDashboard(userId)]); setUsers(userResult); setRateHistory(rubResult.rates); setCupToRubHistory(cupResult.rates); setDashboard(dashboardResult); }); }, [userId]);
  useEffect(() => { void run(async () => { const [r2c, c2r] = await Promise.all([api.currentExchangeRate('RUB', 'CUP'), api.currentExchangeRate('CUP', 'RUB')]); setRate(r2c); setRateValue(r2c.manual_override ? r2c.rate : ''); setCupToRub(c2r); setCupToRubValue(c2r.manual_override ? c2r.rate : ''); }); }, []);
  useEffect(() => { void run(async () => setSettings((await api.adminSettings(userId)).settings)); }, [userId]);
  useEffect(() => { void run(async () => setKycCases((await api.adminKyc(userId)).cases)); }, [userId]);
  const pendingKyc = kycCases.filter((item: any) => item.status === 'pending_review').length;
  const adminTabItems: AdminTabItem[] = [
    { id: 'dashboard', label: t('admin.tabSummary'), hint: t('admin.dashboard') },
    { id: 'settings', label: t('admin.tabSettings'), hint: t('admin.platformSettings') },
    { id: 'market', label: t('admin.tabMarket'), hint: t('admin.marketControl') },
    { id: 'users', label: t('admin.tabUsers'), hint: t('admin.registeredUsers'), count: users.length },
    { id: 'kyc', label: t('admin.tabKyc'), hint: t('admin.kycReview'), count: pendingKyc },
    { id: 'audit', label: t('admin.tabAudit'), hint: t('admin.operationsPerformed') },
  ];
  const selectAdminTab = (id: AdminTabId) => {
    setAdminTab(id);
    const bar = document.getElementById('admin-tabs-bar');
    if (!bar) return;
    const box = bar.getBoundingClientRect();
    // Si la barra quedó fuera de pantalla (paneles largos), se trae de vuelta.
    if (box.bottom < 0 || box.top > window.innerHeight - 96) {
      bar.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    }
  };
  const filteredUsers = users.filter(u => 
    u.email.toLowerCase().includes(searchUsers.toLowerCase()) || 
    (u.full_name && u.full_name.toLowerCase().includes(searchUsers.toLowerCase()))
  );
  const updateSearchUsers = (value: string) => setSearchUsers(value);
  const normalize = (value: string) => value.toLowerCase();
  const filteredDirections = dashboard ? dashboard.directions.filter((item) => !filterDirections.trim() || normalize(item.direction + ' ' + (item.currency ?? '')).includes(normalize(filterDirections))) : [];
  const filteredStatuses = dashboard ? dashboard.statuses.filter((item) => !filterStatuses.trim() || normalize(item.status + ' ' + (item.currency ?? '')).includes(normalize(filterStatuses))) : [];
  const filteredRubHistory = rateHistory.filter((item) => !filterRubHistory.trim() || normalize([item.rate, item.source, item.valid_from, item.valid_until ?? '', item.created_by_email ?? ''].join(' ')).includes(normalize(filterRubHistory)));
  const filteredCupHistory = cupToRubHistory.filter((item) => !filterCupHistory.trim() || normalize([item.rate, item.source, item.valid_from, item.valid_until ?? '', item.created_by_email ?? ''].join(' ')).includes(normalize(filterCupHistory)));
  const filteredUsersByColumn = filteredUsers.filter((item) => !filterUsers.trim() || normalize([item.email, item.full_name ?? '', item.role, item.status].join(' ')).includes(normalize(filterUsers)));
  const filteredAudit = items.filter((item) => !filterAudit.trim() || normalize([item.reference, item.customer_name ?? '', item.customer_email ?? '', item.status, item.direction].join(' ')).includes(normalize(filterAudit)));
  const rubPage = Math.max(1, Math.min(rubHistoryPage, Math.max(1, Math.ceil(filteredRubHistory.length / 10))));
  const rubRows = filteredRubHistory.slice((rubPage - 1) * 10, rubPage * 10);
  const cupPage = Math.max(1, Math.min(cupHistoryPage, Math.max(1, Math.ceil(filteredCupHistory.length / 10))));
  const cupRows = filteredCupHistory.slice((cupPage - 1) * 10, cupPage * 10);
  const [showUserDetail, setShowUserDetail] = useState(false);
  const [currentUserDetail, setCurrentUserDetail] = useState<AdminUser | null>(null);
  const updateSetting = (key: string, value: string | number | boolean) => setSettings((current) => current.map((setting) => setting.key === key ? { ...setting, value } : setting));
  const settingsByCategory = (category: PlatformSetting['category']) => settings.filter((setting) => setting.category === category);
  const refreshBothRates = async () => {
    const [r2c, c2r] = await Promise.all([api.currentExchangeRate('RUB', 'CUP'), api.currentExchangeRate('CUP', 'RUB')]);
    setRate(r2c); setCupToRub(c2r);
    setRateValue((v) => r2c.manual_override ? r2c.rate : v);
    setCupToRubValue((v) => c2r.manual_override ? c2r.rate : v);
    try { localStorage.removeItem('sederg_rate_both_last_valid'); } catch {}
    window.dispatchEvent(new Event('sederg:rates-updated'));
    return { r2c, c2r };
  };
  const saveSettings = () => void run(async () => {
    // El tema visual se gestiona en su propia sección para no sobrescribirlo.
    const values = Object.fromEntries(settings.filter((setting) => setting.key !== THEME_SETTING_KEY).map((setting) => [setting.key, setting.value]));
    const response = await api.updateAdminSettings(userId, values);
    setSettings(response.settings);
    setSettingsMessage(t('admin.settingsSaved'));
    await refreshBothRates().catch(() => undefined);
  });
  const executeDelivery = (item: AdminOperation) => void run(async () => {
    try {
      const payout = await api.payout(userId, item.public_id);
      if (item.payout_method_code === 'cash_pickup' || payout.delivery_confirmation_required) {
        notifySuccess(t('remittances.deliveryExecutedPickup'));
      } else {
        try {
          await api.completePayout(userId, payout.public_id);
          notifySuccess(t('remittances.deliveryExecuted'));
        } catch (error) {
          const msg = (error as Error).message || '';
          if (/simulated payouts are available only/i.test(msg)) {
            notify(t('remittances.deliveryCreatedPendingReal'), 'info');
          } else {
            throw error;
          }
        }
      }
    } finally {
      // Refresca siempre: el payout pudo crearse aunque falle el paso siguiente.
      setItems(await api.adminOperations(userId).catch(() => items));
    }
  });

  return <><AdminTabs active={adminTab} onChange={selectAdminTab} items={adminTabItems} label={t('admin.sections')} />
      <div className="admin-tab-panel" role="tabpanel" id="admin-panel-dashboard" aria-labelledby="admin-tab-dashboard" tabIndex={0} hidden={adminTab !== 'dashboard'}><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.controlCenter')}</div><h2>{t('admin.dashboard')}</h2></div><span className="badge">{t('admin.adminOnly')}</span></div>{dashboard && <><div className="stats"><Stat label={t("admin.users")} value={String(dashboard.total_users)} /><Stat label={t("nav.remittances")} value={String(dashboard.total_remittances)} /><Stat label={t("admin.waiting")} value={String(dashboard.statuses.filter((item) => !['completed', 'cancelled'].includes(item.status)).reduce((sum, item) => sum + Number(item.operations), 0))} /></div><div className="search-users"><input inputMode="text" value={searchUsers} onChange={(e) => updateSearchUsers(e.target.value)} placeholder={t('admin.searchUsers')} className="admin-search-input" /></div><h3>{t('admin.transferredByDirection')}</h3><div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.direction')}</th><th>{t('admin.operations')}</th><th>{t('admin.sent')}</th><th>{t('admin.received')}</th></tr><tr className="filter-row"><th><ColumnFilterInput value={filterDirections} onChange={setFilterDirections} label={t('admin.direction')} /></th><th /><th /><th /></tr></thead><tbody>{filteredDirections.map((item) => <tr key={`${item.direction}-${item.currency}`}><td data-label={t('admin.direction')}>{t('direction.'+item.direction) === 'direction.'+item.direction ? item.direction : t('direction.'+item.direction)}</td><td data-label={t('admin.operations')}>{item.operations}</td><td data-label={t('admin.sent')}>{item.sent_amount} {item.currency}</td><td data-label={t('admin.received')}>{item.received_amount} {item.receive_currency}</td></tr>)}{filteredDirections.length === 0 && <tr><td colSpan={4}><em>{t('admin.noFilterResults')}</em></td></tr>}</tbody></table></div><h3>{t('admin.amountsByStatus')}</h3><div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.status')}</th><th>{t('admin.operations')}</th><th>{t('admin.amountInFlow')}</th></tr><tr className="filter-row"><th><ColumnFilterInput value={filterStatuses} onChange={setFilterStatuses} label={t('admin.status')} /></th><th /><th /></tr></thead><tbody>{filteredStatuses.map((item) => <tr key={`${item.status}-${item.currency}`}><td data-label={t('admin.status')}><span className="badge">{item.status}</span></td><td data-label={t('admin.operations')}>{item.operations}</td><td data-label={t('admin.amountInFlow')}>{item.send_amount} {item.currency}</td></tr>)}{filteredStatuses.length === 0 && <tr><td colSpan={3}><em>{t('admin.noFilterResults')}</em></td></tr>}</tbody></table></div></>}</section></div>
      <div className="admin-tab-panel" role="tabpanel" id="admin-panel-settings" aria-labelledby="admin-tab-settings" tabIndex={0} hidden={adminTab !== 'settings'}><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.controlCenter')}</div><h2>{t('admin.platformSettings')}</h2></div></div><p className="muted">{t('admin.settingsDescription')}</p><ButtonModeToggle />{settings.length === 0 ? <p className="muted">{t('common.loading')}</p> : <div className="settings-grid"><SettingsGroup title={t('admin.pricing')} settings={settingsByCategory('pricing')} onChange={updateSetting} /><SettingsGroup title={t('admin.operations')} settings={settingsByCategory('operations')} onChange={updateSetting} /><SettingsGroup title={t('admin.security')} settings={settingsByCategory('security')} onChange={updateSetting} /> <SettingsGroup title={t('admin.chart')} settings={settingsByCategory('chart')} onChange={updateSetting} /></div>}<div className="settings-actions"><button onClick={saveSettings} disabled={settings.length === 0}>{t('admin.saveSettings')}</button>{settingsMessage && <span className="success-inline">{settingsMessage}</span>}</div></section><AdminThemes userId={userId} /></div>
      <div className="admin-tab-panel" role="tabpanel" id="admin-panel-market" aria-labelledby="admin-tab-market" tabIndex={0} hidden={adminTab !== 'market'}><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.marketControl')}</div><h2>{t('admin.rateRubCup')}</h2></div>{rate && <span className="badge">{rate.manual_override ? t('admin.manual') : t('admin.official')}</span>}</div>{rate && <p className="muted">{t('admin.current')}: <strong>{rate.rate} CUP/RUB</strong> · {rate.source_label} · {t('admin.date')}: {rate.effective_date}</p>}<label>{t('admin.activeRateSource')}<Select value={rate?.manual_override ? 'admin_override' : 'official'} disabled={rateSourceBusy || !rate} onChange={(value) => { const source = value as 'official' | 'admin_override'; setRateSourceBusy(true); setRateMessage(''); void (async () => { try { await api.setExchangeRateSource(userId, source, 'RUB', 'CUP'); await refreshBothRates(); setRateHistory((await api.adminRateHistory(userId, 'RUB', 'CUP')).rates); setRateMessage(t('admin.settingsSaved')); } catch (e: any) { setRateMessage(e?.message || t('common.error')); await refreshBothRates().catch(() => undefined); } finally { setRateSourceBusy(false); } })(); }} options={[{ value: 'official', label: t('admin.officialRate') }, { value: 'admin_override', label: t('admin.adminRate') }]} /></label><p className="muted">{t('admin.rateSourceHelp')}</p><form onSubmit={(event) => { event.preventDefault(); void run(async () => { setRateSourceBusy(true); try { await api.setExchangeRate(userId, rateValue, 'RUB', 'CUP'); await refreshBothRates(); setRateValue(rateValue); setRateHistory((await api.adminRateHistory(userId, 'RUB', 'CUP')).rates); setRubHistoryPage(1); setRateMessage(t('admin.settingsSaved')); } catch (e: any) { setRateMessage(e?.message || t('common.error')); } finally { setRateSourceBusy(false); } }); }}><Field name="admin_rate" label={t("admin.defineManualRate")} value={rateValue} onChange={(event) => setRateValue(event.target.value)} placeholder="0.0000000000" /><button disabled={!rateValue}>{t('admin.saveAdminRate')}</button></form><h3>{t('admin.rateHistory')}</h3><div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.rate')}</th><th>{t('admin.source')}</th><th>{t('admin.validity')}</th><th>{t('admin.createdBy')}</th></tr><tr className="filter-row"><th><ColumnFilterInput value={filterRubHistory} onChange={setFilterRubHistory} label={t('admin.rateHistory')} /></th><th /><th /><th /></tr></thead><tbody>{rubRows.map((item) => <tr key={`${item.valid_from}-${item.source}-${item.rate}`}><td data-label={t('admin.rate')}>{item.rate} CUP/RUB</td><td data-label={t('admin.source')}>{item.source}</td><td data-label={t('admin.validity')}>{item.valid_from} - {item.valid_until || t('admin.active')}</td><td data-label={t('admin.createdBy')}>{item.created_by_email || t('admin.officialSystem')}</td></tr>)}{rubRows.length === 0 && <tr><td colSpan={4}><em>{t('admin.noFilterResults')}</em></td></tr>}</tbody></table></div>{filteredRubHistory.length > 10 && <div className="pager"><button type="button" className="secondary" disabled={rubPage <= 1} onClick={() => setRubHistoryPage((p) => Math.max(1, p - 1))}>{t('common.prev')}</button><span>{t('common.page')} {rubPage} / {Math.ceil(filteredRubHistory.length / 10)}</span><button type="button" className="secondary" disabled={rubPage >= Math.ceil(filteredRubHistory.length / 10)} onClick={() => setRubHistoryPage((p) => Math.min(Math.ceil(filteredRubHistory.length / 10), p + 1))}>{t('common.next')}</button></div>}<p className="muted">{t('admin.rateFallback')}</p></section><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.marketControl')}</div><h2>{t('admin.rateCupRub')}</h2></div>{cupToRub && <span className="badge">{cupToRub.manual_override ? t('admin.manual') : t('admin.official')}</span>}</div>{cupToRub && <p className="muted">{t('admin.current')}: <strong>{cupToRub.rate} RUB/CUP</strong> · {cupToRub.source_label} · {t('admin.date')}: {cupToRub.effective_date}</p>}<label>{t('admin.activeRateSource')}<Select value={cupToRub?.manual_override ? 'admin_override' : 'official'} disabled={cupToRubSourceBusy || !cupToRub} onChange={(value) => { const source = value as 'official' | 'admin_override'; setCupToRubSourceBusy(true); setRateMessage(''); void (async () => { try { await api.setExchangeRateSource(userId, source, 'CUP', 'RUB'); await refreshBothRates(); setCupToRubHistory((await api.adminRateHistory(userId, 'CUP', 'RUB')).rates); setRateMessage(t('admin.settingsSaved')); } catch (e: any) { setRateMessage(e?.message || t('common.error')); await refreshBothRates().catch(() => undefined); } finally { setCupToRubSourceBusy(false); } })(); }} options={[{ value: 'official', label: t('admin.officialRate') }, { value: 'admin_override', label: t('admin.adminRate') }]} /></label><p className="muted">{t('admin.rateSourceHelp')}</p><form onSubmit={(event) => { event.preventDefault(); void run(async () => { setCupToRubSourceBusy(true); try { await api.setExchangeRate(userId, cupToRubValue, 'CUP', 'RUB'); await refreshBothRates(); setCupToRubValue(cupToRubValue); setCupToRubHistory((await api.adminRateHistory(userId, 'CUP', 'RUB')).rates); setCupHistoryPage(1); setRateMessage(t('admin.settingsSaved')); } catch (e: any) { setRateMessage(e?.message || t('common.error')); } finally { setCupToRubSourceBusy(false); } }); }}><Field name="admin_rate_cup_rub" label={t("admin.defineManualRateCupRub")} value={cupToRubValue} onChange={(event) => setCupToRubValue(event.target.value)} placeholder="0.0000000000" /><button disabled={!cupToRubValue || cupToRubSourceBusy}>{cupToRubSourceBusy ? t('common.saving') : t('admin.saveAdminRate')}</button>{rateMessage && <span className="success-inline">{rateMessage}</span>}</form><h3>{t('admin.rateHistoryCupRub')}</h3><div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.rate')}</th><th>{t('admin.source')}</th><th>{t('admin.validity')}</th><th>{t('admin.createdBy')}</th></tr><tr className="filter-row"><th><ColumnFilterInput value={filterCupHistory} onChange={setFilterCupHistory} label={t('admin.rateHistoryCupRub')} /></th><th /><th /><th /></tr></thead><tbody>{cupRows.map((item) => <tr key={`${item.valid_from}-${item.source}-${item.rate}`}><td data-label={t('admin.rate')}>{item.rate} RUB por CUP</td><td data-label={t('admin.source')}>{item.source}</td><td data-label={t('admin.validity')}>{item.valid_from} {item.valid_until ? `${t('admin.until')} ${item.valid_until}` : t('admin.active')}</td><td data-label={t('admin.createdBy')}>{item.created_by_email || t('admin.officialSystem')}</td></tr>)}{cupRows.length === 0 && <tr><td colSpan={4}><em>{t('admin.noFilterResults')}</em></td></tr>}</tbody></table></div>{filteredCupHistory.length > 10 && <div className="pager"><button type="button" className="secondary" disabled={cupPage <= 1} onClick={() => setCupHistoryPage((p) => Math.max(1, p - 1))}>{t('common.prev')}</button><span>{t('common.page')} {cupPage} / {Math.ceil(filteredCupHistory.length / 10)}</span><button type="button" className="secondary" disabled={cupPage >= Math.ceil(filteredCupHistory.length / 10)} onClick={() => setCupHistoryPage((p) => Math.min(Math.ceil(filteredCupHistory.length / 10), p + 1))}>{t('common.next')}</button></div>}<p className="muted">{t('admin.rateFallback')}</p></section></div>
      <div className="admin-tab-panel" role="tabpanel" id="admin-panel-users" aria-labelledby="admin-tab-users" tabIndex={0} hidden={adminTab !== 'users'}><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.users')}</div><h2>{t('admin.registeredUsers')}</h2></div><span className="badge">{users.length}</span></div><div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.user')}</th><th>{t('admin.roleStatus')}</th><th>{t('admin.verification')}</th><th>{t('nav.remittances')}</th><th>{t('admin.createdAt')}</th><th>{t('admin.actions')}</th></tr><tr className="filter-row"><th><ColumnFilterInput value={filterUsers} onChange={setFilterUsers} label={t('admin.user')} /></th><th /><th /><th /><th /><th /></tr></thead><tbody>{filteredUsersByColumn.length === 0 ? <tr><td colSpan={6}><em>{t('admin.noUsersFound')}</em></td></tr> : filteredUsersByColumn.map((item) => <tr key={item.public_id}><td data-label={t('admin.user')}><strong>{item.full_name || t('admin.noName')}</strong><small>{item.email}</small></td><td data-label={t('admin.roleStatus')}>{item.role === 'admin' ? <strong>{t('role.' + item.role)}</strong> : <Select value={item.role} ariaLabel={t('admin.roleStatus')} onChange={(value) => void run(async () => { const role = value as AdminUser['role']; const result = await api.updateUserRole(userId, item.public_id, role); setUsers((current) => current.map((u) => u.public_id === item.public_id ? { ...u, role: result.role } : u)); notifySuccess(t('admin.settingsSaved')); })} options={[{ value: 'customer', label: t('role.customer') }, { value: 'remittance_manager', label: t('role.remittance_manager') }, { value: 'admin', label: t('role.admin') }]} />}<small>{t('status.'+item.status)}</small></td><td data-label={t('admin.verification')}>{item.email_verified_at || t('status.pending')}</td><td data-label={t('nav.remittances')}>{item.remittance_count}</td><td data-label={t('admin.createdAt')}>{item.created_at}</td><td data-label={t('admin.actions')}><div className="quick-actions"><ActionButton icon="user" label={t('common.viewDetails')} onClick={() => { setCurrentUserDetail(item); setShowUserDetail(true); }} /><ActionButton icon="power" className={item.status === 'active' ? 'danger' : 'secondary'} label={item.status === 'active' ? t('admin.deactivate') : t('admin.activate')} disabled={item.role === 'admin'} title={item.role === 'admin' ? t('admin.adminProtected') : undefined} onClick={() => void run(async () => { const result = await api.adminUserToggle(userId, item.public_id); setUsers((current) => current.map((u) => u.public_id === item.public_id ? { ...u, status: result.status as AdminUser['status'] } : u)); notify(t(result.status === 'active' ? 'toast.userActivated' : 'toast.userDeactivated'), 'success'); })} /></div></td></tr>)}</tbody></table></div></section></div>
      <div className="admin-tab-panel" role="tabpanel" id="admin-panel-kyc" aria-labelledby="admin-tab-kyc" tabIndex={0} hidden={adminTab !== 'kyc'}><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.compliance')}</div><h2>{t('admin.kycReview')}</h2></div><span className="badge">{kycCases.filter(c => c.status === 'pending_review').length} {t('admin.pendingCases')}</span></div>{kycCases.length === 0 ? <p className="muted">{t('admin.noKycCases')}</p> : <div className="list">{kycCases.map((item: any) => <div className="row" key={item.public_id}><div><strong>{item.first_name} {item.last_name} · {item.email}</strong><span>{t('admin.status')}: {t('status.'+item.status)} · {t('admin.documents')}: {item.document_count}</span><span>{item.submitted_at || t('admin.notSubmitted')} {item.review_reason || ''}</span><div className="quick-actions"><ActionButton icon="download" className="secondary" label={t('admin.downloadDocuments')} onClick={() => void run(async () => { const docs = (await api.adminKycDocuments(userId, item.public_id)).documents; if (docs.length === 0) { notify(t('admin.noKycDocuments'), 'info'); return; } const failures: string[] = []; for (const doc of docs) { try { const blob = await api.downloadKycDocument(userId, doc.public_id); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.download = doc.original_name; link.click(); URL.revokeObjectURL(url); } catch (error) { failures.push(doc.original_name + ': ' + (error as Error).message); } } if (failures.length === 0) { notify(t('admin.documentsDownloaded'), 'success'); } else { notifyError(t('admin.documentsDownloadFailed') + ' ' + failures.join(' | ')); } })} />{item.status === 'pending_review' && <><input placeholder={t('admin.reason')} value={kycReason[item.public_id] || ''} onChange={e => setKycReason(v => ({...v, [item.public_id]: e.target.value}))}/><ActionButton icon="check" className="" label={t('common.approve')} onClick={() => void run(async () => { await api.reviewKyc(userId, item.public_id, 'approved', ''); setKycCases((await api.adminKyc(userId)).cases); })} /><ActionButton icon="close" className="secondary" label={t('admin.reject')} onClick={() => void run(async () => { await api.reviewKyc(userId, item.public_id, 'rejected', kycReason[item.public_id] || ''); setKycCases((await api.adminKyc(userId)).cases); })} /><ActionButton icon="info" className="secondary" label={t('admin.requestInformation')} onClick={() => void run(async () => { await api.reviewKyc(userId, item.public_id, 'more_information', kycReason[item.public_id] || ''); setKycCases((await api.adminKyc(userId)).cases); })} /></>}</div></div></div>)}</div>}</section></div>
      <div className="admin-tab-panel" role="tabpanel" id="admin-panel-audit" aria-labelledby="admin-tab-audit" tabIndex={0} hidden={adminTab !== 'audit'}><section className="card"><div className="section-heading"><div><div className="eyebrow">{t('admin.audit')}</div><h2>{t('admin.operationsPerformed')}</h2></div><span className="badge">{items.length} {t('admin.records')}</span></div>{items.length === 0 ? <p className="muted">{t('admin.noOperations')}</p> : <div className="table-wrap"><table className="table-responsive"><thead><tr><th>{t('admin.reference')}</th><th>{t('admin.customer')}</th><th>{t('admin.amount')}</th><th>{t('admin.status')}</th><th>{t('admin.date')}</th><th>{t('admin.actions')}</th></tr><tr className="filter-row"><th><ColumnFilterInput value={filterAudit} onChange={setFilterAudit} label={t('admin.reference')} /></th><th /><th /><th /><th /><th /></tr></thead><tbody>{filteredAudit.map((item) => <tr key={item.public_id}><td data-label={t('admin.reference')}><strong>{item.reference}</strong><small>{t('direction.'+item.direction) === 'direction.'+item.direction ? item.direction : t('direction.'+item.direction)}</small></td><td data-label={t('admin.customer')}>{item.customer_name || item.customer_email}<small>{item.customer_email}</small></td><td data-label={t('admin.amount')}>{item.send_amount} {item.send_currency}<small>→ {item.receive_amount} {item.receive_currency}</small></td><td data-label={t('admin.status')}><span className="badge">{t('status.'+item.status)}</span><small>{t('status.'+item.compliance_status) === 'status.'+item.compliance_status ? item.compliance_status : t('status.'+item.compliance_status)}</small></td><td data-label={t('admin.date')}>{new Date(item.created_at).toLocaleString(locale)}</td><td data-label={t('admin.actions')}>{item.status === 'approved' && !item.payout_public_id ? <ActionButton icon="check" label={t('remittances.executePayout')} onClick={() => executeDelivery(item)} /> : item.payout_public_id ? <span className="muted">{item.payout_delivery_confirmed_at ? t('admin.delivered') : t('admin.deliveryPending')}</span> : <span className="muted">—</span>}</td></tr>)}{filteredAudit.length === 0 && <tr><td colSpan={6}><em>{t('admin.noFilterResults')}</em></td></tr>}</tbody></table></div>}</section></div>{showUserDetail && currentUserDetail && <UserDetailModal user={currentUserDetail} onClose={() => { setShowUserDetail(false); setCurrentUserDetail(null); }} />}</>;
}

// -----------------------------------------------------------------------------
// Administración · Temas de la plataforma
// El tema elegido aquí se guarda como ajuste global (`appearance.theme`) y se
// aplica a toda la plataforma (landing, panel del cliente y administración).
// La vista previa se aplica en vivo, sin guardar, hasta confirmar.
// -----------------------------------------------------------------------------
function AdminThemes({ userId }: { userId: string }) {
  const t = useT();
  const [saved, setSaved] = useState<ThemeId | null>(null);
  const [preview, setPreview] = useState<ThemeId | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let active = true;
    api.adminSettings(userId)
      .then((response) => {
        if (!active) return;
        const setting = response.settings.find((item) => item.key === THEME_SETTING_KEY);
        const current = normalizeTheme(setting?.value);
        setSaved(current);
        setPreview(current);
      })
      .catch(() => undefined);
    return () => { active = false; };
  }, [userId]);

  const active = preview ?? saved;
  const choose = (id: ThemeId) => {
    setPreview(id);
    applyTheme(id);
  };
  const reset = () => {
    const next = saved ?? getInitialTheme();
    setPreview(saved);
    applyTheme(next);
  };
  const save = () => void (async () => {
    if (!preview) return;
    setBusy(true);
    try {
      const response = await api.updateAdminSettings(userId, { [THEME_SETTING_KEY]: preview });
      const setting = response.settings.find((item) => item.key === THEME_SETTING_KEY);
      const stored = normalizeTheme(setting?.value) ?? preview;
      setSaved(stored);
      setPreview(stored);
      applyTheme(stored, { persist: 'platform' });
      notifySuccess(t('admin.themeSaved'));
    } catch (error) {
      notifyError((error as Error).message || t('common.error'));
    } finally {
      setBusy(false);
    }
  })();

  return <section className="card">
    <div className="section-heading">
      <div><div className="eyebrow">{t('admin.appearance')}</div><h2>{t('admin.themes')}</h2></div>
      <span className="badge">{active ? t(themeById(active).labelKey) : t('common.loading')}</span>
    </div>
    <p className="muted">{t('admin.themeHint')}</p>
    <div className="theme-grid" role="radiogroup" aria-label={t('admin.themes')}>
      {THEMES.map((option) => {
        const selected = active === option.id;
        return <button
          key={option.id}
          type="button"
          role="radio"
          aria-checked={selected}
          className={selected ? 'theme-card is-selected' : 'theme-card'}
          onClick={() => choose(option.id)}
        >
          <span className={`theme-preview ${option.id}`} aria-hidden="true">
            <span className="theme-preview-bar" />
            <span className="theme-preview-card" />
            <span className="theme-preview-card small" />
          </span>
          <span className="theme-card-body">
            <strong>{t(option.labelKey)}</strong>
            <small>{t(option.taglineKey)}</small>
            <span className="theme-swatches" aria-hidden="true">{option.swatches.map((color) => <i key={color} style={{ background: color }} />)}</span>
          </span>
          {selected && <span className="theme-check" aria-hidden="true">✓</span>}
        </button>;
      })}
    </div>
    <div className="settings-actions">
      <button type="button" onClick={save} disabled={busy || !preview || preview === saved}>{busy ? t('common.saving') : t('admin.themeSave')}</button>
      <button type="button" className="secondary" onClick={reset} disabled={busy || !preview || preview === saved}>{t('admin.themeReset')}</button>
    </div>
    <p className="muted theme-note">{t('admin.themeNote')}</p>
  </section>;
}

function SettingsGroup({ title, settings, onChange }: { title: string; settings: PlatformSetting[]; onChange: (key: string, value: string | number | boolean) => void }) {
  const t = useT();
  return <section className="settings-group"><h3>{title}</h3>{settings.map((setting) => <label key={setting.key}>{setting.label}{setting.type === 'boolean' ? <span className="toggle-row"><input type="checkbox" checked={Boolean(setting.value)} onChange={(event) => onChange(setting.key, event.target.checked)} /><span>{setting.value ? t('admin.enabled') : t('admin.disabled')}</span></span> : setting.type === 'enum' ? <Select value={String(setting.value)} onChange={(value) => onChange(setting.key, value)} options={(setting.options ?? []).map((option) => ({ value: option, label: option === 'official' ? t('admin.officialRate') : option === 'admin_override' ? t('admin.adminRate') : option }))} /> : <input type={setting.type === 'integer' ? 'number' : 'text'} inputMode={setting.type === 'integer' ? 'numeric' : 'decimal'} value={String(setting.value)} onChange={(event) => onChange(setting.key, event.target.value)} />}</label>)}</section>;
}

function UserDetailModal({ user, onClose }: { user: AdminUser; onClose: () => void }): JSX.Element {
  const t = useT();

  return <Modal onClose={onClose} labelledBy="user-detail-title">
      <div className="section-heading details-modal-heading">
        <div>
          <span className="eyebrow">{t('admin.users')}</span>
          <h2 id="user-detail-title">{t('admin.userDetails')}</h2>
        </div>
        <button type="button" className="secondary compact-button" onClick={onClose}>{t('common.close')}</button>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('admin.email')}</span>
        <span className="detail-value">{user.email}</span>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('admin.fullName')}</span>
        <span className="detail-value">{user.full_name || t('admin.noName')}</span>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('admin.role')}</span>
        <span className="detail-value">{t('role.' + user.role)}</span>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('admin.status')}</span>
        <span className="detail-value">{user.status === 'active' ? t('status.active') : t('status.suspended')}</span>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('admin.lastLogin')}</span>
        <span className="detail-value">{user.last_login_at ? new Date(user.last_login_at).toLocaleString() : t('common.never')}</span>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('nav.remittances')}</span>
        <span className="detail-value">{user.remittance_count}</span>
      </div>
      <div className="detail-row">
        <span className="detail-label">{t('common.userId')}</span>
        <span className="detail-value">{user.public_id}</span>
      </div>
  </Modal>;
}

function StatusBadge({status}:{status:string}) {
  const t = useT();
  const normalized=(status||'pending').toLowerCase();
  const tone=['completed','approved','active','verified','success','received'].includes(normalized)?'success':['rejected','failed','cancelled','error'].includes(normalized)?'danger':['pending_review','compliance_review','awaiting_payment','liquidity_review','pending'].includes(normalized)?'warning':'info';
  return <span className={`status-pill status-${tone}`}>{t(`status.${normalized}`) === `status.${normalized}` ? status.replace(/_/g,' ') : t(`status.${normalized}`)}</span>;
}

function NavButton({ active, onClick, children, icon }: { active: boolean; onClick: () => void; children: React.ReactNode; icon?: string }) { return <button className={active ? 'nav-button active' : 'nav-button'} aria-current={active ? 'page' : undefined} onClick={onClick}>{icon && <Icon name={icon} />}<span className="nav-button-label">{children}</span></button>; }
/** Wrapper del sistema centralizado de logos; el contexto resuelve la variante. */
function Brand({ context = 'header', responsive = false }: { context?: LogoContext; responsive?: boolean }) { return <Logo context={context} responsive={responsive} />; }
function LanguageFlag({ language, className = '' }: { language: Language; className?: string }) {
  const cls = `language-flag ${className}`.trim();
  if (language === 'es') {
    return <svg className={cls} viewBox="0 0 30 20" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
      <rect width="30" height="20" fill="#AA151B" />
      <rect y="5" width="30" height="10" fill="#F1BF00" />
    </svg>;
  }
  if (language === 'ru') {
    return <svg className={cls} viewBox="0 0 30 20" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
      <rect width="30" height="20" fill="#fff" />
      <path d="M0 6.67h30v6.66H0z" fill="#0039A6" />
      <path d="M0 13.33h30V20H0z" fill="#D52B1E" />
    </svg>;
  }
  return <svg className={cls} viewBox="0 0 60 30" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
    <rect width="60" height="30" fill="#012169" />
    <path d="M0 0 60 30M60 0 0 30" stroke="#fff" strokeWidth="8" />
    <path d="M0 0 60 30M60 0 0 30" stroke="#C8102E" strokeWidth="4" />
    <path d="M30 0v30M0 15h60" stroke="#fff" strokeWidth="12" />
    <path d="M30 0v30M0 15h60" stroke="#C8102E" strokeWidth="7" />
  </svg>;
}

function LanguageSelect({ language, onChange }: { language: Language; onChange: (language: Language) => void }) {
  const t = useT();
  const options = Object.keys(languageNames) as Language[];
  const [open, setOpen] = useState(false);
  const [activeIndex, setActiveIndex] = useState(() => options.indexOf(language));
  const rootRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const itemRefs = useRef<Array<HTMLButtonElement | null>>([]);
  const listId = `language-listbox-${useId().replace(/[:]/g, '')}`;
  const exonyms: Record<Language, string> = {
    es: t('common.languageSpanish'),
    ru: t('common.languageRussian'),
    en: t('common.languageEnglish'),
  };

  const focusOption = (index: number) => {
    const next = (index + options.length) % options.length;
    setActiveIndex(next);
    itemRefs.current[next]?.focus();
  };
  const closeMenu = (restoreFocus = true) => {
    setOpen(false);
    if (restoreFocus) triggerRef.current?.focus();
  };
  const choose = (option: Language) => {
    onChange(option);
    closeMenu();
  };
  const openMenu = () => {
    const index = options.indexOf(language);
    setActiveIndex(index);
    setOpen(true);
    requestAnimationFrame(() => itemRefs.current[index]?.focus());
  };

  useEffect(() => {
    if (!open) return;
    const onPointerDown = (event: PointerEvent) => {
      if (rootRef.current && !rootRef.current.contains(event.target as Node)) setOpen(false);
    };
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setOpen(false);
        triggerRef.current?.focus();
      }
    };
    document.addEventListener('pointerdown', onPointerDown);
    document.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('pointerdown', onPointerDown);
      document.removeEventListener('keydown', onKeyDown);
    };
  }, [open]);

  useEffect(() => {
    if (!open) setActiveIndex(options.indexOf(language));
  }, [language, open]);

  const onTriggerKey = (event: ReactKeyboardEvent<HTMLButtonElement>) => {
    if (!['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(event.key)) return;
    event.preventDefault();
    openMenu();
  };
  const onOptionKey = (event: ReactKeyboardEvent<HTMLButtonElement>, index: number) => {
    if (event.key === 'ArrowDown') { event.preventDefault(); focusOption(index + 1); }
    else if (event.key === 'ArrowUp') { event.preventDefault(); focusOption(index - 1); }
    else if (event.key === 'Home') { event.preventDefault(); focusOption(0); }
    else if (event.key === 'End') { event.preventDefault(); focusOption(options.length - 1); }
    else if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); choose(options[index]); }
    else if (event.key === 'Escape') { event.preventDefault(); closeMenu(); }
    else if (event.key === 'Tab') setOpen(false);
  };

  return <div className={`language-picker${open ? ' is-open' : ''}`} ref={rootRef}>
    <button ref={triggerRef} type="button" className="language-trigger" aria-haspopup="listbox" aria-expanded={open}
      aria-controls={listId} aria-label={`${t('common.language')}: ${languageNames[language]}`}
      onClick={() => (open ? setOpen(false) : openMenu())} onKeyDown={onTriggerKey}>
      <span className="language-trigger-flag" aria-hidden="true"><LanguageFlag language={language} /></span>
      <span className="language-trigger-code" aria-hidden="true">{language.toUpperCase()}</span>
      <svg className="language-trigger-chevron" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" /></svg>
    </button>
    {open && <div className="language-menu" role="listbox" id={listId} aria-label={t('common.language')}>
      {options.map((option, index) => {
        const selected = option === language;
        return <button key={option} ref={(node) => { itemRefs.current[index] = node; }} type="button" role="option"
          aria-selected={selected} tabIndex={index === activeIndex ? 0 : -1} lang={option}
          className={`language-option${selected ? ' is-selected' : ''}`} onClick={() => choose(option)}
          onKeyDown={(event) => onOptionKey(event, index)}>
          <span className="language-option-flag" aria-hidden="true"><LanguageFlag language={option} /></span>
          <span className="language-option-text"><strong>{languageNames[option]}</strong><small>{exonyms[option]}</small></span>
          <span className="language-option-check" aria-hidden="true">{selected ? <Icon name="check" /> : null}</span>
        </button>;
      })}
    </div>}
  </div>;
}
function ThemeToggle({ theme, onChange }: { theme: ThemeId; onChange: (theme: ThemeId) => void }) {
  const t = useT();
  const isDark = themeById(theme).mode === 'dark';
  const label = isDark ? t('common.themeLight') : t('common.themeDark');
  return <button type="button" className="theme-toggle" onClick={() => onChange(toggleMode(theme))} aria-label={t('common.themeToggle')} title={label} aria-pressed={isDark}><svg className="theme-toggle-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{isDark ? <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" /> : <><circle cx="12" cy="12" r="4" /><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" /></>}</svg></button>;
}

function NotificationBell({ userId, unreadCount, onUnreadChange, onViewAll }: { userId: string; unreadCount: number; onUnreadChange: (n: number) => void; onViewAll: () => void }) {
  const t = useT();
  const [open, setOpen] = useState(false);
  const [items, setItems] = useState<AppNotification[]>([]);
  const [loading, setLoading] = useState(false);
  const containerRef = useRef<HTMLDivElement | null>(null);

  const load = async () => {
    setLoading(true);
    try {
      const data = await api.notifications(userId, 8);
      setItems(data.items || []);
      onUnreadChange(data.unread_count || 0);
    } catch {
      // ignore
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (!open) return;
    void load();
  }, [open, userId]);

  useEffect(() => {
    if (!open) return;
    const onDoc = (event: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) setOpen(false);
    };
    const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape') setOpen(false); };
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('mousedown', onDoc); document.removeEventListener('keydown', onKey); };
  }, [open]);

  const markRead = async (id: string) => {
    try {
      await api.markNotificationRead(userId, id);
      await load();
    } catch {
      // ignore
    }
  };
  const markAll = async () => {
    try {
      await api.markAllNotificationsRead(userId);
      await load();
    } catch {
      // ignore
    }
  };

  return <div className="notification-bell" ref={containerRef}>
    <button type="button" className="notification-bell-button" aria-label={t('nav.notifications')} aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
      <Icon name="bell" />
      {unreadCount > 0 && <span className="notification-bell-badge" aria-hidden="true">{unreadCount > 99 ? '99+' : unreadCount}</span>}
    </button>
    {open && <div className="notification-dropdown" role="menu" aria-label={t('nav.notifications')}>
      <div className="notification-dropdown-head">
        <strong>{t('notifications.title')}</strong>
        <div className="notification-dropdown-actions">
          <button type="button" className="text-button" onClick={() => void markAll()} disabled={unreadCount === 0}>{t('notifications.markAllRead')}</button>
        </div>
      </div>
      <div className="notification-dropdown-body">
        {loading ? <p className="muted">{t('common.loading')}</p>
          : items.length === 0 ? <p className="muted">{t('notifications.empty')}</p>
          : items.map((item) => (
            <button key={item.public_id} type="button" className={`notification-dropdown-item ${item.is_read ? 'is-read' : 'is-unread'}`} onClick={() => { if (!item.is_read) void markRead(item.public_id); }}>
              <span className="notification-dropdown-title">{item.title}</span>
              <span className="notification-dropdown-text">{item.body}</span>
              <small>{new Date(item.created_at).toLocaleString()}</small>
            </button>
          ))}
      </div>
      <div className="notification-dropdown-foot">
        <button type="button" className="text-button" onClick={() => { setOpen(false); onViewAll(); }}>{t('notifications.viewAll')}</button>
      </div>
    </div>}
  </div>;
}

function Header({ language, onLanguageChange, theme, onThemeChange, notification, menuControl, actions }: { language: Language; onLanguageChange: (language: Language) => void; theme: ThemeId; onThemeChange: (theme: ThemeId) => void; notification?: { userId: string; unreadCount: number; onUnreadChange: (n: number) => void; onViewAll: () => void }; menuControl?: { open: boolean; toggle: () => void }; actions?: React.ReactNode }) {
  const t = useT();
  return <header className={menuControl ? 'app-header has-menu-toggle' : 'app-header'}>
    <div className="header-start">
      {menuControl && <button type="button" className="menu-toggle header-menu-toggle" aria-label={menuControl.open ? t('nav.closeMenu') : t('nav.openMenu')} aria-expanded={menuControl.open} aria-controls="app-menu" onClick={menuControl.toggle}><span /><span /><span /></button>}
      <Brand responsive />
    </div>
    <div className="header-tools">
      {actions}
      <span className="sandbox"><i /> {translate(language, 'common.sandbox')}</span>
      <span className="header-appearance"><LanguageSelect language={language} onChange={onLanguageChange} /><ThemeToggle theme={theme} onChange={onThemeChange} /></span>
      {notification && <NotificationBell userId={notification.userId} unreadCount={notification.unreadCount} onUnreadChange={notification.onUnreadChange} onViewAll={notification.onViewAll} />}
    </div>
  </header>;
}
function RateTicker() {
  const t = useT();
  const language = useLanguage();
  const locale = localeFor(language);
  const [rubToCup, setRubToCup] = useState<ExchangeRate | null>(null);
  const [cupToRub, setCupToRub] = useState<ExchangeRate | null>(null);
  const [error, setError] = useState('');
  useEffect(() => {
    const load = () => api.bothExchangeRates().then(([r2c, c2r]) => { setRubToCup(r2c); setCupToRub(c2r); setError(''); }).catch((reason: Error) => setError(reason.message));
    load();
    window.addEventListener('sederg:rates-updated', load);
    return () => window.removeEventListener('sederg:rates-updated', load);
  }, []);
  if (error) return <div className="alert brand-state"><Logo context="error" decorative /><span>{t('rate.unavailable')}</span></div>;
  if (!rubToCup || !cupToRub) return <div className="muted brand-state"><Logo context="loading" decorative /><span>{t('rate.loading')}</span></div>;
  const legs = [
    { rate: rubToCup, label: t('rate.rubToCup'), quote: 'CUP', base: 'RUB' },
    { rate: cupToRub, label: t('rate.cupToRub'), quote: 'RUB', base: 'CUP' },
  ];
  const groups = [0, 1].map((copy) => (
    <div className="rate-ticker-group" key={copy} aria-hidden={copy === 1}>
      {legs.map(({ rate, label, quote, base }) => {
        const variation = variationFromApi(rate);
        const hintKey = variation.direction === 'up' ? 'landing.rateVariationUp'
          : variation.direction === 'down' ? 'landing.rateVariationDown'
            : variation.direction === 'flat' ? 'landing.rateVariationFlat'
              : 'landing.rateVariationUnknown';
        return <span className="rate-ticker-item" key={`${copy}-${base}-${quote}`}>
          <strong>{label}: {rate.rate} {quote} por {base}</strong>
          <span className={`rate-ticker-change ${variation.direction}`} title={t(hintKey)}>{variationArrow(variation.direction)} {variationText(variation, locale, t(hintKey))}</span>
          <span>{rate.source_label} · {rate.effective_date}</span>
        </span>;
      })}
    </div>
  ));
  return <div className="rate-ticker" role="status"><div className="rate-ticker-track">{groups}</div></div>;
}
function Alert({ text }: { text: string }) { return <div className="alert brand-state"><Logo context="error" decorative /><span>{text}</span></div>; }
function isValidCardNumber(value: string) {
  const digits = value.replace(/\D/g, '');
  if (!/^\d{12,19}$/.test(digits)) return false;
  let sum = 0;
  let alternate = false;
  for (let index = digits.length - 1; index >= 0; index--) {
    let digit = Number(digits[index]);
    if (alternate) { digit *= 2; if (digit > 9) digit -= 9; }
    sum += digit;
    alternate = !alternate;
  }
  return sum % 10 === 0;
}
function formatInputMask(value: string, mask?: 'phone' | 'card' | 'account') {
  if (!mask) return value;
  const digits = value.replace(/\D/g, '');
  if (mask === 'card') return digits.slice(0, 19).replace(/(.{4})/g, '$1 ').trim();
  if (mask === 'account') return digits.slice(0, 34).replace(/(.{4})/g, '$1 ').trim();
  const plus = value.trim().startsWith('+') ? '+' : '';
  return plus + digits.slice(0, 15).replace(/(\d{3})(?=\d)/g, '$1 ').trim();
}
function Field({ name, label, type = 'text', defaultValue, value, onChange, placeholder, inputMode, pattern, required = true, mask, error, hint, maxLength, autoComplete, id, min, max }: { name: string; label: string; type?: string; defaultValue?: string; value?: string; onChange?: (event: ChangeEvent<HTMLInputElement>) => void; placeholder?: string; inputMode?: 'text' | 'numeric' | 'tel' | 'email' | 'url' | 'search' | 'decimal'; pattern?: string; required?: boolean; mask?: 'phone' | 'card' | 'account'; error?: string; hint?: string; maxLength?: number; autoComplete?: string; id?: string; min?: string; max?: string }) {
  const language = useLanguage();
  const handleChange = (event: ChangeEvent<HTMLInputElement>) => {
    if (mask) event.currentTarget.value = formatInputMask(event.currentTarget.value, mask);
    onChange?.(event);
  };
  const fieldId = id ?? `field-${name}`;
  const errorId = name + '-error';
  const hintId = name + '-hint';
  const describedBy = [hint ? hintId : null, error ? errorId : null].filter(Boolean).join(' ') || undefined;
  if (type === 'date') {
    return <label className={error ? 'field-error' : undefined} htmlFor={fieldId}>{label}{required && <> <RequiredMark /></>}
      <DatePicker
        id={fieldId}
        name={name}
        language={language}
        required={required}
        value={value}
        defaultValue={defaultValue}
        min={min}
        max={max}
        invalid={!!error}
        describedBy={describedBy}
        onChange={(next) => onChange?.({ target: { value: next } } as unknown as ChangeEvent<HTMLInputElement>)}
      />
      {hint && <small className="field-hint" id={hintId}>{hint}</small>}
      {error && <small className="field-error-message" id={errorId} role="alert">{error}</small>}
    </label>;
  }
  return <label className={error ? 'field-error' : undefined} htmlFor={fieldId}>{label}{required && <> <RequiredMark /></>}<input id={fieldId} required={required} aria-required={required || undefined} name={name} type={type} defaultValue={mask ? formatInputMask(defaultValue ?? '', mask) : defaultValue} value={value === undefined ? undefined : (mask ? formatInputMask(value, mask) : value)} onChange={handleChange} placeholder={placeholder} inputMode={inputMode} pattern={pattern} maxLength={maxLength} autoComplete={autoComplete} aria-invalid={!!error || undefined} aria-describedby={describedBy} aria-errormessage={error ? errorId : undefined} min={min} max={max} />{hint && <small className="field-hint" id={hintId}>{hint}</small>}{error && <small className="field-error-message" id={errorId} role="alert">{error}</small>}</label>;
}
function Stat({ label, value }: { label: string; value: string }) { return <div className="stat"><span>{label}</span><strong>{value}</strong></div>; }


function FundingMethodConfiguration({ userId, method, run, onSaved }: { userId: string; method: FundingMethod; run: (action: () => Promise<void>) => Promise<void>; onSaved: () => void }) {
  const t = useT();
  const [editing, setEditing] = useState(false);
  const [payeePhone, setPayeePhone] = useState('');
  const [accountNumber, setAccountNumber] = useState('');
  const [purpose, setPurpose] = useState('Fondeo SEDERG_PAY');
  const [qrFormat, setQrFormat] = useState('transfermovil_etecsa');
  const [showOpenAppButton, setShowOpenAppButton] = useState(true);

  const isTm = method.code === 'cu_bank_transfer';
  const cfg = (method.configuration ?? {}) as Record<string, any>;

  useEffect(() => {
    setPayeePhone(String(cfg.payee_phone ?? ''));
    setAccountNumber(String(cfg.account_number ?? ''));
    setPurpose(String(cfg.purpose ?? 'Fondeo SEDERG_PAY'));
    setQrFormat(String(cfg.qr_format ?? 'transfermovil_etecsa'));
    setShowOpenAppButton(cfg.show_open_app_button !== false);
  }, [method.code, method.configuration]);

  const save = () => void run(async () => {
    const base = (method.configuration ?? {}) as Record<string, any>;
    const next = isTm
      ? { ...base, qr_format: qrFormat, show_open_app_button: showOpenAppButton }
      : { ...base, payee_phone: payeePhone.trim(), account_number: accountNumber.trim(), purpose: purpose.trim() };
    await api.updateFundingMethod(userId, method.code, Boolean(method.is_active), next);
    notifySuccess(t('funding.configSaved'));
    setEditing(false);
    onSaved();
  });

  if (isTm) {
    const shownFormat = String(cfg.qr_format ?? 'transfermovil_etecsa');
    const formatLabels: Record<string, string> = {
      transfermovil_etecsa: t('funding.formatTransferClassic'),
      tm_json: t('funding.formatTmJson'),
      tm_plain: t('funding.formatTmPlain'),
    };
    const formatDescriptions: Record<string, string> = {
      transfermovil_etecsa: t('funding.formatTransferClassicDesc'),
      tm_json: t('funding.formatTmJsonDesc'),
      tm_plain: t('funding.formatTmPlainDesc'),
    };
    return <section className="card profile-card">
      <div className="profile-header-card">
        <div className="profile-identity">
          <span className="eyebrow">{t('funding.methodEyebrow')}</span>
          <h3>{method.name}</h3>
          <p className="muted">{t('funding.tmHelp')}</p>
        </div>
        {!editing
          ? <button className="edit-button" type="button" onClick={() => setEditing(true)}><Icon name="edit"/> {t('common.edit')}</button>
          : <button className="edit-button secondary" type="button" onClick={() => setEditing(false)}><Icon name="arrow-left"/> {t('common.cancel')}</button>}
      </div>
      {!editing ? (
        <div className="profile-cards-grid">
          <article className="profile-card-item">
            <div className="card-title"><Icon name="qr"/><span>{t('funding.qrActiveFormat')}</span></div>
            <div className="card-body">
              <div className="profile-field"><span className="profile-field-label">{t('funding.format')}</span><span className="profile-field-value">{formatLabels[shownFormat] ?? shownFormat}</span></div>
              <div className="profile-field"><span className="profile-field-label">{t('funding.detail')}</span><span className="profile-field-value">{formatDescriptions[shownFormat] ?? t('funding.configuredFormat')}</span></div>
              <div className="profile-field"><span className="profile-field-label">{t('funding.openAppButton')}</span><span className="profile-field-value">{cfg.show_open_app_button !== false ? t('funding.visible') : t('funding.hidden')}</span></div>
            </div>
          </article>
        </div>
      ) : (
        <form className="modern-form" onSubmit={(e) => { e.preventDefault(); save(); }}>
          <div className="form-grid">
            <label className="funding-full">{t('funding.qrFormatLabel')}
              <Select value={qrFormat} onChange={setQrFormat} options={[
                { value: 'transfermovil_etecsa', label: t('funding.formatTransferClassic') },
                { value: 'tm_json', label: t('funding.formatTmJson') },
                { value: 'tm_plain', label: t('funding.formatTmPlain') },
              ]} />
            </label>
            <div className="funding-full muted" style={{ fontSize: '.85rem', lineHeight: 1.5 }}>
              <strong>{t('funding.apkDetails')}</strong>
              <ul style={{ margin: '8px 0 0 18px' }}>
                <li><strong>TRANSFERMOVIL_ETECSA</strong>: `TRANSFERMOVIL_ETECSA,TRANSFERENCIA,cuenta,móvil`.</li>
                <li><strong>JSON</strong>: `{`id_transaccion, importe, moneda, numero_proveedor, version`}` (JSONCompleteFields).</li>
                <li><strong>Texto plano</strong>: `cuenta,importe,moneda,numero_proveedor,version` (TEXTPLAINCompleteFields).</li>
              </ul>
            </div>
            <label className="funding-full" style={{ display: 'flex', gap: 10, alignItems: 'flex-start' }}>
              <input type="checkbox" checked={showOpenAppButton} onChange={(event) => setShowOpenAppButton(event.target.checked)} style={{ marginTop: 3 }} />
              <span>
                <strong>{t('funding.showOpenApp')}</strong>
                <div className="muted" style={{ fontSize: '.85rem', lineHeight: 1.5 }}>{t('funding.showOpenAppHelp')}</div>
              </span>
            </label>
          </div>
          <div className="form-actions">
            <button type="button" className="secondary" onClick={() => setEditing(false)}>{t('common.cancel')}</button>
            <button type="submit"><Icon name="check"/> {t('funding.saveConfig')}</button>
          </div>
        </form>
      )}
    </section>;
  }

  const shownPhone = String(cfg.payee_phone ?? '').trim() || '—';
  const shownAccount = String(cfg.account_number ?? '').trim() || '—';
  const shownPurpose = String(cfg.purpose ?? 'Fondeo SEDERG_PAY').trim() || 'Fondeo SEDERG_PAY';

  return <section className="card profile-card">
    <div className="profile-header-card">
      <div className="profile-identity">
        <span className="eyebrow">{t('funding.methodEyebrow')}</span>
        <h3>{method.name}</h3>
        <p className="muted">{t('funding.p2pTitle')}</p>
      </div>
      {!editing
        ? <button className="edit-button" type="button" onClick={() => setEditing(true)}><Icon name="edit"/> {t('common.edit')}</button>
        : <button className="edit-button secondary" type="button" onClick={() => setEditing(false)}><Icon name="arrow-left"/> {t('common.cancel')}</button>}
    </div>
    {!editing ? (
      <div className="profile-cards-grid">
        <article className="profile-card-item">
          <div className="card-title"><Icon name="user"/><span>{t('funding.p2pBeneficiaryAccount')}</span></div>
          <div className="card-body">
            <div className="profile-field"><span className="profile-field-label">{t('funding.payeePhone')}</span><span className="profile-field-value">{shownPhone}</span></div>
            <div className="profile-field"><span className="profile-field-label">{t('funding.accountNumber')}</span><span className="profile-field-value">{shownAccount}</span></div>
            <div className="profile-field"><span className="profile-field-label">{t('funding.paymentPurpose')}</span><span className="profile-field-value">{shownPurpose}</span></div>
            <div className="profile-field"><span className="profile-field-label">{t('funding.transferReference')}</span><span className="profile-field-value">{t('funding.autoGenerated')}</span></div>
          </div>
        </article>
      </div>
    ) : (
      <form className="modern-form" onSubmit={(e) => { e.preventDefault(); save(); }}>
        <div className="form-grid">
          <label className="funding-full">{t('funding.payeePhoneDigits')}<input value={payeePhone} onChange={(event) => setPayeePhone(event.target.value)} placeholder="79001234567" inputMode="tel" /></label>
          <label className="funding-full">{t('funding.beneficiaryAccountNumber')}<input value={accountNumber} onChange={(event) => setAccountNumber(event.target.value)} placeholder={t('funding.optional')} /></label>
          <label className="funding-full">{t('funding.paymentPurpose')}<input value={purpose} onChange={(event) => setPurpose(event.target.value)} /></label>
          <label className="funding-full">{t('funding.transferReference')}<input value={t('funding.autoGenerated')} readOnly disabled /></label>
        </div>
        <div className="form-actions">
          <button type="button" className="secondary" onClick={() => setEditing(false)}>{t('common.cancel')}</button>
          <button type="submit"><Icon name="check"/> {t('funding.saveConfig')}</button>
        </div>
      </form>
    )}
  </section>;
}

function TransfermovilAccountInfo({ accounts, methods }: { accounts: FundingAccount[]; methods?: FundingMethod[] }) {
  const t = useT();
  const cupAccounts = accounts.filter(account => account.country_code === 'CU' && account.currency_code === 'CUP' && account.status === 'active');
  const selected = cupAccounts.find(account => (account.methods ?? '').split(',').includes('cu_bank_transfer')) ?? cupAccounts[0];
  const phone = selected?.confirmation_phone?.trim() || '';
  const providerNumber = selected?.tm_provider_number?.trim() || '';
  const ready = Boolean(selected && phone.length === 8);
  const deepLinkReady = ready && /^\d{1,12}$/.test(providerNumber);
  const tmMethod = (methods ?? []).find(m => m.code === 'cu_bank_transfer');
  const qrFormat = String((tmMethod?.configuration as Record<string, any> | undefined)?.qr_format ?? 'transfermovil_etecsa');
  const qrFormatLabels: Record<string, string> = {
    transfermovil_etecsa: 'TRANSFERMOVIL_ETECSA,TRANSFERENCIA,cuenta,móvil',
    tm_json: 'JSON: id_transaccion, importe, moneda, numero_proveedor, version',
    tm_plain: 'Texto plano: cuenta,importe,moneda,numero_proveedor,version',
  };

  return <section className="card profile-card">
    <div className="profile-header-card">
      <div className="profile-identity">
        <span className="eyebrow">{t('funding.cuToRuMethod')}</span>
        <h3>{t('funding.tmTitle')}</h3>
        <p className="muted">{t('funding.tmInfoHelp')}</p>
      </div>
      <span className={`status-pill ${deepLinkReady ? 'status-success' : 'status-warning'}`}>{deepLinkReady ? t('funding.qrReady') : ready ? t('funding.qrReadyNoProvider') : t('funding.configureAccount')}</span>
    </div>
    <div className="profile-cards-grid">
      <article className="profile-card-item">
        <div className="card-title"><Icon name="user"/><span>{t('funding.qrDeepLinkData')}</span></div>
        <div className="card-body">
          <div className="profile-field"><span className="profile-field-label">{t('funding.cupActiveAccount')}</span><span className="profile-field-value">{selected?.account_mask ?? '—'}</span></div>
          <div className="profile-field"><span className="profile-field-label">{t('funding.confirmationPhone')}</span><span className="profile-field-value">{phone || '—'}</span></div>
          <div className="profile-field"><span className="profile-field-label">{t('funding.providerNumberOnline')}</span><span className="profile-field-value">{providerNumber || '—'}</span></div>
          <div className="profile-field"><span className="profile-field-label">{t('funding.qrFormat')}</span><span className="profile-field-value">{qrFormatLabels[qrFormat] ?? qrFormat}</span></div>
          {!ready && <p className="muted">{t('funding.cupAccountHelp')}</p>}
          {ready && !deepLinkReady && <p className="muted">{t('funding.providerHelp')}</p>}
        </div>
      </article>
    </div>
  </section>;
}

function FundingAccountEditor({ userId, account, methods, run, onSaved, onCancel }: { userId: string; account: FundingAccount; methods: FundingMethod[]; run: (action: () => Promise<void>) => Promise<void>; onSaved: () => void; onCancel: () => void }) {
  const t = useT();
  const [bankCode, setBankCode] = useState(account.bank_code);
  const [bankName, setBankName] = useState(account.bank_name);
  const [accountType, setAccountType] = useState(account.account_type);
  const [legalEntityName, setLegalEntityName] = useState(account.legal_entity_name ?? '');
  const [accountIdentifier, setAccountIdentifier] = useState('');
  const [routingIdentifier, setRoutingIdentifier] = useState('');
  const [confirmationPhone, setConfirmationPhone] = useState(account.confirmation_phone ?? '');
  const [tmProviderNumber, setTmProviderNumber] = useState(account.tm_provider_number ?? '');
  const [notes, setNotes] = useState(account.notes ?? '');
  const [selectedMethods, setSelectedMethods] = useState<string[]>(() => (account.methods ?? '').split(',').filter(Boolean));
  const [saving, setSaving] = useState(false);
  const compatible = methods.filter(method => method.country_code === account.country_code);
  const isCup = account.country_code === 'CU' && account.currency_code === 'CUP';
  const toggle = (code: string) => setSelectedMethods(old => old.includes(code) ? old.filter(item => item !== code) : [...old, code]);

  const save = () => void run(async () => {
    if (!selectedMethods.length) { notifyError(t('funding.errMethods')); return; }
    const identifier = accountIdentifier.replace(/\s/g, '');
    if (isCup && identifier && identifier.replace(/\D/g, '').length !== 16) {
      notifyError(t('funding.errCup16'));
      return;
    }
    const phone = confirmationPhone.replace(/\D/g, '');
    if (phone && phone.length !== 8) { notifyError(t('funding.errPhone8')); return; }
    const providerNumber = tmProviderNumber.replace(/\D/g, '');
    if (providerNumber && !/^\d{1,12}$/.test(providerNumber)) { notifyError(t('funding.errProvider')); return; }
    const body: Record<string, unknown> = {
      bank_code: bankCode, bank_name: bankName, account_type: accountType,
      legal_entity_name: legalEntityName || null, confirmation_phone: phone || null, tm_provider_number: providerNumber || null,
      methods: selectedMethods, notes,
    };
    if (identifier) body.account_identifier = identifier;
    if (routingIdentifier.trim()) body.routing_identifier = routingIdentifier.replace(/\s/g, '');
    setSaving(true);
    try {
      await api.updateFundingAccount(userId, account.public_id, body);
      notifySuccess(t('funding.accountUpdated'));
      onSaved();
    } finally { setSaving(false); }
  });

  return <form className="funding-account-form funding-account-editor" onSubmit={event => { event.preventDefault(); save(); }}>
    <RequiredLegend label={t('form.requiredLegend')} className="funding-full" />
    <label>{t('funding.bank')}<RequiredMark/><input value={bankName} onChange={event => setBankName(event.target.value)} required aria-required="true" /></label>
    <label>{t('funding.bankCode')}<RequiredMark/><input value={bankCode} onChange={event => setBankCode(event.target.value)} required aria-required="true" /></label>
    <label>{t('funding.accountType')}<RequiredMark/><input value={accountType} onChange={event => setAccountType(event.target.value)} required aria-required="true" /></label>
    <label>{t('funding.legalName')}<input value={legalEntityName} onChange={event => setLegalEntityName(event.target.value)} /></label>
    <label className="funding-full">{t('funding.accountIdentifier')}<input value={accountIdentifier} onChange={event => setAccountIdentifier(event.target.value)} placeholder={isCup ? t('funding.accountIdentifierKeepCup') : t('funding.accountIdentifierKeep')} autoComplete="off" />{isCup && <small className="muted">{t('funding.accountEncryptedHelp')}</small>}</label>
    <label className="funding-full">{t('funding.routing')}<input value={routingIdentifier} onChange={event => setRoutingIdentifier(event.target.value)} placeholder={t('funding.accountIdentifierKeep')} autoComplete="off" /></label>
    {isCup && <label className="funding-full">{t('funding.confirmationPhoneOptional')}<input value={confirmationPhone} onChange={event => setConfirmationPhone(event.target.value)} placeholder="55820206" inputMode="tel" /></label>}
    {isCup && <label className="funding-full">{t('funding.tmProvider')}<input value={tmProviderNumber} onChange={event => setTmProviderNumber(event.target.value.replace(/\D/g, ''))} placeholder="Ej. 300225" inputMode="numeric" /><small className="muted">{t('funding.tmProviderHelp')} <code>tm_compra_en_linea</code></small></label>}
    <div className="funding-full"><strong>{t('funding.compatibleMethods')}<RequiredMark/></strong>{compatible.length === 0 ? <p className="muted">{t('funding.noMethods')}</p> : compatible.map(method => <label className="funding-checkbox" key={method.code}><input type="checkbox" checked={selectedMethods.includes(method.code)} onChange={() => toggle(method.code)} aria-required="true" />{method.name} <small>{method.method_type === 'instant_qr' ? t('funding.qrSandbox') : t('funding.transfer')}</small></label>)}</div>
    <label className="funding-full">{t('funding.notes')}<input value={notes} onChange={event => setNotes(event.target.value)} /></label>
    <div className="funding-full form-actions"><button type="button" className="secondary" onClick={onCancel}>{t('common.cancel')}</button><button type="submit" disabled={saving}>{saving ? t('common.saving') : t('funding.saveChanges')}</button></div>
  </form>;
}

type BankInfo = { code: string; name: string; routing?: string; legalName?: string; source?: string; short?: string; color?: string; logoUrl?: string };
const BANKS_BY_COUNTRY: Record<'RU'|'CU', BankInfo[]> = {
  RU: [
    { code: 'sberbank', name: 'Sberbank (Сбербанк)', routing: '044525225 / SABRRUMM', legalName: 'Публичное акционерное общество «Сбербанк России» (ПАО Сбербанк)', source: 'CBR/SWIFT', short: 'Sber', color: '#21A038', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/sberbank.png` },
    { code: 'vtb', name: 'VTB (ВТБ)', routing: '044525187 / VTBRRUMM', legalName: 'Банк ВТБ (публичное акционерное общество)', source: 'CBR/SWIFT', short: 'VTB', color: '#009FDF', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/vtb.svg` },
    { code: 'gazprombank', name: 'Gazprombank (Газпромбанк)', routing: '044525823 / GAZPRUMM', legalName: 'Банк ГПБ (АО)', source: 'CBR/SWIFT', short: 'GPB', color: '#0057B8', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/gazprombank.svg` },
    { code: 'alfa', name: 'Alfa-Bank (Альфа-Банк)', routing: '044525593 / ALFARUMM', legalName: 'АО «Альфа-Банк»', source: 'CBR/SWIFT', short: 'A', color: '#EF3124', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/alfa.svg` },
    { code: 'tbank', name: 'T-Bank (Т-Банк, ex Tinkoff)', routing: '044525974 / TICSRUMM', legalName: 'АО «ТБанк»', source: 'CBR/SWIFT', short: 'T', color: '#FFDD2D', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/tbank.svg` },
    { code: 'rosselkhozbank', name: 'Rosselkhozbank (Россельхозбанк)', routing: '044525219 / RUAGRUMM', legalName: 'АО «Россельхозбанк»', source: 'CBR/SWIFT', short: 'РСХБ', color: '#2E7D32', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/rshb.svg` },
    { code: 'sovcombank', name: 'Sovcombank (Совкомбанк)', routing: '044525297 / SOMRRUMM', legalName: 'ПАО «Совкомбанк»', source: 'CBR/SWIFT', short: 'Сов', color: '#0033A0', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/sovcombank.svg` },
    { code: 'promsvyazbank', name: 'Promsvyazbank (Промсвязьбанк)', routing: '044525555 / PRMSRUMM', legalName: 'ПАО «Промсвязьбанк»', source: 'CBR/SWIFT', short: 'ПСБ', color: '#F36F21', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/psb.png` },
    { code: 'raiffeisen', name: 'Raiffeisen Bank (Райффайзен Банк)', routing: '044525700 / RZBMRUMM', legalName: 'АО «Райффайзенбанк»', source: 'CBR/SWIFT', short: 'R', color: '#FFED00', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/raiffeisen.svg` },
    { code: 'rosbank', name: 'Rosbank (Росбанк)', routing: '044525256 / RSBNRUMM', legalName: 'ПАО РОСБАНК', source: 'CBR/SWIFT', short: 'RB', color: '#E31E24', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/rosbank.svg` },
    { code: 'unicredit', name: 'UniCredit Bank (ЮниКредит Банк)', routing: '044525545 / IMBKRUMM', legalName: 'АО ЮниКредит Банк', source: 'CBR/SWIFT', short: 'UC', color: '#E2001A', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/unicredit.svg` },
    { code: 'mkb', name: 'Credit Bank of Moscow (МКБ)', routing: '044525659 / MCRBRUMM', legalName: 'ПАО «Московский кредитный банк»', source: 'CBR/SWIFT', short: 'МКБ', color: '#D4002A', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/mkb.png` },
    { code: 'domrf', name: 'DOM.RF Bank (Банк ДОМ.РФ)', routing: '044525154 / JMBRRUMM', legalName: 'АО «Банк ДОМ.РФ»', source: 'CBR/SWIFT', short: 'ДОМ', color: '#1C3F94', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/domrf.png` },
  ],
  CU: [
    { code: 'bpa', name: 'Banco Popular de Ahorro (BPA)', routing: 'BPAHCUHH', legalName: 'Banco Popular de Ahorro', source: 'BCC/SWIFT', short: 'BPA', color: '#006747' },
    { code: 'bandec', name: 'Banco de Crédito y Comercio (BANDEC)', routing: 'BDCRCUHH', legalName: 'Banco de Crédito y Comercio', source: 'BCC/SWIFT', short: 'BANDEC', color: '#005BAA' },
    { code: 'banmet', name: 'Banco Metropolitano (BANMET)', routing: 'BMNBCUHH', legalName: 'Banco Metropolitano S.A.', source: 'BCC/SWIFT', short: 'BM', color: '#8B1E3F' },
    { code: 'bfi', name: 'Banco Financiero Internacional (BFI)', routing: 'BFICCUHH', legalName: 'Banco Financiero Internacional S.A.', source: 'BCC/SWIFT', short: 'BFI', color: '#003366', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/bfi.png` },
    { code: 'bnc', name: 'Banco Nacional de Cuba (BNC)', routing: 'BNACCUHH', legalName: 'Banco Nacional de Cuba', source: 'BCC/SWIFT', short: 'BNC', color: '#002A8F', logoUrl: `${import.meta.env.BASE_URL}assets/sederg-pay/banks/bnc.png` },
    { code: 'bec', name: 'Banco Exterior de Cuba (BEC)', routing: 'BEACCUHH', legalName: 'Banco Exterior de Cuba', source: 'BCC/SWIFT', short: 'BEC', color: '#0F766E' },
    { code: 'bi', name: 'Banco de Inversiones (BI)', routing: 'BICVCUHH', legalName: 'Banco de Inversiones S.A.', source: 'BCC/SWIFT', short: 'BI', color: '#B45309' },
  ],
};



function BankLogo({ bank, size = 24 }: { bank: { short?: string; color?: string; name: string; code?: string; logoUrl?: string }; size?: number }) {
  if (bank.logoUrl) {
    return <span className="bank-logo bank-logo-image" style={{ width: size, height: size, minWidth: size }} aria-hidden="true"><img src={bank.logoUrl} alt="" style={{ width: '100%', height: '100%', objectFit: 'contain' }} /></span>;
  }
  const bg = bank.color || '#64748b';
  const text = (bank.short || bank.name || '?').slice(0, 4);
  const dark = ['#FFDD2D', '#FFED00'].includes(bg) ? '#1f2937' : '#ffffff';
  return <span className="bank-logo" style={{ width: size, height: size, minWidth: size, background: bg, color: dark }} aria-hidden="true">{text}</span>;
}

function BankSelect({
  banks,
  value,
  onChange,
  valueKey,
  placeholder,
  error,
  name,
  allowEmptyOption,
  emptyLabel,
}: {
  banks: BankInfo[];
  value: string;
  onChange: (value: string, bank?: BankInfo) => void;
  valueKey: 'code' | 'name';
  placeholder?: string;
  error?: string;
  name?: string;
  allowEmptyOption?: boolean;
  emptyLabel?: string;
}) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement | null>(null);
  const selected = banks.find((b) => b[valueKey] === value);
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false); };
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('mousedown', onDoc); document.removeEventListener('keydown', onKey); };
  }, [open]);
  return <div className={`bank-select${open ? ' open' : ''}${error ? ' has-error' : ''}`} ref={ref}>
    {name && <input type="hidden" name={name} value={value} />}
    <button type="button" className="bank-select-trigger" aria-haspopup="listbox" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
      {selected ? <><BankLogo bank={selected} size={22} /><span className="bank-select-label">{selected.name}</span></> : <span className="bank-select-placeholder">{placeholder || 'Selecciona un banco'}</span>}
      <span className="bank-select-caret" aria-hidden="true"><svg viewBox="0 0 24 24" width="14" height="14"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" /></svg></span>
    </button>
    {open && <div className="bank-select-list" role="listbox">
      {allowEmptyOption && <button type="button" role="option" aria-selected={!value} className={`bank-select-option${!value ? ' selected' : ''}`} onClick={() => { onChange('', undefined); setOpen(false); }}>
        <span className="bank-select-label">{emptyLabel || placeholder || 'Selecciona un banco'}</span>
      </button>}
      {banks.map((b) => {
        const val = b[valueKey];
        const isSel = val === value;
        return <button key={b.code} type="button" role="option" aria-selected={isSel} className={`bank-select-option${isSel ? ' selected' : ''}`} onClick={() => { onChange(val, b); setOpen(false); }}>
          <BankLogo bank={b} size={22} /><span className="bank-select-label">{b.name}</span>
        </button>;
      })}
    </div>}
  </div>;
}

function AdminFundingPanel({ userId, run }: { userId: string; run: (action: () => Promise<void>) => Promise<void> }) {
  const t = useT();
  const [methods,setMethods]=useState<FundingMethod[]>([]);
  const [accounts,setAccounts]=useState<FundingAccount[]>([]);
  const [country,setCountry]=useState<'RU'|'CU'>('RU');
  const [bankCode,setBankCode]=useState(BANKS_BY_COUNTRY.RU[0].code);
  const [bankName,setBankName]=useState(BANKS_BY_COUNTRY.RU[0].name);
  const [accountIdentifier,setAccountIdentifier]=useState('');
  const [routingIdentifier,setRoutingIdentifier]=useState(BANKS_BY_COUNTRY.RU[0].routing || '');
  const [legalEntityName,setLegalEntityName]=useState(BANKS_BY_COUNTRY.RU[0].legalName || '');
  const [confirmationPhone,setConfirmationPhone]=useState('');
  const [tmProviderNumber,setTmProviderNumber]=useState('');
  const [notes,setNotes]=useState('');
  const [selectedMethods,setSelectedMethods]=useState<string[]>([]);
  const [editingAccountId,setEditingAccountId]=useState<string | null>(null);
  const [saving,setSaving]=useState(false);
  const [togglingMethod,setTogglingMethod]=useState<string | null>(null);
  const [togglingAccount,setTogglingAccount]=useState<string | null>(null);
  const reload=async()=>{const [m,a]=await Promise.all([api.adminFundingMethods(userId),api.adminFundingAccounts(userId)]);setMethods(m.methods);setAccounts(a.accounts);};
  useEffect(()=>{void run(reload);},[userId]);
  const compatible=methods.filter(m=>m.country_code===country);
  const currency=country==='RU'?'RUB':'CUP';
  const toggle=(code:string)=>setSelectedMethods(old=>old.includes(code)?old.filter(x=>x!==code):[...old,code]);
  const toggleMethod=(method:FundingMethod,active:boolean)=>void run(async()=>{
    setTogglingMethod(method.code);
    try{
      await api.updateFundingMethod(userId,method.code,active,method.configuration ?? undefined);
      notifySuccess(active?t('funding.methodActivated'):t('funding.methodDeactivated'));
      await reload();
    }finally{setTogglingMethod(null);}
  });
  const toggleAccount=(account:FundingAccount)=>void run(async()=>{
    const nextStatus=account.status==='active'?'inactive':'active';
    setTogglingAccount(account.public_id);
    try{
      await api.updateFundingAccount(userId,account.public_id,{status:nextStatus});
      notifySuccess(nextStatus==='active'?t('funding.accountActivated'):t('funding.accountDeactivated'));
      setEditingAccountId(null);
      await reload();
    }finally{setTogglingAccount(null);}
  });
  const create=()=>void run(async()=>{
    if(!selectedMethods.length)throw new Error(t('funding.errMethods'));
    const identifier = accountIdentifier.replace(/\s/g, '');
    if (currency === 'CUP' && !/^\d{16}$/.test(identifier)) {
      throw new Error(t('funding.errCup16'));
    }
    setSaving(true);
    try{
      await api.createFundingAccount(userId,{country_code:country,currency_code:currency,bank_code:bankCode,bank_name:bankName,account_holder_name:'SEDERG_PAY',legal_entity_name:legalEntityName||null,account_identifier:accountIdentifier,routing_identifier:routingIdentifier,confirmation_phone:confirmationPhone||null,tm_provider_number:tmProviderNumber.replace(/\D/g,'')||null,environment:'sandbox',status:'active',methods:selectedMethods,notes});
      setAccountIdentifier('');setRoutingIdentifier('');setLegalEntityName('');setConfirmationPhone('');setTmProviderNumber('');setNotes('');setSelectedMethods([]);
      notifySuccess(t('funding.accountSaved'));
      await reload();
    }finally{setSaving(false);}
  });
  return <div className="feature-view"><div className="view-heading"><div><span className="eyebrow">{t('funding.adminEyebrow')}</span><h2>{t('funding.adminTitle')}</h2><p className="muted">{t('funding.adminHelp')}</p></div><span className="status-pill status-info">{t('funding.sandbox')}</span></div>
  <section className="card"><div className="section-heading"><div><h3>{t('funding.methodCatalog')}</h3><p className="muted">{t('funding.methodCatalogHelp')}</p></div></div>
  {methods.map(method=><div className="funding-method-row" key={method.code}><div><strong>{method.name}</strong><small>{method.country_code} · {method.currency_code} · {method.method_type} · {method.code}</small></div><label className="switch-label"><input type="checkbox" className="switch-input" checked={Boolean(method.is_active)} disabled={togglingMethod===method.code} onChange={e=>toggleMethod(method,e.target.checked)}/><span className="switch" aria-hidden="true"><span className="switch-thumb"/></span><span className="switch-text">{togglingMethod===method.code?t('common.saving'):Boolean(method.is_active)?t('funding.active'):t('funding.inactive')}</span></label></div>)}</section>
  {methods.filter(method=>['ru_sbp_c2p','cu_bank_transfer'].includes(method.code)).map(method=><FundingMethodConfiguration key={method.code} userId={userId} method={method} run={run} onSaved={()=>{void run(reload);}} />)}
  {methods.some(method=>method.code==='cu_bank_transfer') && <TransfermovilAccountInfo accounts={accounts} methods={methods} />}
  <section className="card"><div className="section-heading"><div><h3>{t('funding.registerAccount')}</h3><p className="muted">{t('funding.registerAccountHelp')}</p></div></div>
  <form className="funding-account-form" onSubmit={e=>{e.preventDefault();create();}}>
    <RequiredLegend label={t('form.requiredLegend')} className="funding-full" />
    <label>{t('funding.country')}<RequiredMark/><CountrySelect name="country" value={country} onChange={(c: 'CU' | 'RU')=>{setCountry(c);setSelectedMethods([]);const first=BANKS_BY_COUNTRY[c][0];if(first){setBankCode(first.code);setBankName(first.name);setRoutingIdentifier(first.routing||'');setLegalEntityName(first.legalName||'');}else{setBankCode('');setBankName('');setRoutingIdentifier('');setLegalEntityName('');}}} required /></label>
    <label>{t('funding.currency')}<input value={currency} readOnly disabled/></label>
    <label>{t('funding.bank')}<RequiredMark/><BankSelect banks={BANKS_BY_COUNTRY[country]} value={bankCode} valueKey="code" onChange={(code,b)=>{setBankCode(code);if(b){setBankName(b.name);setRoutingIdentifier(b.routing||'');setLegalEntityName(b.legalName||'');}}} placeholder={t('quote.selectBank')} /></label>
    <label>{t('funding.bankCode')}<input value={bankCode} readOnly disabled/></label>
    <p className="muted funding-full">{t('funding.bankReferenceData')}</p>
    <label>{t('funding.holder')}<input value="SEDERG_PAY" readOnly/></label>
    <label className="funding-full">{t('funding.legalNameFull')}<input value={legalEntityName} onChange={e=>setLegalEntityName(e.target.value)} placeholder={t('funding.legalNamePlaceholder')}/></label>
    <label className="funding-full">{t('funding.accountIdentifier')}<RequiredMark/><input value={accountIdentifier} onChange={e=>setAccountIdentifier(e.target.value)} placeholder={currency === 'CUP' ? t('funding.cup16') : t('funding.accountNumberPlaceholder')} inputMode={currency === 'CUP' ? 'numeric' : undefined} required aria-required="true" autoComplete="off" />{currency === 'CUP' && <small className="muted">{t('funding.cup16Help')}</small>}</label>
    <label className="funding-full">{t('funding.routing')}<input value={routingIdentifier} onChange={e=>setRoutingIdentifier(e.target.value)} autoComplete="off" placeholder="SWIFT/BIC o БИК" /></label>
    {country==='CU' && <label className="funding-full">{t('funding.confirmationPhoneOptionalTm')}<input value={confirmationPhone} onChange={e=>setConfirmationPhone(e.target.value)} placeholder="55820206" inputMode="tel" /></label>}
    {country==='CU' && <label className="funding-full">{t('funding.tmProvider')}<input value={tmProviderNumber} onChange={e=>setTmProviderNumber(e.target.value.replace(/\D/g,''))} placeholder="Ej. 300225" inputMode="numeric" /><small className="muted">{t('funding.tmProviderHelp')} <code>tm_compra_en_linea</code></small></label>}
    <div className="funding-full"><strong>{t('funding.compatibleMethods')}<RequiredMark/></strong>{compatible.length===0?<p className="muted">{t('funding.noMethods')}</p>:compatible.map(method=><label className="funding-checkbox" key={method.code}><input type="checkbox" checked={selectedMethods.includes(method.code)} onChange={()=>toggle(method.code)} aria-required="true"/>{method.name} <small>{method.method_type==='instant_qr'?t('funding.qrSandbox'):t('funding.transfer')}</small></label>)}</div>
    <label className="funding-full">{t('funding.notes')}<input value={notes} onChange={e=>setNotes(e.target.value)}/></label>
    <button type="submit" disabled={saving||!accountIdentifier||!selectedMethods.length}>{saving?t('common.saving'):t('funding.saveSandboxAccount')}</button>
  </form></section>
  <section className="card"><div className="section-heading"><div><h3>{t('funding.accountsRegistered')}</h3><p className="muted">{t('funding.accountsHelp')}</p></div></div>
  {accounts.length===0?<p className="muted">{t('funding.noAccounts')}</p>:accounts.map(account=>{
    const editing=editingAccountId===account.public_id;
    return <article className="funding-account-row" key={account.public_id}>
      <div><strong>{account.bank_name} · {account.country_code}/{account.currency_code}</strong><small>{t('funding.holderInline')} {account.account_holder_name} · {t('funding.accountInline')} {account.account_mask}{account.routing_mask ? ` · BIC/ruta ${account.routing_mask}` : ''}</small><small>{t('funding.methodsInline')} {account.methods||'—'} · {account.environment}{account.confirmation_phone ? ` · {t('funding.phoneQrInline')} ${account.confirmation_phone}` : ''}{account.tm_provider_number ? ` · {t('funding.providerTmInline')} ${account.tm_provider_number}` : ''}</small></div>
      <div>
        <span className={account.status==='active'?'status-pill status-success':'status-pill status-muted'}>{account.status}</span>
        <button className="secondary compact-button" onClick={()=>setEditingAccountId(editing?null:account.public_id)}>{editing?t('common.close'):t('common.edit')}</button>
        <button className="secondary compact-button" disabled={togglingAccount===account.public_id} onClick={()=>toggleAccount(account)}>{togglingAccount===account.public_id?t('common.saving'):account.status==='active'?t('funding.deactivate'):t('funding.activate')}</button>
      </div>
      {editing && <FundingAccountEditor userId={userId} account={account} methods={methods} run={run} onCancel={()=>setEditingAccountId(null)} onSaved={()=>{setEditingAccountId(null);void run(reload);}} />}
    </article>;
  })}</section>
  </div>;
}

function NotificationsPanel({ userId, run, onUnreadChange }: { userId: string; run: (action: () => Promise<void>) => Promise<void>; onUnreadChange: (count: number) => void }) {
  const t = useT();
  const [items, setItems] = useState<AppNotification[]>([]);
  const [unread, setUnread] = useState(0);
  const [loading, setLoading] = useState(true);

  const load = async () => {
    setLoading(true);
    try {
      const data = await api.notifications(userId, 50);
      setItems(data.items || []);
      setUnread(data.unread_count || 0);
      onUnreadChange(data.unread_count || 0);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { void load(); }, [userId]);

  const markRead = (id: string) => void run(async () => {
    await api.markNotificationRead(userId, id);
    await load();
  });
  const markAll = () => void run(async () => {
    await api.markAllNotificationsRead(userId);
    await load();
  });

  return <div className="feature-view">
    <div className="view-heading">
      <div><span className="eyebrow">{t('notifications.eyebrow')}</span><h2>{t('notifications.title')}</h2><p className="muted">{t('notifications.description')}</p></div>
      <div className="header-actions">
        <ActionButton icon="refresh" label={t('notifications.refresh')} onClick={() => void load()} disabled={loading} />
        <ActionButton icon="check" label={t('notifications.markAllRead')} onClick={markAll} disabled={loading || unread === 0} />
      </div>
    </div>
    <section className="card">
      {loading ? <p className="muted">{t('common.loading')}</p>
        : items.length === 0 ? <p className="muted">{t('notifications.empty')}</p>
        : <div className="notifications-list">
            {items.map((item) => (
              <article key={item.public_id} className={`notification-item ${item.is_read ? 'is-read' : 'is-unread'}`}>
                <div className="notification-head">
                  <strong>{item.title}</strong>
                  <small>{new Date(item.created_at).toLocaleString()}</small>
                </div>
                <p>{item.body}</p>
                {!item.is_read && <button type="button" className="secondary compact-button" onClick={() => markRead(item.public_id)}>{t('notifications.markRead')}</button>}
              </article>
            ))}
          </div>}
    </section>
  </div>;
}
