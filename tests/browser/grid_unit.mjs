// Unit test for the pure functions in scripts/bn_table_grid.js (sort, detail-row layout, number and date-time reading).
// Plain node, no browser, no network. Run: node tests/browser/grid_unit.mjs   (exit 0 = all PASS, 1 = any FAIL)
import { __test } from '../../scripts/bn_table_grid.js';

const { parseNumber, parseDate, isoToMs, sortRows, layoutOrder } = __test;
let failed = 0;
function eq(name, got, want) {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  if (!ok) failed += 1;
  console.log((ok ? 'PASS' : 'FAIL') + ': ' + name + (ok ? '' : '\n  got:  ' + JSON.stringify(got) + '\n  want: ' + JSON.stringify(want)));
}

// ---- money and numbers: read from the shown text, never computed ----
eq('money "MWK 1,234.50"', parseNumber('MWK 1,234.50'), 1234.5);
eq('money "MWK 10,000.00" > "MWK 9,999.00" as numbers', parseNumber('MWK 10,000.00') > parseNumber('MWK 9,999.00'), true);
eq('negative in brackets', parseNumber('(500)'), -500);
eq('percent', parseNumber('12%'), 12);
eq('amount then "of"', parseNumber('MWK 1,000 of MWK 5,000'), 1000);
eq('plain text is not a number', Number.isNaN(parseNumber('Overdue')), true);

// ---- dates and times ----
eq('ISO data-sort with time', isoToMs('2026-12-08T10:15:00'), Date.UTC(2026, 11, 8, 10, 15, 0));
eq('ISO data-sort bare date', isoToMs('2026-12-08'), Date.UTC(2026, 11, 8));
eq('not an ISO key', Number.isNaN(isoToMs('8 Dec 2026')), true);
eq('"8 Dec 2026, 10:15" carries the time', parseDate('8 Dec 2026, 10:15', true), Date.UTC(2026, 11, 8, 10, 15));
eq('same day, later time sorts after', parseDate('8 Dec 2026, 09:05', true) < parseDate('8 Dec 2026, 10:15', true), true);
eq('"8 Dec 2026" has no time', parseDate('8 Dec 2026', true), Date.UTC(2026, 11, 8));
eq('"2026-12-08 15:30:10"', parseDate('2026-12-08 15:30:10', true), Date.UTC(2026, 11, 8, 15, 30, 10));
eq('12-hour clock "3:05 pm"', parseDate('8/12/2026 3:05 pm', true), Date.UTC(2026, 11, 8, 15, 5));
eq('"12:10 am" is just after midnight', parseDate('8/12/2026 12:10 am', true), Date.UTC(2026, 11, 8, 0, 10));
eq('a later day beats a later time', parseDate('9 Dec 2026, 00:01', true) > parseDate('8 Dec 2026, 23:59', true), true);

// ---- sort ----
const mk = (idx, v) => ({ tr: 'tr' + idx, idx, sorts: [v], tail: [] });
const rows = [mk(0, 30), mk(1, 5), mk(2, null), mk(3, 100), mk(4, 5)];
const ids = (list) => list.map((r) => r.idx);
eq('ascending: numbers by value, ties keep page order, blanks last', ids(sortRows(rows, { col: 0, dir: 1 })), [1, 4, 0, 3, 2]);
eq('descending: blanks still last, ties keep page order', ids(sortRows(rows, { col: 0, dir: -1 })), [3, 0, 1, 4, 2]);
const words = [mk(0, 'banana'), mk(1, 'Apple'), mk(2, 'cherry 10'), mk(3, 'cherry 9')];
eq('text: natural, case-insensitive', ids(sortRows(words, { col: 0, dir: 1 })), [1, 0, 3, 2]);
const dates = [mk(0, isoToMs('2026-12-01T09:00:00')), mk(1, isoToMs('2026-12-08T10:15:00')), mk(2, isoToMs('2026-12-08T08:00:00'))];
eq('dates newest first (exact time)', ids(sortRows(dates, { col: 0, dir: -1 })), [1, 2, 0]);
eq('sorting does not change the page-order input', ids(rows), [0, 1, 2, 3, 4]);

// ---- detail rows stay under their row; totals stay last ----
const loanA = { tr: 'loanA', idx: 0, sorts: [1], tail: ['standingA'] };
const loanB = { tr: 'loanB', idx: 1, sorts: [3], tail: ['standingB1', 'standingB2'] };
const loanC = { tr: 'loanC', idx: 2, sorts: [2], tail: [] };
const sorted = sortRows([loanA, loanB, loanC], { col: 0, dir: -1 });
eq('layout after a descending sort: each detail row directly under its parent',
  layoutOrder(['note'], sorted, ['totalRow']),
  ['note', 'loanB', 'standingB1', 'standingB2', 'loanC', 'loanA', 'standingA', 'totalRow']);
eq('layout in page order', layoutOrder([], [loanA, loanB, loanC], []), ['loanA', 'standingA', 'loanB', 'standingB1', 'standingB2', 'loanC']);

console.log(failed === 0 ? '\nALL PASS' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
