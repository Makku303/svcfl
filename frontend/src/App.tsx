import { Navigate, Route, Routes } from 'react-router-dom';
import ProtectedRoute from './components/ProtectedRoute';
import CatalogPage from './pages/CatalogPage';
import CashierPage from './pages/CashierPage';
import CheckInPage from './pages/CheckInPage';
import LoginPage from './pages/LoginPage';
import VisitSummaryPage from './pages/VisitSummaryPage';
import SpecimenWorkflowPage from './pages/SpecimenWorkflowPage';
import ReviewerPage from './pages/ReviewerPage';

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
      <Route
        path="/cashier"
        element={
          <ProtectedRoute
            permission="post_payments"
            areaLabel="cashier"
            deniedAction="post payments"
          >
            <CashierPage />
          </ProtectedRoute>
        }
      />
      <Route
        path="/specimens"
        element={
          <ProtectedRoute
            anyPermissions={[
              'collect_specimens',
              'receive_specimens',
              'reject_specimens',
              'recollect_specimens',
              'enter_results',
            ]}
            areaLabel="specimen collection and receiving"
            deniedAction="collect or receive specimens"
          >
            <SpecimenWorkflowPage />
          </ProtectedRoute>
        }
      />
      <Route
        path="/results/review"
        element={
          <ProtectedRoute
            anyPermissions={['review_results', 'authorize_results']}
            areaLabel="result review"
            deniedAction="review or authorize results"
          >
            <ReviewerPage />
          </ProtectedRoute>
        }
      />
      <Route path="/" element={<Navigate to="/check-in" replace />} />
      <Route path="*" element={<Navigate to="/check-in" replace />} />
    </Routes>
  );
}
