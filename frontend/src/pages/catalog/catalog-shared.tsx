export function OrderableBadge({
  orderable,
  reason,
}: {
  orderable: boolean;
  reason: string;
}) {
  return (
    <span
      className={
        orderable ? 'status-badge status-badge--ok' : 'status-badge status-badge--blocked'
      }
    >
      {reason}
    </span>
  );
}

export function ErrorSummary({
  message,
  fieldErrors,
  id,
}: {
  message: string | null;
  fieldErrors: Record<string, string[]>;
  id: string;
}) {
  if (!message) {
    return null;
  }
  const entries = Object.entries(fieldErrors);
  return (
    <div className="alert alert--error" role="alert" id={id} tabIndex={-1}>
      <p>{message}</p>
      {entries.length > 0 ? (
        <ul className="error-summary__list">
          {entries.map(([key, messages]) => (
            <li key={key}>
              {messages.join(' ')}
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}
