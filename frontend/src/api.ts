import { clearCsrfToken, getCsrfToken } from './security/csrf.mjs';

const apiBase = (import.meta.env.VITE_API_BASE_URL ?? '').replace(/\/+$/, '');
const authMode = import.meta.env.VITE_AUTH_MODE ?? 'development';
export const isDevelopmentAuth = authMode === 'development';
export const isHybridAuth = authMode === 'hybrid';
export const isOidcMode = !isDevelopmentAuth && !isHybridAuth;
export const showTraditionalAuth = isDevelopmentAuth || isHybridAuth;
export function getApiBase(): string { return apiBase; }

let inMemoryAccessToken = '';

export function setAccessToken(token: string | null): void {
  inMemoryAccessToken = (token ?? '').trim();
  // Migration: do not persist bearer tokens in localStorage.
  try { localStorage.removeItem('sederg_access_token'); } catch { /* ignore */ }
}

export function clearAccessToken(): void {
  setAccessToken(null);
}

function readAccessToken(): string {
  if (inMemoryAccessToken) return inMemoryAccessToken;
  // Backward-compatible read only; value is cleared on next set/clear.
  try {
    const legacy = (localStorage.getItem('sederg_access_token') ?? '').trim();
    if (legacy) {
      inMemoryAccessToken = legacy;
      localStorage.removeItem('sederg_access_token');
      return legacy;
    }
  } catch { /* ignore */ }
  return '';
}

// Host/OIDC integration hook: window.__SEDERG_SET_ACCESS_TOKEN__(token)
if (typeof window !== 'undefined') {
  (window as any).__SEDERG_SET_ACCESS_TOKEN__ = setAccessToken;
}

function authHeaders(userId?: string): Record<string, string> {
  if (authMode === 'development') {
    const publicId = (userId ?? '').trim() || (localStorage.getItem('sederg_user') ?? '').trim();
    if (!publicId) {
      throw new Error('La sesión de desarrollo no contiene una identidad. Cierra sesión e inicia sesión nuevamente.');
    }
    return { 'X-User-Public-Id': publicId };
  }
  if (authMode === 'hybrid') {
    // Hybrid authentication uses the HttpOnly sederg_local_session cookie.
    // Never send public_id as an authentication header.
    return {};
  }
  // Production OIDC uses the HttpOnly BFF session cookie (sederg_access_token)
  // set by /api/v1/auth/oidc/callback; the SPA never has access to that token.
  // Only attach a Bearer header when a host integration injected one explicitly.
  const token = readAccessToken();
  return token ? { Authorization: `Bearer ${token}` } : {};
}

export type UserProfile = { public_id: string; email: string; phone_e164: string | null; preferred_language: string; status: string; first_name: string; last_name: string; middle_name: string | null; date_of_birth: string | null; residence_country_code: string | null; nationality_country_code: string | null; address_line: string | null; city: string | null; postal_code: string | null };
export type KycCase = { public_id?: string; status: string; submitted_at?: string | null; reviewed_at?: string | null; review_reason?: string | null; documents?: Array<{ public_id: string; document_type: string; original_name: string; mime_type: string; file_size: number; created_at: string }> };
export type AdminKycCase = { public_id: string; status: string; submitted_at: string | null; reviewed_at: string | null; review_reason: string | null; user_public_id: string; email: string; first_name: string; last_name: string; document_count: number };

export type Beneficiary = {
  public_id: string;
  country_code: string;
  first_name: string;
  last_name: string;
  phone_e164?: string;
  email?: string;
  payout_method_code: string;
  payout_provider?: string;
  payout_card_last4?: string;
  payout_account_last4?: string;
  status: string;
};

export type PaymentMethod = {
  code: string;
  name: string;
  requires_bank_account: boolean;
};

export const paymentMethods: PaymentMethod[] = [
  { code: 'cash_pickup', name: 'Pago en efectivo', requires_bank_account: false },
  { code: 'bank_account', name: 'Abono en cuenta bancaria', requires_bank_account: true },
  { code: 'card_transfer', name: 'Transferencia a tarjeta', requires_bank_account: false },
];

export type Quote = {
  public_id: string;
  send_amount: string;
  send_currency: string;
  receive_amount: string;
  receive_currency: string;
  exchange_rate: string;
  fee_amount: string;
  fee_currency?: string;
  fee_mode?: 'add_to_send' | 'deduct_from_receive';
  total_debit_amount: string;
  limits?: { currency: 'RUB'; minimum: string; maximum: string; evaluated_amount: string; valid: boolean };
  payout_method_code: string;
  status: string;
  expires_at: string;
  exchange_rate_source: string;
  exchange_rate_effective_date: string;
};

export type ExchangeRate = {
  base_currency: string;
  quote_currency: string;
  base_amount?: string;
  quote_amount?: string;
  rate: string;
  previous_rate?: string | null;
  variation_absolute?: string | null;
  variation_percent?: string | null;
  variation_direction?: 'up' | 'down' | 'flat' | 'unknown';
  source: string;
  source_label: string;
  source_type?: 'official' | 'administrative';
  source_type_label?: string;
  source_url?: string | null;
  provenance?: string | null;
  active_source?: 'official' | 'admin_override';
  effective_date: string;
  updated_at?: string;
  valid_from?: string;
  manual_override: boolean;
  stale?: boolean;
  stale_reason?: string | null;
  previous_effective_date?: string;
  previous_updated_at?: string | null;
};

export type ExchangeRateHistoryPoint = {
  rate: string;
  source: string;
  effective_date: string;
  valid_until: string | null;
};

export type Remittance = {
  public_id: string;
  reference: string;
  direction: string;
  send_amount: string;
  total_debit_amount?: string;
  send_currency: string;
  receive_amount: string;
  receive_currency: string;
  status: string;
  compliance_status: string;
  payout_method_code?: string;
  payout_public_id?: string | null;
  payout_status?: string | null;
  payout_delivery_confirmed_at?: string | null;
  created_at?: string;
  updated_at?: string;
  payment_qr_payload?: string | null;
  payment_qr_type?: string | null;
  payment_qr_kind?: string | null;
  payment_pay_url?: string | null;
  payment_method_code?: string | null;
  payee_phone?: string | null;
  deposit_public_id?: string | null;
  deposit_status?: string | null;
  payment_reference?: string | null;
  deposit_expected_amount?: string | null;
  deposit_currency?: string | null;
  deposit_expires_at?: string | null;
  deposit_funding_method_code?: string | null;
  deposit_sender_transfer_reference?: string | null;
  deposit_sender_reported_amount?: string | null;
  deposit_sender_reported_transfer_date?: string | null;
  deposit_sender_reported_at?: string | null;
  deposit_transfer_reference?: string | null;
  deposit_reported_amount?: string | null;
  deposit_reported_transfer_date?: string | null;
  deposit_reported_at?: string | null;
  payment_instructions?: Record<string, any>;
  receipt_email_sent?: boolean;
};

export type RemittanceDetail = Remittance & {
  exchange_rate: string;
  fee_amount: string;
  fee_currency: string;
  total_debit_amount: string;
  paid_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  failure_reason_code: string | null;
  beneficiary_first_name: string;
  beneficiary_last_name: string;
  beneficiary_phone: string | null;
  beneficiary_email: string | null;
  payout_method_code: string;
  payout_provider: string | null;
  payout_account_last4: string | null;
  payout_card_last4: string | null;
  sender_email: string;
  sender_first_name: string;
  sender_last_name: string;
  deposit_public_id: string | null;
  payment_reference: string | null;
  deposit_expected_amount: string | null;
  deposit_currency: string | null;
  deposit_status: string | null;
  deposit_expires_at: string | null;
  deposit_confirmed_at: string | null;
  payout_public_id: string | null;
  payout_status: string | null;
  payout_provider_reference: string | null;
  payout_paid_at: string | null;
  payout_pickup_code_required: boolean | null;
  payout_delivery_confirmation_required: boolean | null;
  payout_pickup_code_expires_at: string | null;
  payout_delivery_confirmed_at: string | null;
  payout_delivery_recipient_name: string | null;
  payout_delivery_recipient_document_type: string | null;
  payout_delivery_recipient_document_masked: string | null;
  payout_delivery_receipt_reference: string | null;
  payout_delivery_notes: string | null;
  state_events: Array<{ from_status: string | null; to_status: string; reason: string; created_at: string }>;
};

export type UserRole = 'customer' | 'admin' | 'remittance_manager';

export type User = {
  public_id: string;
  email: string;
  first_name: string;
  last_name: string;
  role: UserRole;
  status: string;
  preferred_language?: string;
  two_factor_enabled?: boolean;
};

export type LoginChallenge = { requires_2fa: true; challenge: string; public_id: string };
export type LoginResult = User | LoginChallenge;
export const isLoginChallenge = (value: LoginResult): value is LoginChallenge => (value as LoginChallenge).requires_2fa === true;

export type SecurityStatus = { public_id: string; email: string; two_factor_enabled: boolean; password_change_available: boolean };
export type UserSession = { id: number; ip_address: string | null; user_agent: string | null; created_at: string; expires_at: string; revoked_at: string | null; last_seen_at: string | null; current: boolean };
export type TwoFactorSetup = { secret: string; otpauth_uri: string };
export type TwoFactorConfirmResult = { enabled: boolean; recovery_codes: string[] };

export type AdminOperation = Remittance & {
  customer_email: string;
  customer_name: string;
  created_at: string;
  updated_at: string;
};

export type AdminUser = {
  public_id: string;
  email: string;
  phone_e164: string | null;
  role: UserRole;
  status: string;
  email_verified_at: string | null;
  created_at: string;
  last_login_at: string | null;
  full_name: string;
  remittance_count: number;
};

export type AdminRate = {
  rate: string;
  source: string;
  valid_from: string;
  valid_until: string | null;
  created_at: string;
  created_by_email: string | null;
};

export type AdminDashboard = {
  directions: Array<{ direction: string; currency: string; operations: number; sent_amount: string; receive_currency: string; received_amount: string }>;
  statuses: Array<{ status: string; operations: number; send_amount: string; currency: string }>;
  total_users: number;
  total_remittances: number;
};

export type AdminSummary = {
  scope: 'platform';
  totals: Record<string, number>;
  users_by_role: Array<{ role: UserRole; total: number }>;
  amounts: {
    sent: Array<{ currency: string; amount: string }>;
    received: Array<{ currency: string; amount: string }>;
    fees: Array<{ currency: string; amount: string }>;
  };
  directions: AdminDashboard['directions'];
  statuses: AdminDashboard['statuses'];
  recent_operations: Array<{
    public_id: string;
    reference: string;
    send_amount: string;
    send_currency: string;
    receive_amount: string;
    receive_currency: string;
    status: string;
    created_at: string;
    customer_email: string;
    customer_name: string;
  }>;
};

export type AccountingAccount = {
  code: string;
  name: string;
  account_type: string;
  currency: string;
  balance: string;
  role: string;
};

export type AccountingTotals = {
  cash: string;
  commission: string;
  clearing: string;
  total: string;
};

export type AccountingConsolidated = {
  currency: string;
  rate_cup_rub: string | null;
  total_rub: string | null;
};

export type AccountingDeposit = {
  public_id: string;
  amount: string;
  currency_code: string;
  description: string | null;
  created_at: string;
  account_code: string;
  account_name: string;
  actor_email: string;
};

export type AccountingOverview = {
  accounts: AccountingAccount[];
  balances: Record<string, string>;
  totals: Record<'RUB' | 'CUP', AccountingTotals>;
  consolidated: AccountingConsolidated;
  deposits: AccountingDeposit[];
};

export type AccountingEntry = {
  account_code: string;
  direction: string;
  amount: string;
  currency: string;
};

export type AccountingMovement = {
  id: number;
  event_type: 'funds_received' | 'payout_delivered' | 'reversal' | 'deposit';
  status: string;
  reason: string | null;
  created_at: string;
  reference: string;
  description: string;
  remittance_public_id: string | null;
  remittance_reference: string | null;
  remittance_status: string | null;
  direction: string | null;
  send_amount: string | null;
  send_currency: string | null;
  receive_amount: string | null;
  receive_currency: string | null;
  exchange_rate: string | null;
  fee_amount: string | null;
  fee_currency: string | null;
  total_debit_amount: string | null;
  deposit_amount: string | null;
  deposit_currency: string | null;
  deposit_account_code: string | null;
  reverses_reference: string | null;
  entries: AccountingEntry[];
};

export type AccountingAuditNote = {
  id: number;
  note: string;
  author: string;
  created_at: string;
};

export type AccountingAuditItem = {
  public_id: string;
  reference: string;
  direction: string;
  status: string;
  send_amount: string;
  send_currency: string;
  receive_amount: string;
  receive_currency: string;
  exchange_rate: string;
  fee_amount: string;
  fee_currency: string;
  created_at: string;
  flag_reason: string | null;
  flagged_at: string | null;
  notes_count: number;
  notes: AccountingAuditNote[];
};

export type AccountingTransfer = {
  public_id: string;
  payment_reference: string;
  expected_amount: string;
  currency_code: string;
  status: string;
  created_at: string;
  expires_at: string | null;
  qr_type: string | null;
  sender_transfer_reference: string | null;
  sender_reported_amount: string | null;
  sender_reported_transfer_date: string | null;
  sender_reported_at: string | null;
  transfer_reference: string | null;
  reported_amount: string | null;
  reported_transfer_date: string | null;
  reported_at: string | null;
  remittance_public_id: string;
  remittance_reference: string;
  remittance_status: string;
  sender_email: string | null;
};

export type AccountingMovementFilters = {
  event_type?: string;
  remittance?: string;
  from?: string;
  to?: string;
  limit?: number;
  offset?: number;
};

export type ComplianceQueueItem = {
  public_id: string;
  reference: string;
  direction: string;
  send_amount: string;
  send_currency: string;
  receive_amount: string;
  receive_currency: string;
  total_debit_amount: string;
  fee_amount: string;
  fee_currency: string;
  status: string;
  compliance_status: string;
  created_at: string;
  sender_email: string | null;
  beneficiary_first_name: string;
  beneficiary_last_name: string;
  payout_method_code: string;
};

export type PendingDeliveryItem = ComplianceQueueItem & {
  payout_public_id: string | null;
  payout_status: string | null;
  payout_delivery_confirmed_at: string | null;
};

export type LiquidityQueueItem = ComplianceQueueItem & {
  available_balance: string;
  required_balance: string;
  shortfall: string;
};

export type FundingMethod = { code: string; name: string; method_type: string; provider_code: string | null; supports_dynamic_qr: boolean | number; requires_reference: boolean | number; country_code?: string; currency_code?: string; is_active?: boolean | number; configuration?: Record<string, unknown> | null };
export type FundingAccount = { public_id: string; country_code: string; currency_code: string; bank_code: string; bank_name: string; account_holder_name: string; legal_entity_name: string | null; account_type: string; account_mask: string; routing_mask: string | null; confirmation_phone: string | null; tm_provider_number: string | null; environment: string; status: string; notes: string | null; methods: string | null };

// Legacy payment-intent orchestration kept for compatibility with PaymentPanel.tsx.
// The active flow uses the consolidated deposit/YooKassa endpoints below.
export type PaymentIntentState = {
  public_id: string;
  status: string;
  expected_amount: string;
  currency_code: string;
  payment_reference: string;
  expires_at: string | null;
  confirmed_at?: string | null;
  paid_amount?: string | null;
  paid_at?: string | null;
  qr_payload?: string | null;
  qr_kind?: string | null;
  pay_url?: string | null;
  pay_token?: string | null;
  bank_name?: string | null;
  account_holder_name?: string | null;
  account_mask?: string | null;
  routing_mask?: string | null;
  method_name?: string | null;
};
export type PublicPayment = PaymentIntentState & {
  amount?: string;
  remittance_public_id?: string;
  remittance_reference?: string;
  remittance_status?: string;
  can_confirm?: boolean;
};

export type PlatformSetting = {
  key: string;
  value: string | number | boolean;
  type: 'decimal' | 'integer' | 'boolean' | 'enum';
  options?: string[] | null;
  label: string;
  category: 'pricing' | 'operations' | 'security' | 'appearance' | 'chart';
  updated_at: string | null;
};

export type AppNotification = {
  public_id: string;
  type: string;
  title: string;
  body: string;
  data: Record<string, unknown> | null;
  is_read: boolean;
  read_at: string | null;
  created_at: string;
};

export class ApiError extends Error {
  status: number;
  body: Record<string, unknown>;
  constructor(message: string, status: number, body: Record<string, unknown>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.body = body;
  }
}

/** True cuando el backend pide verificar el correo antes de iniciar sesion. */
export const isEmailVerificationRequired = (error: unknown): boolean => {
  if (!(error instanceof ApiError)) return false;
  return error.body?.email_verification_required === true
    || /verify your email/i.test(error.message || '');
};


const csrfExemptPaths = new Set([
  '/api/v1/auth/login',
  '/api/v1/auth/2fa/login-verify',
  '/api/v1/auth/verify-email',
  '/api/v1/auth/resend-verification',
  '/api/v1/auth/forgot-password',
  '/api/v1/auth/reset-password',
  '/api/v1/auth/session',
  '/api/v1/registrations',
]);

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
  if (!isDevelopmentAuth && apiBase === '') {
    throw new Error('La API no está configurada. Define VITE_API_BASE_URL en el despliegue.');
  }
  const method = ((init.method ?? 'GET') as string).toUpperCase();
  const isSafeMethod = ['GET', 'HEAD', 'OPTIONS'].includes(method);
  const csrf = isDevelopmentAuth || isSafeMethod || csrfExemptPaths.has(path)
    ? ''
    : await getCsrfToken(apiBase);
  const response = await fetch(`${apiBase}${path}`, {
    credentials: 'include',
    ...init,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
      ...(init.headers ?? {}),
    },
  });
  const body = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new ApiError(body.message ?? body.name ?? `HTTP ${response.status}`, response.status, body);
  }
  return body as T;
}

export const api = {
  login: (email: string, password: string) => {
    if (isOidcMode) {
      window.location.assign(`${apiBase}/api/v1/auth/oidc/start`);
      return new Promise<LoginResult>(() => undefined);
    }
    return request<LoginResult>('/api/v1/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    });
  },
  login2FA: (challenge: string, code: string) => request<User>('/api/v1/auth/2fa/login-verify', {
    method: 'POST',
    body: JSON.stringify({ challenge, code }),
  }),
  createSession: (accessToken: string) => request<User & { session: string }>('/api/v1/auth/session', {
    method: 'POST',
    headers: { Authorization: `Bearer ${accessToken}` },
  }),
  logout: async () => {
    try {
      return await request<{ logged_out: boolean }>('/api/v1/auth/logout', { method: 'POST' });
    } finally {
      clearCsrfToken();
    }
  },
  forgotPassword: (email: string) => request<{ sent: boolean; dev_reset_token?: string; dev_reset_url?: string; mail_warning?: string }>('/api/v1/auth/forgot-password', {
    method: 'POST',
    body: JSON.stringify({ email }),
  }),
  resetPassword: (email: string, token: string, password: string) => request<{ reset: boolean }>('/api/v1/auth/reset-password', {
    method: 'POST',
    body: JSON.stringify({ email, token, password }),
  }),
  me: (userId?: string) => {
    if (showTraditionalAuth) {
      // Sin identidad local no hay sesión que restaurar: se devuelve una
      // promesa rechazada para que un visitante anónimo no rompa el render.
      try {
        return request<User>('/api/v1/auth/me', { headers: authHeaders(userId) });
      } catch (error) {
        return Promise.reject(error);
      }
    }
    const token = readAccessToken();
    return request<User>('/api/v1/auth/me', { headers: token ? { Authorization: `Bearer ${token}` } : {} });
  },
  verifyEmail: (email: string, token: string) => request<{ public_id: string; status: string }>('/api/v1/auth/verify-email', {
    method: 'POST',
    body: JSON.stringify({ email, token }),
  }),
  resendVerification: (email: string) => request<{ verification_sent: boolean; dev_verification_token?: string; dev_verification_url?: string; mail_warning?: string }>('/api/v1/auth/resend-verification', {
    method: 'POST',
    body: JSON.stringify({ email }),
  }),
  register: (body: Record<string, unknown>) => request<{ public_id: string; email: string; verification_required: boolean }>('/api/v1/registrations', {
    method: 'POST',
    headers: { 'Idempotency-Key': `registration-${crypto.randomUUID()}` },
    body: JSON.stringify(body),
  }),
  profile: (userId: string) => request<UserProfile>('/api/v1/profile', { headers: authHeaders(userId) }),
  updateProfile: (userId: string, body: Record<string, unknown>) => request<UserProfile>('/api/v1/profile', { method: 'PUT', headers: authHeaders(userId), body: JSON.stringify(body) }),
  kyc: (userId: string) => request<KycCase>('/api/v1/kyc', { headers: authHeaders(userId) }),
  submitKyc: (userId: string) => request<KycCase>('/api/v1/kyc/submit', { method: 'POST', headers: authHeaders(userId), body: '{}' }),
  uploadKycDocument: async (userId: string, file: File, documentType: string) => {
    const form = new FormData();
    form.append('file', file);
    form.append('document_type', documentType);
    const csrf = isDevelopmentAuth ? '' : await getCsrfToken(apiBase);
    const headers = { ...authHeaders(userId), ...(csrf ? { 'X-CSRF-Token': csrf } : {}) };
    const response = await fetch(`${apiBase}/api/v1/kyc/documents`, { method: 'POST', credentials: 'include', headers, body: form });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.message ?? `HTTP ${response.status}`);
    return body;
  },
  adminKycDocuments: (userId: string, publicId: string) => request<{ documents: Array<{ public_id: string; document_type: string; original_name: string; mime_type: string; file_size: number }> }>('/api/v1/admin/kyc/' + publicId + '/documents', { headers: authHeaders(userId) }),
  downloadKycDocument: async (userId: string, publicId: string) => {
    const response = await fetch(apiBase + '/api/v1/admin/kyc/documents/' + publicId, { credentials: 'include', headers: authHeaders(userId) });
    if (!response.ok) {
      const body = await response.json().catch(() => ({} as { message?: string }));
      const reason = body.message ?? `HTTP ${response.status}`;
      throw new Error(reason === 'KYC file is unavailable'
        ? 'El archivo ya no está disponible en el servidor (documento antiguo no almacenado). El cliente debe volver a subirlo.'
        : `No se pudo descargar el documento KYC: ${reason}`);
    }
    return await response.blob();
  },
  adminKyc: (userId: string) => request<{ cases: AdminKycCase[] }>('/api/v1/admin/kyc', { headers: authHeaders(userId) }),
  reviewKyc: (userId: string, publicId: string, decision: 'approved' | 'rejected' | 'more_information', reason: string) => request<KycCase>(`/api/v1/admin/kyc/${publicId}/review`, { method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ decision, reason }) }),
  beneficiaries: (userId: string) => request<Beneficiary[]>('/api/v1/beneficiaries', {
    headers: authHeaders(userId),
  }),
  updateBeneficiary: (userId: string, publicId: string, body: Record<string, unknown>) => request<Beneficiary>('/api/v1/beneficiaries/' + publicId, { method: 'PUT', headers: authHeaders(userId), body: JSON.stringify(body) }),
  deleteBeneficiary: (userId: string, publicId: string) => request<{ public_id: string; status: string }>('/api/v1/beneficiaries/' + publicId, { method: 'DELETE', headers: authHeaders(userId) }),
  createBeneficiary: (userId: string, body: Record<string, unknown>) => request<Beneficiary>('/api/v1/beneficiaries', {
    method: 'POST',
    headers: { ...authHeaders(userId), 'Idempotency-Key': `beneficiary-${crypto.randomUUID()}` },
    body: JSON.stringify(body),
  }),
  quote: (userId: string, body: Record<string, unknown>) => request<Quote>('/api/v1/quotes', {
    method: 'POST',
    headers: { ...authHeaders(userId), 'Idempotency-Key': `quote-${crypto.randomUUID()}` },
    body: JSON.stringify(body),
  }),
  remittances: (userId: string) => request<Remittance[]>('/api/v1/remittances', {
    headers: authHeaders(userId),
  }),
  remittance: (userId: string, publicId: string) => request<RemittanceDetail>('/api/v1/remittances/' + publicId, {
    headers: authHeaders(userId),
  }),
  fundingMethods: (userId: string, countryCode: string, direction?: string) => request<{ methods: FundingMethod[]; environment: string }>(`/api/v1/funding-methods/${countryCode}${direction ? `?direction=${encodeURIComponent(direction)}` : ''}`, { headers: authHeaders(userId) }),
  adminFundingMethods: (userId: string) => request<{ methods: FundingMethod[] }>('/api/v1/admin/funding-methods', { headers: authHeaders(userId) }),
  updateFundingMethod: (userId: string, code: string, isActive: boolean, configuration?: Record<string, unknown>) => request<{ code: string; is_active: boolean; configuration?: Record<string, unknown> | null }>(`/api/v1/admin/funding-methods/${code}`, { method: 'PUT', headers: authHeaders(userId), body: JSON.stringify({ is_active: isActive, ...(configuration ? { configuration } : {}) }) }),
  adminFundingAccounts: (userId: string) => request<{ accounts: FundingAccount[] }>('/api/v1/admin/funding-accounts', { headers: authHeaders(userId) }),
  createFundingAccount: (userId: string, body: Record<string, unknown>) => request<{ public_id: string; account_mask: string; routing_mask?: string | null; confirmation_phone?: string | null; tm_provider_number?: string | null; methods?: string | null; status: string; environment: string }>('/api/v1/admin/funding-accounts', { method: 'POST', headers: authHeaders(userId), body: JSON.stringify(body) }),
  updateFundingAccount: (userId: string, publicId: string, body: Record<string, unknown>) => request<{ public_id: string; status: string; account_mask: string; routing_mask: string | null; confirmation_phone: string | null; tm_provider_number: string | null; methods: string | null }>(`/api/v1/admin/funding-accounts/${publicId}`, { method: 'PUT', headers: authHeaders(userId), body: JSON.stringify(body) }),
  updateUserRole: (userId: string, publicId: string, role: UserRole) => request<{ public_id: string; role: UserRole }>(`/api/v1/admin/users/${publicId}/role`, {
    method: 'PUT', headers: authHeaders(userId), body: JSON.stringify({ role }),
  }),
  accountingOverview: (userId: string) => request<AccountingOverview>('/api/v1/accounting/overview', { headers: authHeaders(userId) }),
  accountingDeposit: (userId: string, body: { account_code: string; amount: string; description?: string }) => request<{
    public_id: string;
    account_code: string;
    account_name: string;
    amount: string;
    currency: string;
    description: string | null;
    balance_after: string;
    created_at: string;
  }>('/api/v1/accounting/deposits', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify(body),
  }),
  accountingMovements: (userId: string, filters: AccountingMovementFilters = {}) => {
    const query = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
      if (value !== undefined && value !== '') query.set(key, String(value));
    });
    const suffix = query.toString() ? `?${query.toString()}` : '';
    return request<{ items: AccountingMovement[] }>(`/api/v1/accounting/movements${suffix}`, { headers: authHeaders(userId) });
  },
  accountingAudit: (userId: string) => request<{ items: AccountingAuditItem[] }>('/api/v1/accounting/audit', { headers: authHeaders(userId) }),
  accountingTransfers: (userId: string) => request<{ items: AccountingTransfer[] }>('/api/v1/accounting/transfers', { headers: authHeaders(userId) }),
  accountingComplianceQueue: (userId: string) => request<{ items: ComplianceQueueItem[] }>('/api/v1/accounting/compliance-queue', { headers: authHeaders(userId) }),
  accountingPendingDeliveries: (userId: string) => request<{ items: PendingDeliveryItem[] }>('/api/v1/accounting/pending-deliveries', { headers: authHeaders(userId) }),
  accountingComplianceReview: (userId: string, remittancePublicId: string, body: { decision: 'approved' | 'rejected'; reason: string }) => request<{ remittance_public_id: string; decision: string; status: string; compliance_status: string }>(`/api/v1/accounting/remittances/${remittancePublicId}/compliance-review`, {
    method: 'POST', headers: { ...authHeaders(userId), 'Idempotency-Key': `compliance-review-${crypto.randomUUID()}` }, body: JSON.stringify(body),
  }),
  accountingLiquidityQueue: (userId: string) => request<{ items: LiquidityQueueItem[] }>('/api/v1/accounting/liquidity-queue', { headers: authHeaders(userId) }),
  accountingLiquidityReview: (userId: string, remittancePublicId: string, body: { decision: 'approved' | 'rejected'; reason: string }) => request<{ remittance_public_id: string; decision: string; status: string }>(`/api/v1/accounting/remittances/${remittancePublicId}/liquidity-review`, {
    method: 'POST', headers: { ...authHeaders(userId), 'Idempotency-Key': `liquidity-review-${crypto.randomUUID()}` }, body: JSON.stringify(body),
  }),
  reportTransferReceived: (userId: string, depositPublicId: string, body: { transfer_number: string; amount: string; transfer_date: string }) => request<{
    deposit_public_id: string;
    remittance_public_id: string;
    payment_reference: string;
    status: string;
    transfer_number: string;
    amount: string;
    transfer_date: string;
    already_received: boolean;
  }>(`/api/v1/accounting/transfers/${depositPublicId}/received`, {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify(body),
  }),
  accountingAddNote: (userId: string, remittancePublicId: string, note: string) => request<{ id: number; note: string }>('/api/v1/accounting/audit/notes', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ remittance_public_id: remittancePublicId, note }),
  }),
  accountingFlag: (userId: string, remittancePublicId: string, reason: string) => request<{ ok: boolean }>('/api/v1/accounting/audit/flag', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ remittance_public_id: remittancePublicId, reason }),
  }),
  accountingUnflag: (userId: string, remittancePublicId: string) => request<{ ok: boolean }>('/api/v1/accounting/audit/unflag', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ remittance_public_id: remittancePublicId }),
  }),
  adminOperations: (userId: string) => request<AdminOperation[]>('/api/v1/admin/operations', {
    headers: authHeaders(userId),
  }),
  adminUsers: (userId: string) => request<AdminUser[]>('/api/v1/admin/users', {
    headers: authHeaders(userId),
  }),
  adminUserToggle: (userId: string, publicId: string) => request<{ public_id: string; status: string }>(`/api/v1/admin/users/${publicId}/toggle`, {
    method: 'PUT',
    headers: { ...authHeaders(userId), 'Idempotency-Key': `user-toggle-${crypto.randomUUID()}` },
  }),
  adminDashboard: (userId: string) => request<AdminDashboard>('/api/v1/admin/dashboard', {
    headers: authHeaders(userId),
  }),
  adminSummary: (userId: string) => request<AdminSummary>('/api/v1/admin/summary', {
    headers: authHeaders(userId),
  }),
  adminSettings: (userId: string) => request<{ settings: PlatformSetting[] }>('/api/v1/admin/settings', {
    headers: authHeaders(userId),
  }),
  updateAdminSettings: (userId: string, settings: Record<string, string | number | boolean>) => request<{ settings: PlatformSetting[] }>('/api/v1/admin/settings', {
    method: 'PUT',
    headers: authHeaders(userId),
    body: JSON.stringify({ settings }),
  }),
  currentExchangeRate: (base = 'RUB', quote = 'CUP') => request<ExchangeRate>(`/api/v1/exchange-rates/current?base=${base}&quote=${quote}`),
  exchangeRateHistory: (base = 'RUB', quote = 'CUP', limit = 30) => request<{ base_currency: string; quote_currency: string; points: ExchangeRateHistoryPoint[] }>(`/api/v1/exchange-rates/history?base=${base}&quote=${quote}&limit=${limit}`),
  platformAppearance: () => request<{ theme: string }>('/api/v1/platform/appearance'),
  platformChartSettings: () => request<{
    show_admin_rates: boolean;
    show_legend: boolean;
    show_hover: boolean;
    show_crosshair: boolean;
    show_admin_markers: boolean;
    history_days: number;
    default_pair: 'RUB_CUP' | 'CUP_RUB';
    height: number;
  }>('/api/v1/platform/chart'),
  bothExchangeRates: () => Promise.all([
    request<ExchangeRate>('/api/v1/exchange-rates/current?base=RUB&quote=CUP'),
    request<ExchangeRate>('/api/v1/exchange-rates/current?base=CUP&quote=RUB'),
  ]),
  adminRateHistory: (userId: string, base = 'RUB', quote = 'CUP') => request<{ rates: AdminRate[] }>(`/api/v1/admin/rates/history?base=${base}&quote=${quote}`, {
    headers: authHeaders(userId),
  }),
  setExchangeRateSource: (userId: string, source: 'official' | 'admin_override', base = 'RUB', quote = 'CUP') => request<ExchangeRate>('/api/v1/admin/exchange-rate/source', {
    method: 'PUT',
    headers: authHeaders(userId),
    body: JSON.stringify({ source, base, quote }),
  }),
  setExchangeRate: (userId: string, rate: string, base = 'RUB', quote = 'CUP') => request<ExchangeRate>('/api/v1/admin/exchange-rate', {
    method: 'POST',
    headers: authHeaders(userId),
    body: JSON.stringify({ rate, base, quote }),
  }),
  createRemittance: (userId: string, body: Record<string, unknown>) => request<Remittance>('/api/v1/remittances', {
    method: 'POST',
    headers: { ...authHeaders(userId), 'Idempotency-Key': `remittance-${crypto.randomUUID()}` },
    body: JSON.stringify(body),
  }),
  deposit: (userId: string, remittanceId: string, methodCode: string, options?: { payeePhoneE164?: string; purpose?: string }) => request<{ public_id: string; payment_reference: string; qr_payload: string | null; qr_type: string; provider?: string; provider_payment_id?: string | null; confirmation_url?: string | null; account_mask: string; bank_name: string }>('/api/v1/remittances/' + remittanceId + '/deposit', {
    method: 'POST',
    // Clave por remesa + método: evita reutilizar una clave expirada de otro
    // método (el backend la conserva y devolvería un conflicto).
    headers: { ...authHeaders(userId), 'Idempotency-Key': `deposit-${remittanceId}-${methodCode}` },
    body: JSON.stringify({ method_code: methodCode, ...(options?.payeePhoneE164 ? { payee_phone_e164: options.payeePhoneE164 } : {}), ...(options?.purpose ? { purpose: options.purpose } : {}) }),
  }),
  /** Verifica el retorno de YooKassa; el backend re-consulta la pasarela, no confía en la URL. */
  yookassaReturn: (userId: string, depositId: string) => request<{
    status: 'confirmed' | 'pending' | 'canceled' | 'failed';
    deposit_public_id: string;
    remittance_public_id: string;
  }>('/api/v1/payments/yookassa/return/' + encodeURIComponent(depositId), {
    headers: authHeaders(userId),
  }),
  confirmDeposit: (userId: string, depositId: string) => request(`/api/v1/deposits/${depositId}/simulate-confirmation`, {
    method: 'POST', headers: authHeaders(userId), body: '{}',
  }),
  reportDeposit: (userId: string, depositId: string, payload: { transfer_number: string; amount: string; transfer_date: string }) => request<{ deposit_public_id: string; remittance_public_id: string; status: string; transfer_number: string; amount: string; transfer_date: string; already_received?: boolean }>(`/api/v1/deposits/${depositId}/report`, {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify(payload),
  }),
  // Legacy payment-intent helpers used by PaymentPanel.tsx. The active flow uses
  // the consolidated deposit and YooKassa endpoints above.
  depositStatus: (userId: string, depositId: string) => request<PaymentIntentState>('/api/v1/deposits/' + depositId, { headers: authHeaders(userId) }),
  publicPayment: (token: string) => request<PublicPayment>('/api/v1/public/payments/' + encodeURIComponent(token)),
  confirmPublicPayment: (token: string) => request<{ public_id: string; status: string; remittance_status: string }>('/api/v1/public/payments/' + encodeURIComponent(token) + '/confirm', { method: 'POST', body: '{}' }),
  review: (userId: string, remittanceId: string, decision: 'approved' | 'rejected') => request(`/api/v1/remittances/${remittanceId}/compliance-review`, {
    method: 'POST', headers: { ...authHeaders(userId), 'Idempotency-Key': `review-${crypto.randomUUID()}` },
    body: JSON.stringify({ decision, reason: 'Sandbox operator decision' }),
  }),
  payout: (userId: string, remittanceId: string) => request<{ public_id: string; pickup_code?: string; delivery_confirmation_required?: boolean; existing?: boolean }>('/api/v1/remittances/' + remittanceId + '/payout', {
    method: 'POST', headers: { ...authHeaders(userId), 'Idempotency-Key': `payout-${crypto.randomUUID()}` }, body: '{}',
  }),
  confirmPayoutDelivery: (userId: string, payoutId: string, body: { pickup_code: string; recipient_name: string; recipient_document_type: string; recipient_document_masked: string; receipt_reference?: string; notes?: string }) => request<{ public_id: string; status: string; delivery_confirmed_at: string; already_confirmed?: boolean }>(`/api/v1/payouts/${payoutId}/confirm-delivery`, {
    method: 'POST', headers: { ...authHeaders(userId), 'Idempotency-Key': `payout-delivery-${crypto.randomUUID()}` }, body: JSON.stringify(body),
  }),
  completePayout: (userId: string, payoutId: string) => request(`/api/v1/payouts/${payoutId}/simulate-completion`, {
    method: 'POST', headers: authHeaders(userId), body: '{}',
  }),
  reconcile: (userId: string, remittanceId: string) => request(`/api/v1/remittances/${remittanceId}/reconcile`, {
    method: 'POST', headers: { ...authHeaders(userId), 'Idempotency-Key': `reconcile-${crypto.randomUUID()}` },
    body: JSON.stringify({ notes: 'Sandbox exact match verified' }),
  }),
  notifications: (userId: string, limit = 50) => request<{ items: AppNotification[]; unread_count: number }>(`/api/v1/notifications?limit=${limit}`, { headers: authHeaders(userId) }),
  notificationsUnreadCount: (userId: string) => request<{ unread_count: number }>('/api/v1/notifications/unread-count', { headers: authHeaders(userId) }),
  markNotificationRead: (userId: string, publicId: string) => request<{ public_id: string; is_read: boolean }>(`/api/v1/notifications/${publicId}/read`, { method: 'POST', headers: authHeaders(userId), body: '{}' }),
  markAllNotificationsRead: (userId: string) => request<{ ok: boolean }>('/api/v1/notifications/read-all', { method: 'POST', headers: authHeaders(userId), body: '{}' }),
  securityStatus: (userId: string) => request<SecurityStatus>('/api/v1/account/security', { headers: authHeaders(userId) }),
  changePassword: (userId: string, currentPassword: string, newPassword: string) => request<{ changed: boolean }>('/api/v1/account/security/change-password', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ current_password: currentPassword, new_password: newPassword }),
  }),
  twoFactorSetup: (userId: string) => request<TwoFactorSetup>('/api/v1/account/security/2fa/setup', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({}),
  }),
  twoFactorConfirm: (userId: string, code: string) => request<TwoFactorConfirmResult>('/api/v1/account/security/2fa/confirm', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ code }),
  }),
  twoFactorDisable: (userId: string, password: string, code: string) => request<{ enabled: boolean }>('/api/v1/account/security/2fa/disable', {
    method: 'POST', headers: authHeaders(userId), body: JSON.stringify({ password, code }),
  }),
  sessions: (userId: string) => request<{ sessions: UserSession[] }>('/api/v1/auth/sessions', { headers: authHeaders(userId) }),
  revokeSession: (userId: string, sessionId: number) => request<{ revoked: boolean }>(`/api/v1/auth/sessions/${sessionId}`, {
    method: 'DELETE', headers: authHeaders(userId),
  }),
};
