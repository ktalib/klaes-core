/**
 * formatDateForInput() in the property transaction modal, lifted out of the blade
 * and run against the date shapes actually stored in pra / CofO_staging /
 * file_history_staging. Run with TZ=Africa/Lagos to catch a one-day UTC shift.
 */
const fs = require('fs');

const blade = fs.readFileSync('resources/views/fileindexing/partial/property_transaction_modal.blade.php', 'utf8');
const start = blade.indexOf('    function formatDateForInput(');
if (start === -1) throw new Error('formatDateForInput not found');
let depth = 0, i = blade.indexOf('{', start), begun = false;
for (; i < blade.length; i++) {
  if (blade[i] === '{') { depth++; begun = true; }
  else if (blade[i] === '}') { depth--; if (begun && depth === 0) break; }
}
const formatDateForInput = new Function(`${blade.slice(start, i + 1)}; return formatDateForInput;`)();

const cases = [
  ['2025-05-11', '2025-05-11'],
  ['2025-05-11 00:00:00.000', '2025-05-11'],
  ['Oct 23 1984 12:00AM', '1984-10-23'],
  ['Dec  1 2025 12:00AM', '2025-12-01'],
  ['16-07-1987', '1987-07-16'],
  ['02-06-1985', '1985-06-02'],
  ['20-6-1994', '1994-06-20'],
  ['12/4/1988', '1988-04-12'],
  ['8/2/1995', '1995-02-08'],
  ['16.07.1987', '1987-07-16'],
  ['1985/06/02', '1985-06-02'],
  ['16 July 1987', '1987-07-16'],
  ['0001-01-01', '0001-01-01'],
  // unreadable values come back unchanged, so a save keeps them
  ['31-02-1990', '31-02-1990'],
  ['19892-09-16', '19892-09-16'],
  ['', ''],
  [null, ''],
];

let pass = 0;
for (const [input, expected] of cases) {
  const got = formatDateForInput(input);
  const ok = got === expected;
  if (ok) pass++;
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${JSON.stringify(input)} -> ${JSON.stringify(got)}${ok ? '' : `  (expected ${JSON.stringify(expected)})`}`);
}
console.log(`\n${pass}/${cases.length} passed`);
if (pass !== cases.length) process.exit(1);

// formatTimeForInput(): registration times come as '10:00:00', '10:20 AM', '1:39PM'.
{
  const tStart = blade.indexOf('    function formatTimeForInput(');
  if (tStart === -1) throw new Error('formatTimeForInput not found');
  let d = 0, j = blade.indexOf('{', tStart), b = false;
  for (; j < blade.length; j++) {
    if (blade[j] === '{') { d++; b = true; }
    else if (blade[j] === '}') { d--; if (b && d === 0) break; }
  }
  const formatTimeForInput = new Function(`${blade.slice(tStart, j + 1)}; return formatTimeForInput;`)();
  const times = [
    ['10:00:00', '10:00'], ['09:30', '09:30'], ['10:20 AM', '10:20'], ['1:39PM', '13:39'],
    ['12:00AM', '00:00'], ['12:15 PM', '12:15'], ['9:05', '09:05'], ['10:00:00.0000000', '10:00'],
    ['25:00', '25:00'], ['', ''], [null, ''],
  ];
  let ok = 0;
  for (const [input, expected] of times) {
    const got = formatTimeForInput(input);
    const pass = got === expected;
    if (pass) ok++;
    console.log(`${pass ? 'PASS' : 'FAIL'}  time ${JSON.stringify(input)} -> ${JSON.stringify(got)}${pass ? '' : `  (expected ${JSON.stringify(expected)})`}`);
  }
  console.log(`\n${ok}/${times.length} time cases passed`);
  if (ok !== times.length) process.exit(1);
}
