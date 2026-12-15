import { useNavigate } from 'react-router-dom';
import { useAuth } from '../auth/useAuth';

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
