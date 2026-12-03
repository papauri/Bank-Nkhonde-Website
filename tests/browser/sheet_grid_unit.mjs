// Unit test for the pure functions in scripts/sheet_grid.js. Plain node, no browser, no network.
// Run: node tests/browser/sheet_grid_unit.mjs   (exit 0 = all PASS, 1 = any FAIL)
import { parsePastedText, parseAmountText } from '../../scripts/sheet_grid.js';

let failed = 0;
function eq(name, got, want) {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  if (!ok) failed += 1;
  console.log((ok ? 'PASS' : 'FAIL') + ': ' + name + (ok ? '' : '\n  got:  ' + JSON.stringify(got) + '\n  want: ' + JSON.stringify(want)));
}

// ---- parsePastedText ----
eq('TSV basic', parsePastedText('a\tb\tc\n1\t2\t3'), [['a', 'b', 'c'], ['1', '2', '3']]);
eq('TSV CRLF rows', parsePastedText('a\tb\r\n1\t2\r\n3\t4'), [['a', 'b'], ['1', '2'], ['3', '4']]);
eq('TSV trailing newline ignored', parsePastedText('a\tb\n1\t2\n'), [['a', 'b'], ['1', '2']]);
eq('TSV trailing CRLF ignored', parsePastedText('a\tb\r\n1\t2\r\n'), [['a', 'b'], ['1', '2']]);
eq('TSV single cell', parsePastedText('500'), [['500']]);
eq('TSV empty text', parsePastedText(''), []);
eq('TSV empty cells kept', parsePastedText('a\t\tc\n\t2\t'), [['a', '', 'c'], ['', '2', '']]);
eq('TSV quoted cell with tab', parsePastedText('"a\tb"\tc'), [['a\tb', 'c']]);
eq('TSV quoted cell with newline', parsePastedText('"line1\nline2"\tx\n1\t2'), [['line1\nline2', 'x'], ['1', '2']]);
eq('TSV quoted cell with CRLF inside', parsePastedText('"l1\r\nl2"\tx\r\n'), [['l1\r\nl2', 'x']]);
eq('TSV doubled quotes', parsePastedText('"say ""hi"""\tb'), [['say "hi"', 'b']]);
eq('TSV quoted empty cell', parsePastedText('""\tb'), [['', 'b']]);
eq('TSV mid-cell quote is literal', parsePastedText('5" pipe\tb'), [['5" pipe', 'b']]);
eq('TSV quoted cell last, trailing newline', parsePastedText('a\t"b\tc"\n'), [['a', 'b\tc']]);

// ---- parseAmountText ----
const okCase = (input, value) => eq('amount ' + JSON.stringify(input) + ' -> ' + value, parseAmountText(input), { ok: true, value });
const badCase = (input) => {
  const r = parseAmountText(input);
  const good = r.ok === false && typeof r.error === 'string' && r.error.length > 0 && !('value' in r);
  if (!good) failed += 1;
  console.log((good ? 'PASS' : 'FAIL') + ': amount ' + JSON.stringify(input) + ' -> error' + (good ? ' (' + r.error + ')' : ' got ' + JSON.stringify(r)));
};
okCase('1,000.00', '1000.00');
okCase('5', '5.00');
okCase('1000', '1000.00');
okCase('12.5', '12.50');
okCase('0', '0.00');
okCase('0.05', '0.05');
okCase('  250.00  ', '250.00');
okCase('1,234,567.8', '1234567.80');
okCase('007', '7.00');
okCase('99999999999999999999.99', '99999999999999999999.99');   // no float rounding: stays a string
badCase('-5');
badCase('1.234');
badCase('abc');
badCase('');
badCase('   ');
badCase('1,00');
badCase('1.2.3');
badCase('5.');
badCase('.5');
badCase('+5');
badCase('1e3');
badCase('MWK 5');
badCase(null);
badCase(undefined);
badCase(5);

console.log(failed === 0 ? '\nALL PASS' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
