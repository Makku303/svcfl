import type { PriceRecord } from '../../api/types';
import { formatDateTime, formatPrice } from './catalog-utils';

export default function PriceHistory({
  records,
  caption,
}: {
  records: PriceRecord[] | undefined;
  caption: string;
}) {
  if (!records || records.length === 0) {
    return <p className="muted">No price history recorded.</p>;
  }
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption>{caption}</caption>
        <thead>
          <tr>
            <th scope="col">Price</th>
            <th scope="col">Effective from</th>
            <th scope="col">Effective to</th>
            <th scope="col">Recorded by</th>
          </tr>
        </thead>
        <tbody>
          {records.map((record) => (
            <tr key={record.id}>
              <td>{formatPrice(record.unit_price)}</td>
              <td>{formatDateTime(record.effective_from)}</td>
              <td>{formatDateTime(record.effective_to)}</td>
              <td>
                {record.recorded_by !== null ? `Staff #${record.recorded_by}` : '—'}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
