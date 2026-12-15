import { api, ensureCsrfCookie } from './client';
import type { User } from './types';

interface LoginResponse {
  user: User;
}

interface UserResponse {
  user: User;
}

export async function login(email: string, password: string): Promise<User> {
  // Obtain the XSRF-TOKEN/session cookies first; without them Laravel
  // rejects this POST with 419 "CSRF token mismatch."
  await ensureCsrfCookie();
  const { data } = await api.post<LoginResponse>('/login', { email, password });
  return data.user;
}

export async function fetchCurrentUser(): Promise<User> {
  const { data } = await api.get<UserResponse>('/user');
  return data.user;
}

export async function logout(): Promise<void> {
  await ensureCsrfCookie();
  await api.post('/logout');
}
