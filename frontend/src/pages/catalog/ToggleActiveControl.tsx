import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getErrorMessage } from '../../api/errors';

interface ToggleActiveControlProps {
  idPrefix: string;
  label: string;
  isActive: boolean;
  onToggle: () => Promise<unknown>;
  invalidateKeys: (string | number)[][];
  deactivateCopy: string;
  reactivateCopy: string;
}

export default function ToggleActiveControl({
  idPrefix,
  label,
  isActive,
  onToggle,
  invalidateKeys,
  deactivateCopy,
  reactivateCopy,
}: ToggleActiveControlProps) {
  const queryClient = useQueryClient();
  const [confirming, setConfirming] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: () => onToggle(),
    onSuccess: async () => {
      setConfirming(false);
      setErrorMessage(null);
      setSuccessMessage(
        isActive ? `${label} deactivated.` : `${label} reactivated.`,
      );
      await Promise.all(
        invalidateKeys.map((key) => queryClient.invalidateQueries({ queryKey: key })),
      );
    },
    onError: (err) => {
      setErrorMessage(getErrorMessage(err));
      setSuccessMessage(null);
    },
  });

  const actionLabel = isActive ? `Deactivate ${label}` : `Reactivate ${label}`;

  return (
    <div>
      {errorMessage ? (
        <div className="alert alert--error" role="alert">
          {errorMessage}
        </div>
      ) : null}
      {successMessage ? (
        <div className="alert alert--success" role="status">
          {successMessage}
        </div>
      ) : null}
      {!confirming ? (
        <button
          type="button"
          className="btn btn--secondary"
          onClick={() => {
            setConfirming(true);
            setErrorMessage(null);
            setSuccessMessage(null);
          }}
        >
          {actionLabel}
        </button>
      ) : (
        <div className="confirm-box" role="group" aria-labelledby={`${idPrefix}-toggle-heading`}>
          <h4 id={`${idPrefix}-toggle-heading`} tabIndex={-1}>
            Confirm: {actionLabel}
          </h4>
          <p>{isActive ? deactivateCopy : reactivateCopy}</p>
          <div className="button-row">
            <button
              type="button"
              className="btn btn--primary"
              disabled={mutation.isPending}
              onClick={() => mutation.mutate()}
            >
              {mutation.isPending ? 'Working…' : `Yes, ${actionLabel.toLowerCase()}`}
            </button>
            <button
              type="button"
              className="btn btn--secondary"
              disabled={mutation.isPending}
              onClick={() => setConfirming(false)}
            >
              Cancel
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
