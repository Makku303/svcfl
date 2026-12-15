import { Navigate, Route, Routes } from 'react-router-dom';
import ProtectedRoute from './components/ProtectedRoute';
import CatalogPage from './pages/CatalogPage';
import CheckInPage from './pages/CheckInPage';
import LoginPage from './pages/LoginPage';
import VisitSummaryPage from './pages/VisitSummaryPage';

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route
        path="/check-in"
        element={
          <ProtectedRoute permission="check_in_visits">
            <CheckInPage />
          </ProtectedRoute>
        }
      />
      <Route
        path="/visits/:visitId"
        element={
          <ProtectedRoute permission="check_in_visits">
            <VisitSummaryPage />
          </ProtectedRoute>
        }
      />
      <Route
        path="/catalog"
        element={
          <ProtectedRoute
            anyPermissions={['manage_catalog', 'place_orders']}
            areaLabel="catalog"
            deniedAction="browse the catalog"
          >
            <CatalogPage />
          </ProtectedRoute>
        }
      />
      <Route path="/" element={<Navigate to="/check-in" replace />} />
      <Route path="*" element={<Navigate to="/check-in" replace />} />
    </Routes>
  );
}
