/**
 * API Base URL — the Laravel backend that serves Duka Mkononi.
 *
 * Must be the APEX host (https://dukamkononi.com), never `www`: Cloudflare
 * 301s (307 for POST) every `www.dukamkononi.com/api/*` request to the apex,
 * and a cross-origin redirect drops the `Authorization` header. Login kept
 * working (it carries no token and a 307 preserves the POST body) while every
 * authenticated call arrived without its bearer token — the API answered 401
 * "Token inahitajika", so the app cleared the session ("login again") or showed
 * empty screens.
 *
 * For local development against `php artisan serve`, temporarily override this
 * value (e.g. Android emulator: http://10.0.2.2:8000).
 */
export const API_BASE_URL: string =
  process.env.EXPO_PUBLIC_API_BASE_URL || 'https://dukamkononi.com';

/**
 * Fallback host, used only if the primary host is unreachable. It resolves to
 * the same backend, served IPv4-only via Render, which sidesteps bad IPv6
 * routes on some carriers.
 */
export const API_FALLBACK_URL: string =
  process.env.EXPO_PUBLIC_API_FALLBACK_URL ||
  'https://duka-mkononi-backend2.onrender.com';

/** Hosts to try, in order, for API requests that need to survive a bad route. */
export const API_BASE_URLS: string[] = [API_BASE_URL, API_FALLBACK_URL];
