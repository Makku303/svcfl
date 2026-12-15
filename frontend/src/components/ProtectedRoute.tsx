import type { ReactNode } from 'react';
import { Navigate } from 'react-router-dom';
import { hasPermission, useAuth } from '../auth/useAuth';
import Header from './Header';

interface ProtectedRouteProps {
  children: ReactNode;
  permission?: string;
}

export default function ProtectedRoute({ children, permission }: ProtectedRouteProps) {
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

  if (permission && !hasPermission(user, permission)) {
    return (
      <>
        <Header />
        <main className="page">
          <div className="alert alert--error" role="alert">
            <h1>Not authorized for check-in</h1>
            <p>
              You are signed in as {user.name} ({user.role}), but your account does not
              have permission to check in visits. Please contact your administrator if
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
