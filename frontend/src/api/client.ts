import axios from 'axios';

// Sanctum stateful mode (B1-T2): authentication rides on the session
// cookie. `withCredentials` sends cookies cross-origin and
// `withXSRFToken` attaches the XSRF-TOKEN cookie value as a header so
// Laravel's CSRF validation passes on state-changing requests.
//
// The XSRF-TOKEN cookie only exists after the browser has called
// GET /sanctum/csrf-cookie (see ensureCsrfCookie below). Without that
// priming request the first POST (e.g. login) has no token to send and
// Laravel rejects it with 419 "CSRF token mismatch."
// The API host must match the page host (localhost): cookies set for
// 127.0.0.1 are not readable by JavaScript running on localhost, so
// axios could never attach the XSRF-TOKEN header and every POST
// failed with 419. Keep VITE_API_BASE_URL on http://localhost:8000.
const apiBaseURL =
  import.meta.env.VITE_API_BASE_URL ?? 'http://localhost:8000/api/v1';

// Origin of the API (scheme + host + port), used to derive the
// /sanctum/csrf-cookie URL which lives outside the /api/v1 prefix.
const apiOrigin = new URL(apiBaseURL).origin;

export const api = axios.create({
  baseURL: apiBaseURL,
  withCredentials: true,
  withXSRFToken: true,
});

let csrfPrimed: Promise<void> | null = null;

/**
 * Prime the XSRF-TOKEN + session cookies via Sanctum's csrf-cookie
 * endpoint. Safe to call repeatedly: concurrent callers share one
 * in-flight request, and later calls are no-ops once primed. Call
 * {@link resetCsrfPriming} after a 419 so the next call re-primes.
 */
export function ensureCsrfCookie(): Promise<void> {
  csrfPrimed ??= axios
    .get(`${apiOrigin}/sanctum/csrf-cookie`, {
      withCredentials: true,
      withXSRFToken: true,
    })
    .then(() => undefined)
    .catch((error: unknown) => {
      // Allow a later retry instead of caching a failed prime forever.
      csrfPrimed = null;
      throw error;
    });
  return csrfPrimed;
}

export function resetCsrfPriming(): void {
  csrfPrimed = null;
}

// Self-heal stale/expired tokens (e.g. session expired while the tab
// stayed open): on 419, re-prime the cookie and replay the request
// exactly once. The `_csrfRetried` flag prevents an infinite loop if
// the retry also fails.
api.interceptors.response.use(undefined, async (error: unknown) => {
  if (!axios.isAxiosError(error)) {
    return Promise.reject(error);
  }

  const config = error.config as
    | (typeof error.config & { _csrfRetried?: boolean })
    | undefined;

  if (
    error.response?.status !== 419 ||
    !config ||
    config._csrfRetried ||
    // Never intercept the priming request itself.
    config.url?.includes('/sanctum/csrf-cookie')
  ) {
    return Promise.reject(error);
  }

  config._csrfRetried = true;
  resetCsrfPriming();
  await ensureCsrfCookie();
  return api.request(config);
});