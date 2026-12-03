export function getCsrfToken(apiBase: string, fetcher?: typeof fetch): Promise<string>;
export function clearCsrfToken(): void;
