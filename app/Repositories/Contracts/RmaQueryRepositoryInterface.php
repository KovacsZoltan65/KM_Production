<?php

namespace App\Repositories\Contracts;

use App\Models\Customer;
use App\Models\ItemInstance;
use App\Models\ProductHandoverEvidence;
use App\Models\RepairOrder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

interface RmaQueryRepositoryInterface
{
    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, covariant Model>
     */
    public function search(string $kind, array $filters): LengthAwarePaginator;

    public function customer(int $id): Customer;

    public function serial(int $id): ItemInstance;

    public function order(int $id): RepairOrder;

    public function evidence(int $id, int $serialId): ProductHandoverEvidence;
}
