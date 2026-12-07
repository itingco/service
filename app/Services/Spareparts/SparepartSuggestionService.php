<?php

declare(strict_types=1);

namespace App\Services\Spareparts;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Lightweight master-item search; never runs the ERP stock calculator. */
final class SparepartSuggestionService
{
    public const LIMIT = 20;
    public const MIN_LENGTH = 3;

    /** @return array{items: list<array{item_code: string, item_name: string, sources: list<string>}>, unavailable: bool, partial: bool} */
    public function suggest(string $query, string $database = 'all'): array
    {
        $code = SparepartCode::normalize($query);
        if (strlen($code) < self::MIN_LENGTH) {
            return ['items' => [], 'unavailable' => false, 'partial' => false];
        }

        $connections = match (strtolower($database)) {
            'ingco' => ['INGCO' => 'sqlsrv_ingco'],
            'smi' => ['SMI' => 'sqlsrv_smi'],
            default => ['INGCO' => 'sqlsrv_ingco', 'SMI' => 'sqlsrv_smi'],
        };

        // Treat user-entered LIKE metacharacters as literal characters.
        $escaped = strtr($code, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']);
        $matches = [];
        $failed = 0;
        $limit = self::LIMIT;
        // The limit is a class constant; all user input uses bound parameters.
        $sql = "WITH ItemMaster AS (
                    SELECT UPPER(LTRIM(RTRIM(I.ItemCode))) AS ItemCode,
                           LTRIM(RTRIM(I.ItemName)) AS ItemName
                    FROM dbo.IC_Items AS I
                ), Matched AS (
                    SELECT ItemCode, MIN(ItemName) AS ItemName
                    FROM ItemMaster
                    WHERE ItemCode LIKE ? ESCAPE '!'
                    GROUP BY ItemCode
                )
                SELECT TOP ({$limit}) ItemCode, ItemName
                FROM Matched
                ORDER BY CASE WHEN ItemCode = ? THEN 0
                              WHEN ItemCode LIKE ? ESCAPE '!' THEN 1 ELSE 2 END,
                         CASE WHEN ItemCode LIKE '%-SP-%' THEN 0 ELSE 1 END,
                         ItemCode";

        foreach ($connections as $source => $connection) {
            try {
                $rows = DB::connection($connection)->select($sql, ['%'.$escaped.'%', $code, $escaped.'%']);
                foreach ($rows as $row) {
                    $itemCode = SparepartCode::normalize((string) ($row->ItemCode ?? ''));
                    if (preg_match('~^[A-Z0-9._()/ -]{1,100}$~D', $itemCode) !== 1) {
                        continue;
                    }
                    $itemName = trim((string) ($row->ItemName ?? ''));
                    if (!isset($matches[$itemCode])) {
                        $matches[$itemCode] = ['item_code' => $itemCode, 'item_name' => $itemName, 'sources' => []];
                    } elseif ($matches[$itemCode]['item_name'] === '' && $itemName !== '') {
                        $matches[$itemCode]['item_name'] = $itemName;
                    }
                    if (!in_array($source, $matches[$itemCode]['sources'], true)) {
                        $matches[$itemCode]['sources'][] = $source;
                    }
                }
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        // Apply the same ranking after merging both ERP sources.
        $rank = static fn (string $itemCode): array => [
            $itemCode === $code ? 0 : (str_starts_with($itemCode, $code) ? 1 : 2),
            str_contains($itemCode, '-SP-') ? 0 : 1,
        ];
        $items = array_values($matches);
        usort($items, static function (array $a, array $b) use ($rank): int {
            return ($rank($a['item_code']) <=> $rank($b['item_code']))
                ?: strcmp($a['item_code'], $b['item_code']);
        });

        return [
            'items' => array_slice($items, 0, self::LIMIT),
            'unavailable' => $failed === count($connections),
            'partial' => $failed > 0 && $failed < count($connections),
        ];
    }
}
