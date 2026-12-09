<?php

namespace App\Http\Responses;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

final class RmaQueryData
{
    /** @param LengthAwarePaginator<int, covariant Model> $page
     * @return array<string, mixed>
     */
    public static function page(string $kind, LengthAwarePaginator $page): array
    {
        $fields = match ($kind) {
            'customers' => ['id', 'code', 'name'],
            'items' => ['id', 'item_number', 'name'],
            'serials' => ['id', 'serial_number', 'item_id'],
            'cases' => ['id', 'case_number'],
            'orders' => ['id', 'work_order_number'],
            'documents' => ['id', 'title', 'original_filename', 'version'],
            'corrections' => ['id', 'handover_reference', 'handed_over_at'],
            default => throw new \InvalidArgumentException('Unsupported RMA query.'),
        };
        $data = [];
        foreach ($page->items() as $record) {
            $row = [];
            foreach ($fields as $field) {
                $value = $record->getAttribute($field);
                $row[$field] = $value instanceof CarbonInterface ? $value->toImmutable()->utc()->format('Y-m-d\\TH:i:s.uP') : $value;
            }
            if ($kind === 'serials') {
                $item = $record->getRelation('item');
                $row['item_number'] = $item instanceof Model ? $item->getAttribute('item_number') : null;
                $row['item_name'] = $item instanceof Model ? $item->getAttribute('name') : null;
            }
            $data[] = $row;
        }

        return ['data' => ['data' => $data, 'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage()]];
    }
}
