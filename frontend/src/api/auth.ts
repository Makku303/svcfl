import { api } from './client';
import type { User } from './types';

interface LoginResponse {
  user: User;
}

interface UserResponse {
  user: User;
}

export async function login(email: string, password: string): Promise<User> {
  const { data } = await api.post<LoginResponse>('/login', { email, password });
  return data.user;
}

export async function fetchCurrentUser(): Promise<User> {
  const { data } = await api.get<UserResponse>('/user');
  return data.user;
}

export async function logout(): Promise<void> {
  await api.post('/logout');
}
