import { Link, useNavigate } from 'react-router-dom';
import { hasPermission, useAuth } from '../auth/useAuth';

export default function Header() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const canBrowseCatalog =
    hasPermission(user, 'manage_catalog') || hasPermission(user, 'place_orders');
  const canOpenCashier =
    hasPermission(user, 'post_payments') || hasPermission(user, 'reverse_payments');
  const canOpenSpecimens =
    hasPermission(user, 'collect_specimens') ||
    hasPermission(user, 'receive_specimens') ||
    hasPermission(user, 'reject_specimens') ||
    hasPermission(user, 'recollect_specimens') ||
    hasPermission(user, 'enter_results');
  const canOpenReviewer =
    hasPermission(user, 'review_results') ||
    hasPermission(user, 'authorize_results');

  async function handleLogout() {
    await logout();
    navigate('/login', { replace: true });
  }

  return (
    <header className="app-header">
      <div className="app-header__inner">
        <span className="app-header__title">SVCFL Laboratory</span>
        {user && (canBrowseCatalog || canOpenCashier || canOpenSpecimens || canOpenReviewer) ? (
          <nav aria-label="Primary" className="app-header__nav">
            {canBrowseCatalog ? <Link to="/catalog">Catalog</Link> : null}
            {canOpenCashier ? <Link to="/cashier">Cashier</Link> : null}
            {canOpenSpecimens ? <Link to="/specimens">Specimens</Link> : null}
            {canOpenReviewer ? <Link to="/results/review">Review results</Link> : null}
          </nav>
        ) : null}
        {user ? (
          <div className="app-header__user">
            <span>
              {user.name}
              <span className="app-header__role"> ({user.role})</span>
            </span>
            <button type="button" className="btn btn--secondary" onClick={handleLogout}>
              Logout
            </button>
          </div>
        ) : null}
      </div>
    </header>
  );
}
