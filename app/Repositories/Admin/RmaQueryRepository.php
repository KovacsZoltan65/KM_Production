<?php

namespace App\Repositories\Admin;

use App\Models\Customer;
use App\Models\Document;
use App\Models\Item;
use App\Models\ItemInstance;
use App\Models\ProductHandoverEvidence;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Repositories\Contracts\RmaQueryRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Bounded advisory reads only; no locks, claims, transactions or domain writes. */
final class RmaQueryRepository implements RmaQueryRepositoryInterface
{
    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, covariant Model>
     */
    public function search(string $kind, array $filters): LengthAwarePaginator
    {
        [$query, $fields] = match ($kind) {
            'customers' => [Customer::query()->select(['id', 'code', 'name']), ['code', 'name']],
            'items' => [Item::query()->select(['id', 'item_number', 'name']), ['item_number', 'name']],
            'serials' => [$this->serials($filters), ['serial_number']],
            'cases' => [RepairRequest::query()->select(['id', 'case_number']), ['case_number']],
            'orders' => [RepairOrder::query()->select(['id', 'work_order_number']), ['work_order_number']],
            'documents' => [$this->documents(), ['title', 'original_filename']],
            'corrections' => [ProductHandoverEvidence::query()
                ->where('item_instance_id', $filters['serial_id'])->whereDoesntHave('supersedingEvidence')
                ->select(['id', 'handover_reference', 'handed_over_at']), ['handover_reference']],
            default => throw new \InvalidArgumentException('Unsupported RMA query.'),
        };
        $search = (string) ($filters['search'] ?? '');
        if ($search === '') {
            $query->whereRaw('1 = 0');
        } else {
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function (Builder $q) use ($fields, $prefix): void {
                foreach ($fields as $field) {
                    // Field names are private allowlists, values are bound; ! is the explicit escape.
                    $q->orWhereRaw($q->getQuery()->getGrammar()->wrap($field)." LIKE ? ESCAPE '!'", [$prefix]);
                }
            });
        }

        return $query->orderBy($fields[0])->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 10), ['*'], 'page', (int) ($filters['page'] ?? 1));
    }

    /** @param array<string, mixed> $filters
     * @return Builder<ItemInstance>
     */
    private function serials(array $filters): Builder
    {
        $query = ItemInstance::query()->select(['id', 'item_id', 'serial_number'])
            ->with('item:id,item_number,name');
        if ($filters['context'] === 'case_open') {
            // Same precedence as currentEvidence(): latest unsuperseded handover, else original owner.
            $owner = DB::table('product_handover_evidences as he')->select('recipient_customer_id')
                ->whereColumn('he.item_instance_id', 'item_instances.id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('product_handover_evidences as successor')
                    ->whereColumn('successor.supersedes_evidence_id', 'he.id'))
                ->orderByDesc('handed_over_at')->orderByDesc('id')->limit(1);
            $origin = DB::table('production_orders as po')->join('customer_order_items as coi', 'coi.id', '=', 'po.customer_order_item_id')
                ->join('customer_orders as co', 'co.id', '=', 'coi.customer_order_id')
                ->whereColumn('po.id', 'item_instances.production_order_id')->select('co.customer_id')->limit(1);
            $query->whereRaw('COALESCE(('.$owner->toSql().'), ('.$origin->toSql().')) = ?',
                [...$owner->getBindings(), ...$origin->getBindings(), (int) $filters['customer_id']]);
        } elseif ($filters['context'] === 'handover_correct') {
            $query->whereHas('productHandoverEvidences', fn ($q) => $q->whereDoesntHave('supersedingEvidence'));
        }

        // Selection is advisory: origin completeness, eligibility and active claims are rechecked by mutation.
        // Handover recording intentionally does not require the recipient to be the previous owner.
        return $query;
    }

    /** @return Builder<Document> */
    private function documents(): Builder
    {
        // Current DocumentPolicy::view is global documents.view, authorized before this count/query.
        // Keep structurally verifiable versions; filesystem bytes/checksum are rechecked by mutation.
        $query = Document::query()->select(['id', 'title', 'original_filename', 'version'])
            ->where('version', '>=', 1)->whereNotNull('disk')->where('disk', '<>', '')
            ->whereNotNull('path')->where('path', '<>', '');
        if (DB::getDriverName() === 'mysql') {
            $query->whereRaw("checksum REGEXP '^[0-9a-fA-F]{64}$'");
        } else {
            $query->whereRaw("length(checksum) = 64 AND checksum NOT GLOB '*[^0-9a-fA-F]*'");
        }

        return $query;
    }

    public function customer(int $id): Customer
    {
        return Customer::query()->findOrFail($id);
    }

    public function serial(int $id): ItemInstance
    {
        return ItemInstance::query()->findOrFail($id);
    }

    public function order(int $id): RepairOrder
    {
        return RepairOrder::query()->with('repairRequestItem.repairRequest')->findOrFail($id);
    }

    public function evidence(int $id, int $serialId): ProductHandoverEvidence
    {
        return ProductHandoverEvidence::query()->where('item_instance_id', $serialId)
            ->whereDoesntHave('supersedingEvidence')->findOrFail($id);
    }
}
