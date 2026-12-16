<?php

namespace App\Services;

final class NickHandoverInventory
{
    /** Read both the capture and warehouse formats. Missing sections never mean an empty inventory. */
    public static function inspect(array $snapshot, ?array $complete = null): string
    {
        if (isset($snapshot['incomplete']) && !is_array($snapshot['incomplete'])) return 'unknown';
        $catalog = NroCatalog::templates();
        $unknown = false;
        foreach (['bag', 'equipped', 'chest'] as $section) {
            if (!is_array($snapshot[$section] ?? null) || !array_is_list($snapshot[$section])
                || in_array($section, $snapshot['incomplete'] ?? [], true)
                || ($complete !== null && !in_array($complete[$section] ?? null, [true, 1, '1'], true))) {
                $unknown = true;
                continue;
            }
            foreach ($snapshot[$section] as $item) {
                $id = filter_var($item['templateId'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $id < 0) {
                    $unknown = true;
                    continue;
                }
                // Hủy Diệt and Thiên Sứ only. Thần Linh (555–567) counts as normal gear.
                if (($id >= 650 && $id <= 662) || ($id >= 1048 && $id <= 1062)) continue;
                $type = $catalog[$id]['type'] ?? $item['itemType'] ?? $item['type'] ?? null;
                if (!is_numeric($type) || $type < 0) {
                    $unknown = true;
                    continue;
                }
                if (!isset(NroItemFilters::EQUIPMENT[(int) $type])) continue;
                if (!is_array($item['options'] ?? null) || !array_is_list($item['options']) || !empty($item['incomplete'])) {
                    $unknown = true;
                    continue;
                }
                foreach ($item['options'] as $option) {
                    $optionId = $option['optionId'] ?? $option['id'] ?? null;
                    if (!is_numeric($optionId)) {
                        $unknown = true;
                        continue;
                    }
                    if (!in_array((int) $optionId, [102, 107], true)) continue;
                    $stars = filter_var($option['param'] ?? null, FILTER_VALIDATE_INT);
                    if ($stars === false || $stars < 0 || $stars > 9) {
                        $unknown = true;
                    } elseif ($stars >= 3) {
                        return 'flagged';
                    }
                }
            }
        }
        return $unknown ? 'unknown' : 'clear';
    }
}
