// Standback API para el plan free de Cloudflare.
//
// Cloudflare Containers requiere Workers Paid, así que la capa PHP/Yii2 vive en
// un segundo servidor UpCloud (otra región). Este Worker solo hace de proxy:
// no ejecuta PHP, no guarda estado y no necesita Durable Objects.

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

function originFromEnv(env) {
  const raw = requireEnv(env, "STANDBY_API_ORIGIN");
  let origin;

  try {
    origin = new URL(raw);
  } catch {
    throw new Error("STANDBY_API_ORIGIN debe ser una URL absoluta http(s)");
  }

  if (origin.protocol !== "https:" && origin.protocol !== "http:") {
    throw new Error("STANDBY_API_ORIGIN debe usar http o https");
  }
  if (origin.username || origin.password) {
    throw new Error("STANDBY_API_ORIGIN no debe incluir credenciales");
  }
  if (origin.pathname !== "/" || origin.search || origin.hash) {
    throw new Error("STANDBY_API_ORIGIN debe ser solo el origen (scheme + host)");
  }

  return origin;
}

function proxyHeaders(request, env, clientUrl) {
  const headers = new Headers(request.headers);

  // El Worker es el único proxy de confianza entre el navegador y el API standby.
  // Se eliminan los headers que el cliente podría falsificar y se generan aquí.
  headers.delete("host");
  headers.delete("x-forwarded-for");
  headers.delete("x-forwarded-host");
  headers.delete("x-forwarded-proto");
  headers.delete("x-standby-token");

  const clientIp = request.headers.get("cf-connecting-ip");
  if (clientIp) {
    headers.set("x-forwarded-for", clientIp);
  }
  headers.set("x-forwarded-host", clientUrl.host);
  headers.set("x-forwarded-proto", clientUrl.protocol.replace(":", ""));
  headers.set("x-standby-token", requireEnv(env, "STANDBY_API_TOKEN"));

  return headers;
}

function buildTarget(request, env) {
  const clientUrl = new URL(request.url);
  const origin = originFromEnv(env);
  const target = new URL(clientUrl.pathname + clientUrl.search, origin);
  const headers = proxyHeaders(request, env, clientUrl);

  const init = {
    method: request.method,
    headers,
    redirect: "manual"
  };

  if (request.method !== "GET" && request.method !== "HEAD") {
    init.body = request.body;
    init.duplex = "half";
  }

  return new Request(target, init);
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);

    if (url.pathname === "/__standby/status") {
      let configured = true;
      try {
        originFromEnv(env);
        requireEnv(env, "STANDBY_API_TOKEN");
      } catch {
        configured = false;
      }

      return Response.json(
        {
          status: configured ? "ok" : "misconfigured",
          service: "sederg-pay-api-standby",
          mode: "free-worker-proxy",
          originConfigured: configured,
          tokenConfigured: configured
        },
        {
          status: configured ? 200 : 503,
          headers: { "cache-control": "no-store" }
        }
      );
    }

    try {
      return await fetch(buildTarget(request, env));
    } catch (error) {
      console.error("Error al contactar con el API standby:", error);
      return Response.json(
        { error: "standby_unavailable", message: "No se pudo contactar con el API standby" },
        { status: 502, headers: { "cache-control": "no-store" } }
      );
    }
  }
};
