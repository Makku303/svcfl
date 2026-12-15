import { Link, useNavigate } from 'react-router-dom';
import { hasPermission, useAuth } from '../auth/useAuth';

export default function Header() {
  const { user, logout } = useAuth();
  const navigate = useNavigate();

  async function handleLogout() {
    await logout();
    navigate('/login', { replace: true });
  }

  return (
    <header className="app-header">
      <div className="app-header__inner">
        <span className="app-header__title">SVCFL Laboratory</span>
        {user &&
        (hasPermission(user, 'manage_catalog') ||
          hasPermission(user, 'place_orders')) ? (
          <nav aria-label="Primary" className="app-header__nav">
            <Link to="/catalog">Catalog</Link>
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
