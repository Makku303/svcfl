import { useEffect, useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { createExamination, createPackage, listExaminations, listPackages } from '../api/catalog';
import { getErrorMessage, getErrorStatus } from '../api/errors';
import type { CreateExaminationPayload } from '../api/types';
import { hasPermission, useAuth } from '../auth/useAuth';
import ExaminationDetail from './catalog/ExaminationDetail';
import ExaminationForm from './catalog/ExaminationForm';
import PackageDetail from './catalog/PackageDetail';
import { PackageCreateForm } from './catalog/PackageForms';
import {
  currentPriceDisplay,
  examinationOrderableReason,
  formatDateTime,
  packageOrderableReason,
} from './catalog/catalog-utils';
import { OrderableBadge } from './catalog/catalog-shared';

function matchesSearch(code: string, name: string, query: string): boolean {
  const q = query.trim().toLowerCase();
  if (q === '') {
    return true;
  }
  return code.toLowerCase().includes(q) || name.toLowerCase().includes(q);
}

export default function CatalogPage() {
  const { user } = useAuth();
  const canManage = hasPermission(user, 'manage_catalog');
  const canEnableClinicalMetadata = hasPermission(
    user,
    'enable_clinical_metadata',
  );

  const [examSearch, setExamSearch] = useState('');
  const [pkgSearch, setPkgSearch] = useState('');
  const [showExamCreate, setShowExamCreate] = useState(false);
  const [showPkgCreate, setShowPkgCreate] = useState(false);
  const [selectedExamId, setSelectedExamId] = useState<number | null>(null);
  const [selectedPkgId, setSelectedPkgId] = useState<number | null>(null);

  const examDetailHeadingRef = useRef<HTMLHeadingElement>(null);
  const pkgDetailHeadingRef = useRef<HTMLHeadingElement>(null);

  const examinationsQuery = useQuery({
    queryKey: ['catalog-examinations'],
    queryFn: listExaminations,
  });
  const packagesQuery = useQuery({
    queryKey: ['catalog-packages'],
    queryFn: listPackages,
  });

  useEffect(() => {
    if (selectedExamId !== null) {
      examDetailHeadingRef.current?.focus();
    }
  }, [selectedExamId]);

  useEffect(() => {
    if (selectedPkgId !== null) {
      pkgDetailHeadingRef.current?.focus();
    }
  }, [selectedPkgId]);

  const examinations = useMemo(
    () => examinationsQuery.data ?? [],
    [examinationsQuery.data],
  );
  const packages = useMemo(() => packagesQuery.data ?? [], [packagesQuery.data]);

  const filteredExaminations = useMemo(
    () =>
      examinations.filter((exam) => matchesSearch(exam.code, exam.name, examSearch)),
    [examinations, examSearch],
  );
  const filteredPackages = useMemo(
    () => packages.filter((pkg) => matchesSearch(pkg.code, pkg.name, pkgSearch)),
    [packages, pkgSearch],
  );

  const examErrorStatus = examinationsQuery.error
    ? getErrorStatus(examinationsQuery.error)
    : null;
  const pkgErrorStatus = packagesQuery.error
    ? getErrorStatus(packagesQuery.error)
    : null;

  return (
    <main className="page page--wide">
      <h1>Catalog</h1>
      <p className="page__intro">
        Browse examinations and packages, review prices and history, and — with
        catalog administrator permission — maintain approved catalog data.
        Inactive or expired items cannot be newly ordered.
      </p>

      {!canManage ? (
        <div className="alert" role="status">
          <p>
            You have read-only catalog access. Catalog administration requires
            the <strong>catalog_administrator</strong> permission (
            <code>manage_catalog</code>); create, edit, price, version, and
            deactivate controls are not shown.
          </p>
        </div>
      ) : null}

      <section aria-labelledby="examinations-heading">
        <h2 id="examinations-heading">Examinations</h2>

        <div className="field catalog-search">
          <label htmlFor="exam-search">Search examinations by code or name</label>
          <input
            id="exam-search"
            type="search"
            value={examSearch}
            onChange={(e) => setExamSearch(e.target.value)}
            placeholder="e.g. CBC or code"
          />
        </div>

        {canManage && !showExamCreate ? (
          <p>
            <button
              type="button"
              className="btn btn--primary"
              onClick={() => setShowExamCreate(true)}
            >
              Create examination
            </button>
          </p>
        ) : null}

        {showExamCreate && canManage ? (
          <div>
            <h3>Create examination</h3>
            <ExaminationForm
              idPrefix="exam-create"
              canEnableClinicalMetadata={canEnableClinicalMetadata}
              onSubmit={(payload) =>
                createExamination(payload as CreateExaminationPayload)
              }
              onDone={() => setShowExamCreate(false)}
            />
          </div>
        ) : null}

        {examinationsQuery.isLoading ? (
          <p role="status">Loading examinations…</p>
        ) : examinationsQuery.error ? (
          <div className="alert alert--error" role="alert">
            <p>
              {examErrorStatus === 403
                ? 'You are not authorized to browse the catalog.'
                : getErrorMessage(examinationsQuery.error)}
            </p>
          </div>
        ) : filteredExaminations.length === 0 ? (
          <p className="muted" role="status">
            {examinations.length === 0
              ? 'No examinations in the catalog yet.'
              : 'No examinations match that search.'}
          </p>
        ) : (
          <div className="table-wrap">
            <table className="data-table">
              <caption>Examinations</caption>
              <thead>
                <tr>
                  <th scope="col">Code</th>
                  <th scope="col">Name</th>
                  <th scope="col">Current price</th>
                  <th scope="col">Status</th>
                  <th scope="col">Details</th>
                </tr>
              </thead>
              <tbody>
                {filteredExaminations.map((exam) => (
                  <tr key={exam.id}>
                    <td>{exam.code}</td>
                    <td>{exam.name}</td>
                    <td>{currentPriceDisplay(exam)}</td>
                    <td>
                      <OrderableBadge
                        orderable={exam.is_orderable_now}
                        reason={examinationOrderableReason(exam)}
                      />
                    </td>
                    <td>
                      <button
                        type="button"
                        className="btn btn--secondary"
                        onClick={() => setSelectedExamId(exam.id)}
                        aria-expanded={selectedExamId === exam.id}
                      >
                        View details
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {selectedExamId !== null ? (
          <div ref={examDetailHeadingRef} tabIndex={-1}>
            <ExaminationDetail
              examinationId={selectedExamId}
              canManage={canManage}
              canEnableClinicalMetadata={canEnableClinicalMetadata}
              onClose={() => setSelectedExamId(null)}
            />
          </div>
        ) : null}
      </section>

      <section aria-labelledby="packages-heading">
        <h2 id="packages-heading">Packages</h2>

        <div className="field catalog-search">
          <label htmlFor="pkg-search">Search packages by code or name</label>
          <input
            id="pkg-search"
            type="search"
            value={pkgSearch}
            onChange={(e) => setPkgSearch(e.target.value)}
            placeholder="e.g. PANEL or code"
          />
        </div>

        {canManage && !showPkgCreate ? (
          <p>
            <button
              type="button"
              className="btn btn--primary"
              onClick={() => setShowPkgCreate(true)}
            >
              Create package
            </button>
          </p>
        ) : null}

        {showPkgCreate && canManage ? (
          <div>
            <h3>Create package</h3>
            <PackageCreateForm
              idPrefix="pkg-create"
              examinations={examinations}
              onSubmit={(payload) => createPackage(payload)}
              onDone={() => setShowPkgCreate(false)}
            />
          </div>
        ) : null}

        {packagesQuery.isLoading ? (
          <p role="status">Loading packages…</p>
        ) : packagesQuery.error ? (
          <div className="alert alert--error" role="alert">
            <p>
              {pkgErrorStatus === 403
                ? 'You are not authorized to browse the catalog.'
                : getErrorMessage(packagesQuery.error)}
            </p>
          </div>
        ) : filteredPackages.length === 0 ? (
          <p className="muted" role="status">
            {packages.length === 0
              ? 'No packages in the catalog yet.'
              : 'No packages match that search.'}
          </p>
        ) : (
          <div className="table-wrap">
            <table className="data-table">
              <caption>Packages</caption>
              <thead>
                <tr>
                  <th scope="col">Code</th>
                  <th scope="col">Name</th>
                  <th scope="col">Current price</th>
                  <th scope="col">Saleable window</th>
                  <th scope="col">Status</th>
                  <th scope="col">Details</th>
                </tr>
              </thead>
              <tbody>
                {filteredPackages.map((pkg) => (
                  <tr key={pkg.id}>
                    <td>{pkg.code}</td>
                    <td>{pkg.name}</td>
                    <td>{currentPriceDisplay(pkg)}</td>
                    <td>
                      {formatDateTime(pkg.effective_from)} →{' '}
                      {formatDateTime(pkg.effective_to)}
                    </td>
                    <td>
                      <OrderableBadge
                        orderable={pkg.is_orderable_now}
                        reason={packageOrderableReason(pkg)}
                      />
                    </td>
                    <td>
                      <button
                        type="button"
                        className="btn btn--secondary"
                        onClick={() => setSelectedPkgId(pkg.id)}
                        aria-expanded={selectedPkgId === pkg.id}
                      >
                        View details
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {selectedPkgId !== null ? (
          <div ref={pkgDetailHeadingRef} tabIndex={-1}>
            <PackageDetail
              packageId={selectedPkgId}
              canManage={canManage}
              examinations={examinations}
              onClose={() => setSelectedPkgId(null)}
            />
          </div>
        ) : null}
      </section>
    </main>
  );
}
