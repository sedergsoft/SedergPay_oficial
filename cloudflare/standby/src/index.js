import { DurableObject } from "cloudflare:workers";

const DEFAULT_PORT = 8080;
const STARTUP_ATTEMPTS = 100;
const STARTUP_DELAY_MS = 200;

function asString(value) {
  return value === undefined || value === null ? undefined : String(value);
}

function requireEnv(env, name) {
  const value = asString(env[name]);
  if (!value || value.startsWith("REPLACE_WITH_")) {
    throw new Error(`Configura ${name} antes de desplegar el standby`);
  }
  return value;
}

function portFromEnv(env) {
  const raw = asString(env.STANDBY_PORT) ?? String(DEFAULT_PORT);
  const port = Number.parseInt(raw, 10);
  return Number.isInteger(port) && port > 0 ? port : DEFAULT_PORT;
}

function timeoutFromEnv(env) {
  const raw = asString(env.INACTIVITY_TIMEOUT_MS) ?? "600000";
  const value = Number.parseInt(raw, 10);
  return Number.isFinite(value) && value > 0 ? value : 600_000;
}

function containerEnv(env) {
  const values = {
    PORT: asString(env.STANDBY_PORT) ?? String(DEFAULT_PORT),
    SEDERG_DB_DSN: env.SEDERG_DB_DSN,
    SEDERG_DB_USER: env.SEDERG_DB_USER ?? "sederg_app",
    SEDERG_DB_PASSWORD: env.SEDERG_DB_PASSWORD,
    SEDERG_AUTH_MODE: env.SEDERG_AUTH_MODE ?? "production",
    SEDERG_ALLOW_DEV_HEADER_AUTH: env.SEDERG_ALLOW_DEV_HEADER_AUTH ?? "0",
    SEDERG_EXPOSE_AUTH_STATE: env.SEDERG_EXPOSE_AUTH_STATE ?? "0",
    SEDERG_DEBUG: env.SEDERG_DEBUG ?? "0",
    SEDERG_KYC_REQUIRED: env.SEDERG_KYC_REQUIRED ?? "1",
    SEDERG_THROTTLE_ENABLED: env.SEDERG_THROTTLE_ENABLED ?? "1",
    SEDERG_COOKIE_KEY: env.SEDERG_COOKIE_KEY,
    SEDERG_PII_KEY: env.SEDERG_PII_KEY,
    SEDERG_ACCOUNT_ENCRYPTION_KEY: env.SEDERG_ACCOUNT_ENCRYPTION_KEY,
    SEDERG_PRIVATE_STORAGE_PATH: env.SEDERG_PRIVATE_STORAGE_PATH,
    SEDERG_APP_URL: env.SEDERG_APP_URL,
    SEDERG_CORS_ORIGINS: env.SEDERG_CORS_ORIGINS,
    SEDERG_MAIL_TRANSPORT: env.SEDERG_MAIL_TRANSPORT ?? "api",
    SEDERG_MAIL_HOST: env.SEDERG_MAIL_HOST,
    SEDERG_MAIL_API_URL: env.SEDERG_MAIL_API_URL,
    SEDERG_MAIL_API_KEY: env.SEDERG_MAIL_API_KEY,
    SEDERG_MAIL_API_KEY_HEADER: env.SEDERG_MAIL_API_KEY_HEADER ?? "api-key",
    SEDERG_MAIL_FROM: env.SEDERG_MAIL_FROM,
    SEDERG_MAIL_FROM_NAME: env.SEDERG_MAIL_FROM_NAME ?? "SEDERG_PAY",
    SEDERG_OIDC_ISSUER: env.SEDERG_OIDC_ISSUER,
    SEDERG_OIDC_AUDIENCE: env.SEDERG_OIDC_AUDIENCE,
    SEDERG_OIDC_PUBLIC_KEY: env.SEDERG_OIDC_PUBLIC_KEY,
    SEDERG_OIDC_JWKS_URI: env.SEDERG_OIDC_JWKS_URI,
    SEDERG_TRUSTED_PROXIES: env.SEDERG_TRUSTED_PROXIES,
    SEDERG_CLAMD_HOST: env.SEDERG_CLAMD_HOST,
    SEDERG_CLAMD_PORT: env.SEDERG_CLAMD_PORT,
    YOOKASSA_SHOP_ID: env.YOOKASSA_SHOP_ID,
    YOOKASSA_SECRET_KEY: env.YOOKASSA_SECRET_KEY,
    YOOKASSA_ENVIRONMENT: env.YOOKASSA_ENVIRONMENT ?? "sandbox",
    YOOKASSA_API_BASE: env.YOOKASSA_API_BASE,
    YOOKASSA_RETURN_URL: env.YOOKASSA_RETURN_URL,
    YOOKASSA_WEBHOOK_IP_CHECK: env.YOOKASSA_WEBHOOK_IP_CHECK ?? "enforce",
    R2_ACCOUNT_ID: env.R2_ACCOUNT_ID,
    R2_BUCKET_NAME: env.R2_BUCKET_NAME,
    AWS_ACCESS_KEY_ID: env.AWS_ACCESS_KEY_ID,
    AWS_SECRET_ACCESS_KEY: env.AWS_SECRET_ACCESS_KEY
  };

  return Object.fromEntries(
    Object.entries(values)
      .filter(([, value]) => value !== undefined && value !== null)
      .map(([key, value]) => [key, String(value)])
  );
}

export class StandbyApiContainer extends DurableObject {
  constructor(ctx, env) {
    super(ctx, env);
    this.starting = undefined;

    if (ctx.container?.running) {
      void ctx.blockConcurrencyWhile(() =>
        ctx.container.setInactivityTimeout(timeoutFromEnv(env))
      );
    }
  }

  async fetch(request) {
    await this.ensureStarted();

    const port = portFromEnv(this.env);
    const target = new URL(request.url);
    target.protocol = "http:";
    target.host = `container:${port}`;

    const forwarded = new Request(target, request);
    forwarded.headers.delete("host");
    forwarded.headers.set(
      "x-forwarded-proto",
      new URL(request.url).protocol.replace(":", "") || "https"
    );

    const clientIp = request.headers.get("cf-connecting-ip");
    if (clientIp) {
      forwarded.headers.set("x-forwarded-for", clientIp);
    }

    return this.ctx.container.getTcpPort(port).fetch(forwarded);
  }

  async ensureStarted() {
    this.starting ??= this.startAndWaitForPort().finally(() => {
      this.starting = undefined;
    });
    await this.starting;
  }

  async startAndWaitForPort() {
    const container = this.ctx.container;
    if (!container) {
      throw new Error("Este Worker no tiene un Container asociado");
    }

    if (!container.running) {
      requireEnv(this.env, "SEDERG_DB_DSN");
      requireEnv(this.env, "SEDERG_DB_PASSWORD");
      requireEnv(this.env, "SEDERG_COOKIE_KEY");
      requireEnv(this.env, "SEDERG_PII_KEY");
      requireEnv(this.env, "SEDERG_ACCOUNT_ENCRYPTION_KEY");
      requireEnv(this.env, "R2_ACCOUNT_ID");
      requireEnv(this.env, "R2_BUCKET_NAME");
      requireEnv(this.env, "SEDERG_OIDC_ISSUER");
      requireEnv(this.env, "SEDERG_OIDC_JWKS_URI");
      requireEnv(this.env, "YOOKASSA_SHOP_ID");

      container.start({
        image: container.images.base,
        instance: asString(this.env.STANDBY_INSTANCE) ?? "standard-1",
        enableInternet: true,
        env: containerEnv(this.env)
      });
    }

    await container.setInactivityTimeout(timeoutFromEnv(this.env));

    const port = portFromEnv(this.env);
    const tcpPort = container.getTcpPort(port);
    let lastError;

    for (let attempt = 0; attempt < STARTUP_ATTEMPTS; attempt += 1) {
      try {
        const response = await tcpPort.fetch("http://container/health", {
          signal: AbortSignal.timeout(1000)
        });
        await response.body?.cancel();
        if (!response.ok) {
          throw new Error(`/health devolvió ${response.status}`);
        }
        return;
      } catch (error) {
        lastError = error;
        await scheduler.wait(STARTUP_DELAY_MS);
      }
    }

    throw new Error("El Container standby no alcanzó /health", { cause: lastError });
  }
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);

    if (url.pathname === "/__standby/status") {
      return Response.json({
        status: "ok",
        service: "sederg-pay-api-standby",
        mode: "standby"
      });
    }

    return env.STANDBY_API.getByName("standby").fetch(request);
  }
};
