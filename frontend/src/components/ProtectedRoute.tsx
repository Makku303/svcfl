import type { ReactNode } from 'react';
import { Navigate } from 'react-router-dom';
import { hasPermission, useAuth } from '../auth/useAuth';
import Header from './Header';

interface ProtectedRouteProps {
  children: ReactNode;
  permission?: string;
  /** Any-of permissions: access granted when the user has at least one. */
  anyPermissions?: string[];
  /** Human-readable area name for the denied state. */
  areaLabel?: string;
  /** Human-readable action description for the denied state. */
  deniedAction?: string;
}

export default function ProtectedRoute({
  children,
  permission,
  anyPermissions,
  areaLabel,
  deniedAction,
}: ProtectedRouteProps) {
  const { user, loading } = useAuth();

  if (loading) {
    return (
      <div className="page">
        <p role="status">Loading…</p>
      </div>
    );
  }

  if (!user) {
    return <Navigate to="/login" replace />;
  }

  const requiredPermissions = anyPermissions ?? (permission ? [permission] : []);
  const hasRequired =
    requiredPermissions.length === 0 ||
    requiredPermissions.some((perm) => hasPermission(user, perm));

  if (!hasRequired) {
    const area = areaLabel ?? 'this area';
    const action =
      deniedAction ??
      (permission === 'check_in_visits'
        ? 'check in visits'
        : 'access this area');
    return (
      <>
        <Header />
        <main className="page">
          <div className="alert alert--error" role="alert">
            <h1>Not authorized for {area}</h1>
            <p>
              You are signed in as {user.name} ({user.role}), but your account does not
              have permission to {action}. Please contact your administrator if
              you need access.
            </p>
          </div>
        </main>
      </>
    );
  }

  return (
    <>
      <Header />
      {children}
    </>
  );
}
