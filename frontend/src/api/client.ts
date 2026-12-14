import axios from 'axios';

// Sanctum stateful mode (B1-T2): authentication rides on the session
// cookie. `withCredentials` sends cookies cross-origin and
// `withXSRFToken` attaches the XSRF-TOKEN cookie value as a header so
// Laravel's CSRF validation passes on state-changing requests. The SPA
// must first obtain cookies via a credentialed request (e.g. login).
export const api = axios.create({
    baseURL: import.meta.env.VITE_API_BASE_URL ?? 'http://127.0.0.1:8000/api/v1',
    withCredentials: true,
    withXSRFToken: true,
});