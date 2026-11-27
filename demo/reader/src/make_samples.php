<?php
// Writes the demo's sample workbooks, stamped with Audira* properties (WorkbookStamp, ADR-054).
// Usage: php make_samples.php <outdir> <origin>
require __DIR__.'/../../../app/Support/Spreadsheets/XlsxWriter.php';
require __DIR__.'/../../../app/Support/Spreadsheets/WorkbookStamp.php';

use App\Support\Spreadsheets\WorkbookStamp;
use App\Support\Spreadsheets\XlsxWriter;

[$_, $out, $origin] = $argv;
$samples = [
    'materiality.xlsx' => ['d1', 'Materiality calculation', 'Materiality', ['Item', 'Basis', 'Amount (RM)'], [
        ['Benchmark', 'Revenue FY2026', '12,000,000.00'], ['Overall materiality', '1% of revenue', '120,000.00'],
        ['Performance materiality', '75% of overall', '90,000.00'], ['Clearly trivial', '5% of overall', '6,000.00']]],
    'receivables-lead.xlsx' => ['d2', 'Receivables lead schedule', 'Lead', ['Acct', 'Description', '2026 (RM)', '2025 (RM)', 'Ref'], [
        ['1200', 'Trade receivables - local', '1,284,560.00', '1,102,330.00', 'F2/2'], ['1210', 'Trade receivables - export', '342,118.40', '298,775.10', 'F2/3'],
        ['1250', 'Allowance for impairment', '(86,400.00)', '(71,250.00)', 'F2/4'], ['', 'Total per TB', '1,540,278.40', '1,329,855.10', '']]],
    'receivables-ageing.xlsx' => ['d3', 'Receivables ageing', 'Ageing', ['Customer', 'Current', '31-60', '61-90', '>90', 'Total'], [
        ['Kedai Sinar Sdn Bhd', '120,000.00', '35,000.00', '0.00', '0.00', '155,000.00'], ['Bina Jaya Enterprise', '80,500.00', '12,000.00', '8,000.00', '22,400.00', '122,900.00']]],
    'bank-recs.xlsx' => ['d5', 'Bank reconciliations', 'Bank', ['Bank', 'Per bank (RM)', 'Unpresented (RM)', 'Lodgements (RM)', 'Per GL (RM)'], [
        ['Maybank current', '412,330.15', '(25,100.00)', '8,500.00', '395,730.15'], ['CIMB fixed deposit', '500,000.00', '0.00', '0.00', '500,000.00']]],
    'blank.xlsx' => [null, 'Workbook', 'Sheet1', ['Notes'], [['']]],
];
$stamp = new WorkbookStamp;
foreach ($samples as $file => [$doc, $title, $sheet, $head, $rows]) {
    $path = "{$out}/{$file}";
    (new XlsxWriter)->write($path, $sheet, $head, $rows);
    if ($doc) {
        file_put_contents($path, $stamp->stamp(file_get_contents($path), [
            'AudiraHost' => $origin, 'AudiraEngagement' => 'e1', 'AudiraDocument' => $doc,
            'AudiraVersion' => $doc.'-latest', 'AudiraVersionNo' => '1', 'AudiraTitle' => $title,
        ]));
    }
    echo "wrote {$file}\n";
}
