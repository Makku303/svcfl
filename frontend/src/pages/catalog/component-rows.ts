export interface ComponentRow {
  key: string;
  examinationId: string;
  quantity: string;
}

let rowCounter = 0;

export function newComponentRow(): ComponentRow {
  rowCounter += 1;
  return { key: `row-${rowCounter}`, examinationId: '', quantity: '1' };
}
