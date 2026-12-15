import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  createPackageVersion,
  deactivatePackage,
  getPackage,
  reactivatePackage,
  recordPackagePrice,
  updatePackage,
} from '../../api/catalog';
import { getErrorMessage, getErrorStatus } from '../../api/errors';
import type { CatalogPackage, Examination } from '../../api/types';
import { PackageEditForm, PackageVersionForm } from './PackageForms';
import PriceHistory from './PriceHistory';
import RecordPriceForm from './RecordPriceForm';
import ToggleActiveControl from './ToggleActiveControl';
import {
  currentPriceDisplay,
  formatDateTime,
  formatPrice,
  packageOrderableReason,
} from './catalog-utils';
import { OrderableBadge } from './catalog-shared';

interface PackageDetailProps {
  packageId: number;
  canManage: boolean;
  examinations: Examination[];
  onClose: () => void;
}

export default function PackageDetail({
  packageId,
  canManage,
  examinations,
  onClose,
}: PackageDetailProps) {
  const [editing, setEditing] = useState(false);
  const [creatingVersion, setCreatingVersion] = useState(false);

  const { data: pkgData, isLoading, error } = useQuery({
    queryKey: ['catalog-package', packageId],
    queryFn: () => getPackage(packageId),
  });

  if (isLoading) {
    return (
      <section aria-labelledby={`pkg-detail-${packageId}-heading`}>
        <h3 id={`pkg-detail-${packageId}-heading`} tabIndex={-1}>
          Package details
        </h3>
        <p role="status">Loading package…</p>
      </section>
    );
  }

  if (error || !pkgData) {
    const status = error ? getErrorStatus(error) : null;
    return (
      <section aria-labelledby={`pkg-detail-${packageId}-heading`}>
        <h3 id={`pkg-detail-${packageId}-heading`} tabIndex={-1}>
          Package details
        </h3>
        <div className="alert alert--error" role="alert">
          <p>{status === 404 ? 'Package not found.' : error ? getErrorMessage(error) : 'No package was returned by the server.'}</p>
        </div>
        <button type="button" className="btn btn--secondary" onClick={onClose}>
          Close details
        </button>
      </section>
    );
  }

  const pkg: CatalogPackage = pkgData;
  const versions = pkg.versions ?? [];

  return (
    <section aria-labelledby={`pkg-detail-${pkg.id}-heading`}>
      <h3 id={`pkg-detail-${pkg.id}-heading`} tabIndex={-1}>
        {pkg.code} — {pkg.name}
      </h3>
      <p>
        <OrderableBadge
          orderable={pkg.is_orderable_now}
          reason={packageOrderableReason(pkg)}
        />{' '}
        <span className="muted">
          {pkg.is_active ? 'Active' : 'Inactive'} · Current price{' '}
          {currentPriceDisplay(pkg)}
        </span>
      </p>

      <dl className="summary-grid">
        <div>
          <dt>Code</dt>
          <dd>{pkg.code}</dd>
        </div>
        <div>
          <dt>Name</dt>
          <dd>{pkg.name}</dd>
        </div>
        {pkg.description ? (
          <div>
            <dt>Description</dt>
            <dd>{pkg.description}</dd>
          </div>
        ) : null}
        <div>
          <dt>Saleable from</dt>
          <dd>{formatDateTime(pkg.effective_from)}</dd>
        </div>
        <div>
          <dt>Saleable to</dt>
          <dd>{formatDateTime(pkg.effective_to)}</dd>
        </div>
        <div>
          <dt>Current price (cache)</dt>
          <dd>{formatPrice(pkg.unit_price)}</dd>
        </div>
        <div>
          <dt>Price in effect now</dt>
          <dd>{currentPriceDisplay(pkg)}</dd>
        </div>
      </dl>

      <h4>Versions</h4>
      {versions.length === 0 ? (
        <p className="muted">No composition versions recorded.</p>
      ) : (
        <ol className="history-list">
          {versions.map((version) => (
            <li key={version.id} className="history-entry">
              <span className="history-entry__status">
                Version {version.version_number}
              </span>
              <span className="history-entry__meta">
                {formatDateTime(version.effective_from)} →{' '}
                {formatDateTime(version.effective_to)}
                {version.created_by !== null
                  ? ` · Created by Staff #${version.created_by}`
                  : ''}
              </span>
              {version.components.length > 0 ? (
                <ul className="component-list">
                  {version.components.map((component) => (
                    <li key={component.examination_id}>
                      {component.examination_code ?? `Examination #${component.examination_id}`}
                      {component.examination_name ? ` — ${component.examination_name}` : ''}{' '}
                      × {component.quantity}
                    </li>
                  ))}
                </ul>
              ) : (
                <span className="history-entry__detail">No components.</span>
              )}
            </li>
          ))}
        </ol>
      )}

      <h4>Price history</h4>
      <PriceHistory
        records={pkg.price_records}
        caption={`Price history for package ${pkg.code}`}
      />

      {canManage ? (
        <>
          <RecordPriceForm
            idPrefix={`pkg-${pkg.id}`}
            heading="Record a new price"
            onSubmit={(payload) => recordPackagePrice(pkg.id, payload)}
            invalidateKeys={[
              ['catalog-packages'],
              ['catalog-package', pkg.id],
            ]}
            onSuccessMessage={`New price recorded for ${pkg.code}.`}
          />

          {editing ? (
            <div>
              <h4>Edit package definition</h4>
              <PackageEditForm
                idPrefix={`pkg-edit-${pkg.id}`}
                pkg={pkg}
                onSubmit={(payload) => updatePackage(pkg.id, payload)}
                onDone={() => setEditing(false)}
              />
            </div>
          ) : (
            <p>
              <button
                type="button"
                className="btn btn--secondary"
                onClick={() => setEditing(true)}
              >
                Edit package definition
              </button>
            </p>
          )}

          {creatingVersion ? (
            <div>
              <h4>Create new version</h4>
              <PackageVersionForm
                idPrefix={`pkg-version-${pkg.id}`}
                packageId={pkg.id}
                examinations={examinations}
                onSubmit={(payload) => createPackageVersion(pkg.id, payload)}
                onDone={() => setCreatingVersion(false)}
              />
            </div>
          ) : (
            <p>
              <button
                type="button"
                className="btn btn--secondary"
                onClick={() => setCreatingVersion(true)}
              >
                Create new version
              </button>
            </p>
          )}

          <ToggleActiveControl
            idPrefix={`pkg-${pkg.id}`}
            label={`package ${pkg.code}`}
            isActive={pkg.is_active}
            onToggle={() =>
              pkg.is_active ? deactivatePackage(pkg.id) : reactivatePackage(pkg.id)
            }
            invalidateKeys={[
              ['catalog-packages'],
              ['catalog-package', pkg.id],
            ]}
            deactivateCopy="Deactivating prevents this package from being newly ordered. Existing orders and history are preserved."
            reactivateCopy="Reactivating allows this package to be newly ordered again when it is in its saleable window and priced."
          />
        </>
      ) : (
        <p className="muted">
          Catalog administration requires the catalog_administrator permission.
          You have read-only access.
        </p>
      )}

      <p>
        <button type="button" className="btn btn--secondary" onClick={onClose}>
          Close details
        </button>
      </p>
      <p className="muted">
        Created {formatDateTime(pkg.created_at)} · Updated{' '}
        {formatDateTime(pkg.updated_at)}
      </p>
    </section>
  );
}
