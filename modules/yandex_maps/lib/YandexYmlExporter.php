<?php
declare(strict_types=1);

final class YandexYmlExporter
{
    /**
     * Collect active non-material services from catalog merged with yandex_maps overrides.
     *
     * @return array{categories: array<int, array{id:int, name:string}>, offers: array<int, array<string, mixed>>}
     */
    public static function collectData(int $branchId = 0): array
    {
        $categories = [];
        $offers = [];
        if (!Database::tableExists('base_goods')) {
            return ['categories' => [], 'offers' => []];
        }

        $catRows = Database::tableExists('base_cats')
            ? Database::fetchAll('SELECT ID, NAME FROM base_cats WHERE ENABLED = 1 ORDER BY NAME ASC')
            : [];
        $catIndex = [];
        foreach ($catRows as $c) {
            $cid = (int)$c['ID'];
            $catIndex[$cid] = (string)$c['NAME'];
        }

        $branchRow = YandexMapsRepository::getBranch($branchId);
        $bookingOverride = is_array($branchRow) ? (string)($branchRow['BOOKING_URL_OVERRIDE'] ?? '') : '';
        $serviceMap = YandexMapsRepository::serviceMap();

        $rows = Database::fetchAll(
            'SELECT ID, ID_CAT, NAME, PRICE, CONTENT
             FROM base_goods
             WHERE ENABLED = 1 AND (IS_MATERIAL = 0 OR IS_MATERIAL IS NULL)
             ORDER BY ID_CAT ASC, NAME ASC
             LIMIT 2000'
        );

        $usedCats = [];
        foreach ($rows as $r) {
            $pid = (int)$r['ID'];
            $cfg = $serviceMap[$pid] ?? null;
            if (is_array($cfg) && (int)$cfg['EXPORT_ENABLED'] === 0) {
                continue;
            }
            $price = (float)($r['PRICE'] ?? 0);
            if ($price <= 0) {
                continue;
            }
            $cid = (int)($r['ID_CAT'] ?? 0);
            if ($cid > 0 && isset($catIndex[$cid])) {
                $usedCats[$cid] = $catIndex[$cid];
            }
            $title = (is_array($cfg) && trim((string)$cfg['CUSTOM_TITLE']) !== '')
                ? trim((string)$cfg['CUSTOM_TITLE'])
                : trim((string)$r['NAME']);
            $desc = (is_array($cfg) && trim((string)$cfg['CUSTOM_DESC']) !== '')
                ? trim((string)$cfg['CUSTOM_DESC'])
                : trim(strip_tags((string)($r['CONTENT'] ?? '')));

            $offers[] = [
                'id' => $pid,
                'category_id' => $cid > 0 && isset($catIndex[$cid]) ? $cid : 0,
                'category_name' => $catIndex[$cid] ?? '',
                'name' => $title,
                'price' => $price,
                'description' => mb_substr($desc, 0, 1000),
                'url' => YandexMapsConfig::bookingUrl($branchId, $pid, $bookingOverride),
            ];
        }

        foreach ($usedCats as $cid => $cname) {
            $categories[] = ['id' => $cid, 'name' => $cname];
        }

        return ['categories' => $categories, 'offers' => $offers];
    }

    public static function buildYml(int $branchId = 0): string
    {
        $data = self::collectData($branchId);
        $currency = YandexMapsConfig::currency();
        $siteUrl = YandexMapsConfig::storefrontUrl();
        $shopName = (string)Config::get('app', 'site_name', 'FreeSaaS');
        $date = date('Y-m-d H:i');

        $xml = [];
        $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml[] = '<yml_catalog date="' . self::esc($date) . '">';
        $xml[] = '  <shop>';
        $xml[] = '    <name>' . self::esc($shopName) . '</name>';
        $xml[] = '    <company>' . self::esc($shopName) . '</company>';
        $xml[] = '    <url>' . self::esc($siteUrl) . '</url>';
        $xml[] = '    <currencies><currency id="' . self::esc($currency) . '" rate="1"/></currencies>';
        $xml[] = '    <categories>';
        foreach ($data['categories'] as $c) {
            $xml[] = '      <category id="' . (int)$c['id'] . '">' . self::esc((string)$c['name']) . '</category>';
        }
        $xml[] = '    </categories>';
        $xml[] = '    <offers>';
        foreach ($data['offers'] as $o) {
            $xml[] = '      <offer id="' . (int)$o['id'] . '" available="true">';
            $xml[] = '        <name>' . self::esc((string)$o['name']) . '</name>';
            $xml[] = '        <url>' . self::esc((string)$o['url']) . '</url>';
            $xml[] = '        <price>' . number_format((float)$o['price'], 2, '.', '') . '</price>';
            $xml[] = '        <currencyId>' . self::esc($currency) . '</currencyId>';
            if ((int)$o['category_id'] > 0) {
                $xml[] = '        <categoryId>' . (int)$o['category_id'] . '</categoryId>';
            }
            if ((string)$o['description'] !== '') {
                $xml[] = '        <description>' . self::esc((string)$o['description']) . '</description>';
            }
            $xml[] = '      </offer>';
        }
        $xml[] = '    </offers>';
        $xml[] = '  </shop>';
        $xml[] = '</yml_catalog>';

        return implode("\n", $xml) . "\n";
    }

    public static function buildCsv(int $branchId = 0): string
    {
        $data = self::collectData($branchId);
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            return '';
        }
        // UTF-8 BOM for Excel / Yandex Business import
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['ID', 'Категория', 'Название', 'Цена', 'Валюта', 'Описание', 'Ссылка'], ';');
        $currency = YandexMapsConfig::currency();
        foreach ($data['offers'] as $o) {
            fputcsv($fh, [
                (string)$o['id'],
                (string)$o['category_name'],
                (string)$o['name'],
                number_format((float)$o['price'], 2, '.', ''),
                $currency,
                (string)$o['description'],
                (string)$o['url'],
            ], ';');
        }
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
