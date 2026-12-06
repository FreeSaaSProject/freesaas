<?php
declare(strict_types=1);

/**
 * Directions report → .xlsx via shared BI writer ({@see BiXlsxWriter} / {@see BiXlsxExport::send}).
 */
final class DirectionsXlsx
{
    /**
     * @param array<string,mixed> $report from FinanceBalanceRepository::buildDirections
     * @param list<array<string,mixed>> $summarySorted already sorted/filtered for UI
     */
    public static function emit(array $report, array $summarySorted, int $year): void
    {
        self::ensureWriter();
        $w = new BiXlsxWriter();
        $w->addRow([t('finance.directions.title')], BiXlsxWriter::STYLE_TITLE);
        $period = $year > 0
            ? t('finance.balance.year') . ': ' . $year
            : t('finance.balance.year_all');
        $w->addRow([$period]);
        $w->addRow([]);

        $periodLabels = is_array($report['period_labels'] ?? null) ? $report['period_labels'] : [];
        $cols = array_keys($periodLabels);
        $revenue = is_array($report['revenue'] ?? null) ? $report['revenue'] : [];
        $contribution = is_array($report['contribution'] ?? null) ? $report['contribution'] : [];

        $w->addRow([t('finance.directions.section.summary')], BiXlsxWriter::STYLE_BOLD);
        $w->addRow([
            t('finance.opiu.direction_axis'),
            t('finance.opiu.revenue'),
            t('finance.opiu.direction_direct'),
            t('finance.directions.col.materials'),
            t('finance.opiu.direction_allocated'),
            t('finance.opiu.direction_contribution'),
            t('finance.directions.col.margin'),
            t('finance.directions.col.share'),
        ], BiXlsxWriter::STYLE_BOLD);

        foreach ($summarySorted as $row) {
            $rev = (float)($row['revenue'] ?? 0);
            $contrib = (float)($row['contribution'] ?? 0);
            $margin = $row['margin'] ?? (abs($rev) > 0.00001 ? ($contrib / $rev) * 100.0 : null);
            $share = $row['share'] ?? null;
            $w->addRow([
                (string)($row['name'] ?? ''),
                round($rev, 2),
                round((float)($row['direct'] ?? 0), 2),
                round((float)($row['direct_materials'] ?? 0), 2),
                round((float)($row['allocated'] ?? 0), 2),
                round($contrib, 2),
                $margin === null ? '' : round((float)$margin, 2),
                $share === null ? '' : round((float)$share, 2),
            ]);
        }

        $w->addRow([]);
        self::addMatrix(
            $w,
            t('finance.directions.section.revenue_periods'),
            $revenue,
            $cols,
            $periodLabels
        );
        $w->addRow([]);
        self::addMatrix(
            $w,
            t('finance.directions.section.contribution_periods'),
            $contribution,
            $cols,
            $periodLabels
        );

        $bin = $w->build(t('finance.menu.directions'));
        $name = 'directions-' . ($year > 0 ? (string)$year : 'all') . '-' . date('Ymd') . '.xlsx';
        BiXlsxExport::send($bin, $name);
    }

    /**
     * @param array<int|string,mixed> $matrix
     * @param list<int|string> $cols
     * @param array<int|string,string> $periodLabels
     */
    private static function addMatrix(
        BiXlsxWriter $w,
        string $title,
        array $matrix,
        array $cols,
        array $periodLabels
    ): void {
        $w->addRow([$title], BiXlsxWriter::STYLE_BOLD);
        $header = [t('finance.opiu.direction_axis')];
        foreach ($cols as $n) {
            $header[] = (string)($periodLabels[$n] ?? $n);
        }
        $header[] = t('finance.directions.break.amount');
        $w->addRow($header, BiXlsxWriter::STYLE_BOLD);

        $first = true;
        foreach ($matrix as $rowKey => $row) {
            if ($first) {
                $first = false;
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            $label = (string)($row[0] ?? $rowKey);
            $line = [$label];
            $sum = 0.0;
            foreach ($cols as $n) {
                $v = round((float)($row[$n] ?? 0), 2);
                $sum += $v;
                $line[] = $v;
            }
            $line[] = round($sum, 2);
            $w->addRow($line);
        }
    }

    private static function ensureWriter(): void
    {
        if (!class_exists('BiXlsxWriter', false)) {
            $path = base_path('modules/bi/lib/BiXlsxWriter.php');
            if (!is_file($path)) {
                throw new RuntimeException(t('finance.directions.export_xlsx_missing'));
            }
            require_once $path;
        }
        if (!class_exists('BiXlsxExport', false)) {
            $path = base_path('modules/bi/lib/BiXlsxExport.php');
            if (is_file($path)) {
                // Soft: BiSafeHtml only needed for BI report cells; send() is self-contained.
                $safe = base_path('modules/bi/lib/BiSafeHtml.php');
                if (is_file($safe) && !class_exists('BiSafeHtml', false)) {
                    require_once $safe;
                }
                require_once $path;
            }
        }
        if (!class_exists('BiXlsxExport', false)) {
            throw new RuntimeException(t('finance.directions.export_xlsx_missing'));
        }
    }
}
