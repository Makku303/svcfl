import axios from 'axios';

interface LaravelErrorBody {
  message?: string;
  errors?: Record<string, string[]>;
}

export function getFieldErrors(error: unknown): Record<string, string[]> {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as LaravelErrorBody | undefined;
    if (data?.errors && typeof data.errors === 'object') {
      return data.errors;
    }
  }
  return {};
}

export function getErrorStatus(error: unknown): number | null {
  if (axios.isAxiosError(error)) {
    return error.response?.status ?? null;
  }
  return null;
}

export function getErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const status = error.response?.status;
    const data = error.response?.data as LaravelErrorBody | undefined;

    if (!error.response) {
      return 'Could not reach the server. Check your connection and try again.';
    }
    if (status === 401) {
      return 'Your email or password is incorrect, or your session has expired. Please sign in again.';
    }
    if (status === 419) {
      return 'Your session has expired. Please refresh the page and try again.';
    }
    if (status === 403) {
      return data?.message ?? 'You are not authorized to perform this action.';
    }
    if (status === 404) {
      return data?.message ?? 'The requested record was not found.';
    }
    if (status === 409) {
      return data?.message ?? 'This request conflicts with an existing record. Please review and try again.';
    }
    if (status === 422) {
      return data?.message ?? 'Please correct the highlighted fields and try again.';
    }
    if (status !== undefined && status >= 500) {
      return 'The server encountered an error. Please try again.';
    }
    return data?.message ?? error.message ?? 'Something went wrong. Please try again.';
  }
  if (error instanceof Error) {
    return error.message;
  }
  return 'Something went wrong. Please try again.';
}
