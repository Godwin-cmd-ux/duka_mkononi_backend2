<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\FridgeStock;
use App\Models\Product;
use App\Services\FridgeStockMath;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\QrScanner;
use App\Services\Roles;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SaleController extends BaseController
{
    public function my(Request $request)
    {
        try {
            $userId = $this->userId($request);

            $this->touchLastSeen($userId);

            $salesQuery = Sale::where('seller_id', $userId);
            $salesQuery = $this->scopeBranch($salesQuery, $request);

            // Optional server-side date range so pages like the seller
            // profile can request exactly the day they display instead of
            // every sale ever made by this seller.
            $dateFrom = trim((string) $request->query('date_from', ''));
            $dateTo = trim((string) $request->query('date_to', ''));
            if ($dateFrom !== '') {
                $salesQuery->where('sale_date', '>=', $dateFrom);
            }
            if ($dateTo !== '') {
                $salesQuery->where('sale_date', '<=', $dateTo);
            }

            $sales = $salesQuery->orderBy('created_at', 'desc')->get()->toArray();

            $hydrated = $this->attachRelations($sales);

            $this->log($userId, 'SALES_VIEW', '/api/sales/my', [
                'count' => count($hydrated),
            ], $this->ip($request), 'success');

            return $this->json($hydrated);
        } catch (\Throwable $e) {
            $this->log($this->userId($request), 'SALES_VIEW_ERROR', '/api/sales/my', ['error' => $e->getMessage()], $this->ip($request), 'failed');
            return $this->dbError($e);
        }
    }

    public function store(Request $request)
    {
        // A sale performs many sequential Supabase REST roundtrips. On
        // Windows the PHP max_execution_time counts WALL-CLOCK seconds, so
        // a slow network could kill the request mid-flight (PHP fatal →
        // non-JSON response → the app misreported "Hitilafu ya mtandao").
        // Give this request plenty of room to finish.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        try {
            $userId = $this->userId($request);
            [$writeBranchId, $branchError] = $this->requireWriteBranch($request);
            if ($branchError) {
                return $branchError;
            }
            $customer_id = $request->input('customer_id');
            $sale_date = $request->input('sale_date');
            $payment_method = $request->input('payment_method');
            $notes = $request->input('notes');
            $items = $request->input('items');

            $this->touchLastSeen($userId);

            if (!$items || !is_array($items) || count($items) === 0) {
                $this->log($userId, 'SALE_CREATE_FAILED', '/api/sales', [
                    'reason' => 'No items provided',
                ], $this->ip($request), 'failed');

                return $this->json([
                    'success' => false,
                    'error' => 'Bidhaa za kuuza zinahitajika',
                    'code' => 'NO_ITEMS',
                ], 400);
            }

            $total_amount = 0;
            $invalidItems = [];

            // The database serializes retries by this exact key. Do not use a
            // notes-prefix lookup here: "cart-1" must not match "cart-10".
            $clientSaleKey = trim((string) $request->input('clientSaleKey', ''));
            if ($clientSaleKey !== '' && (strlen($clientSaleKey) > 80 || preg_match('/[|\s]/', $clientSaleKey) === 1)) {
                return $this->json([
                    'success' => false,
                    'error' => 'Kumbukumbu ya mauzo si sahihi',
                    'code' => 'INVALID_CLIENT_SALE_KEY',
                ], 400);
            }

            foreach ($items as $item) {
                $quantity = is_numeric($item['quantity'] ?? null) ? (float) $item['quantity'] : 0.0;
                $unitPrice = is_numeric($item['unit_price'] ?? null) ? (float) $item['unit_price'] : 0.0;

                if (!($item['product_id'] ?? null) || !($item['quantity'] ?? null) || !($item['unit_price'] ?? null)) {
                    $invalidItems[] = ['item' => $item, 'reason' => 'Incomplete data'];
                }

                if (!is_finite($quantity) || $quantity <= 0 || $quantity != floor($quantity)) {
                    $invalidItems[] = ['item' => $item, 'reason' => 'Invalid quantity'];
                }

                if (!is_finite($unitPrice) || $unitPrice <= 0) {
                    $invalidItems[] = ['item' => $item, 'reason' => 'Invalid unit price'];
                }

                $total_amount += $quantity * $unitPrice;
            }

            if (count($invalidItems) > 0) {
                $this->log($userId, 'SALE_CREATE_FAILED', '/api/sales', [
                    'reason' => 'Invalid items',
                    'invalid_items' => $invalidItems,
                ], $this->ip($request), 'failed');

                return $this->json([
                    'success' => false,
                    'error' => 'Taarifa za bidhaa hazijakamilika au si sahihi',
                    'code' => 'INVALID_ITEMS',
                ], 400);
            }

            // Scanned physical items: one line may carry the exact units the
            // seller scanned. They are committed by a single database function
            // so the sale and the item statuses cannot diverge (see
            // qr_commit_sale). A cart that mixes manual and scanned quantities
            // for the same product is rejected there - quantities must equal
            // the scanned units, so nothing is ever counted twice.
            $scannedItemIds = [];
            foreach ($items as $item) {
                if (! is_array($item['item_ids'] ?? null)) {
                    continue;
                }
                foreach ($item['item_ids'] as $itemId) {
                    if (is_string($itemId) && trim($itemId) !== '') {
                        $scannedItemIds[] = trim($itemId);
                    }
                }
            }
            $scannedItemIds = array_values(array_unique($scannedItemIds));

            if ($scannedItemIds !== []) {
                if (! QrScanner::enabled($this->businessId($request))) {
                    return $this->json([
                        'success' => false,
                        'error' => 'Kipengele cha Scanner kimezimwa na msimamizi wa biashara.',
                        'code' => 'FEATURE_DISABLED',
                        'feature' => 'scanner',
                    ], 403);
                }

                return $this->storeWithScannedItems(
                    $request,
                    $items,
                    $scannedItemIds,
                    $userId,
                    $writeBranchId,
                    $customer_id,
                    $sale_date,
                    $payment_method,
                    $notes,
                    $clientSaleKey
                );
            }

            $stockIssues = [];

            // Business stock is split into Outside + inside fridges. A plain
            // sale (no explicit allocations) consumes Outside Stock only, so
            // it must not silently eat stock that is physically in a fridge.
            // Sales that DO send allocations are validated atomically by the
            // create_pos_sale RPC below.
            $insideByProduct = [];
            try {
                $insideQuery = FridgeStock::where('business_id', $this->businessId($request));
                $insideQuery = $this->scopeBranch($insideQuery, $request);
                foreach ($insideQuery->get()->toArray() as $row) {
                    $pid = (string) ($row['product_id'] ?? '');
                    if ($pid !== '') {
                        $insideByProduct[$pid] = ($insideByProduct[$pid] ?? 0.0) + (float) ($row['quantity'] ?? 0);
                    }
                }
            } catch (\Throwable $e) {
                // Fridge tables may not exist yet on an older deployment.
            }

            foreach ($items as $item) {
                $product = Product::where('id', $item['product_id'])
                    ->where('is_active', true)
                    ->select(['stock', 'name', 'seller_id', 'is_active', 'branch_id'])
                    ->first();

                if (!$product) {
                    $stockIssues[] = ['product_id' => $item['product_id'], 'reason' => 'Product not found'];
                    continue;
                }

                // A branch sale may only use inventory that belongs to the
                // selected branch. A legacy NULL row is NOT acceptable here:
                // that would let one branch sell another branch's stock.
                if ($writeBranchId !== null && (string) ($product->branch_id ?? '') !== $writeBranchId) {
                    $stockIssues[] = ['product_id' => $item['product_id'], 'reason' => 'Product belongs to another branch'];
                    continue;
                }

                if ($product->seller_id !== $userId) {
                    $sellerUser = User::where('id', $userId)->select(['business_name', 'role'])->first();

                    if ($sellerUser && $sellerUser->role === 'seller') {
                        // Shared-stock sale: the seller may sell a product owned
                        // by the business's owner. Resolve the product's actual
                        // owner and accept every owner spelling (admin,
                        // super_admin, system_admin) in the same business, so
                        // promoting the owner to a platform admin never locks
                        // their sellers out of the shared inventory.
                        $productOwner = User::where('id', $product->seller_id)
                            ->whereIn('role', Roles::BUSINESS_OWNERS)
                            ->where('status', 'approved')
                            ->where('business_name', $sellerUser->business_name)
                            ->select(['id'])
                            ->first();

                        if (!$productOwner) {
                            $stockIssues[] = [
                                'product_id' => $item['product_id'],
                                'product_name' => $product->name,
                                'reason' => 'Product access denied',
                            ];
                        }
                    } else {
                        $stockIssues[] = [
                            'product_id' => $item['product_id'],
                            'product_name' => $product->name,
                            'reason' => 'Product access denied',
                        ];
                    }
                }

                if ($product->stock < $item['quantity']) {
                    $stockIssues[] = [
                        'product_id' => $item['product_id'],
                        'product_name' => $product->name,
                        'reason' => 'Insufficient stock',
                        'available' => $product->stock,
                        'requested' => $item['quantity'],
                    ];
                    continue;
                }

                $hasAllocations = is_array($item['allocations'] ?? null) && count($item['allocations']) > 0;
                $inside = (float) ($insideByProduct[(string) $item['product_id']] ?? 0);
                $outside = (float) $product->stock - $inside;
                if (! $hasAllocations && (float) $item['quantity'] > $outside + 0.0005) {
                    $stockIssues[] = [
                        'product_id' => $item['product_id'],
                        'product_name' => $product->name,
                        'reason' => 'Insufficient outside stock; allocate the inside quantity from a fridge',
                        'available' => max(0, $outside),
                        'requested' => $item['quantity'],
                        'inside_stock' => $inside,
                    ];
                }
            }

            if (count($stockIssues) > 0) {
                $this->log($userId, 'SALE_CREATE_FAILED', '/api/sales', [
                    'reason' => 'Stock issues',
                    'stock_issues' => $stockIssues,
                ], $this->ip($request), 'failed');

                return $this->json([
                    'success' => false,
                    'error' => 'Matatizo ya kiasi cha bidhaa',
                    'stockIssues' => $stockIssues,
                    'code' => 'STOCK_ISSUES',
                ], 400);
            }

            $invoice_number = $this->generateInvoiceNumber($userId);

            $hasFridgeAllocations = false;
            foreach ($items as $item) {
                if (is_array($item['allocations'] ?? null) && count($item['allocations']) > 0) {
                    $hasFridgeAllocations = true;
                    break;
                }
            }

            if ($hasFridgeAllocations && ! \App\Services\BusinessSettings::enabled('fridge', $this->businessId($request))) {
                return $this->json([
                    'success' => false,
                    'error' => 'Kipengele cha friji kimezimwa na msimamizi wa biashara.',
                    'code' => 'FEATURE_DISABLED',
                    'feature' => 'fridge',
                ], 403);
            }

            return $this->storeAtomic(
                $request,
                $items,
                $userId,
                $writeBranchId,
                $customer_id,
                $sale_date,
                $payment_method,
                $notes,
                $clientSaleKey,
                $invoice_number,
                $hasFridgeAllocations
            );
        } catch (\Throwable $e) {
            $this->log($this->userId($request), 'SALE_CREATE_ERROR', '/api/sales', [
                'error' => $e->getMessage(),
                'stack' => $e->getTraceAsString(),
            ], $this->ip($request), 'failed');

            $userMessage = 'Hitilafu isiyotarajiwa katika kurekodi mauzo';
            $errorCode = 'UNEXPECTED_ERROR';

            if (strpos($e->getMessage(), 'violates foreign key constraint') !== false) {
                $userMessage = 'Bidhaa au mteja haipo kwenye mfumo';
                $errorCode = 'FOREIGN_KEY_VIOLATION';
            } elseif (strpos($e->getMessage(), 'invalid input syntax for type uuid') !== false) {
                $userMessage = 'Nambari ya bidhaa au mteja si sahihi';
                $errorCode = 'INVALID_UUID_SYNTAX';
            } elseif (strpos($e->getMessage(), 'connection') !== false) {
                $userMessage = 'Hitilafu ya muunganisho na database. Tafadhali jaribu tena.';
                $errorCode = 'DATABASE_CONNECTION_ERROR';
            }

            return $this->json([
                'success' => false,
                'error' => $userMessage,
                'details' => $e->getMessage(),
                'code' => $errorCode,
            ], 500);
        }
    }

    /**
     * PUT /api/sales/{id}
     *
     * Edit a sale. The sale already moved stock when it was created, so an
     * edit must move stock by the DIFFERENCE only:
     *   quantity increased -> sell the extra units (deduct the delta)
     *   quantity reduced   -> return those units to stock (credit the delta)
     * Re-applying the full quantity would double-count the original sale.
     *
     * Data integrity:
     *   - the sale total is recomputed server-side from its own lines, so the
     *     client's `total_amount` can never make the figures drift;
     *   - a sale may only be edited by the seller who recorded it;
     *   - increasing quantity past available stock is rejected before any write;
     *   - Supabase/PostgREST has no cross-table transaction, so the edit is
     *     committed by one PostgreSQL function that locks the sale, lines,
     *     products and fridge rows; any failure rolls back every write;
     *   - the customer's running totals are adjusted by the total's delta.
     */
    public function update(Request $request, $id)
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $id = trim((string) $id);

        try {
            $userId = $this->userId($request);
            [$writeBranchId, $branchError] = $this->requireWriteBranch($request);
            if ($branchError) {
                return $branchError;
            }
            $this->touchLastSeen($userId);

            $businessId = $this->businessId($request);
            if (! $businessId) {
                return $this->json([
                    'success' => false,
                    'error' => 'Biashara haijulikani; mauzo hayawezi kuhaririwa.',
                    'code' => 'BUSINESS_REQUIRED',
                ], 400);
            }

            $saleQuery = $id !== '' ? Sale::where('id', $id)->where('seller_id', $userId) : null;
            if ($saleQuery !== null && $writeBranchId !== null) {
                $saleQuery->where('branch_id', $writeBranchId);
            }
            $sale = $saleQuery !== null ? $saleQuery->first() : null;

            if (!$sale) {
                $this->log($userId, 'SALE_UPDATE_FAILED', '/api/sales/' . $id, [
                    'reason' => 'Sale not found or not owned by caller',
                ], $this->ip($request), 'failed');

                return $this->json([
                    'success' => false,
                    'error' => 'Mauzo hayakupatikana au huna ruhusa kuyahariri',
                    'code' => 'SALE_NOT_FOUND',
                ], 404);
            }

            // ---- 1. Validate the requested line changes -------------------
            $incomingItems = $request->input('sale_items');
            $incomingItems = (is_array($incomingItems) && count($incomingItems) > 0) ? $incomingItems : [];

            $changes = [];
            $invalid = [];
            foreach ($incomingItems as $raw) {
                if (!is_array($raw)) {
                    $invalid[] = ['reason' => 'Malformed sale item'];
                    continue;
                }

                $itemId = isset($raw['id']) ? trim((string) $raw['id']) : '';
                $qty = (isset($raw['quantity']) && is_numeric($raw['quantity'])) ? (float) $raw['quantity'] : 0;
                $unitPrice = (isset($raw['unit_price']) && is_numeric($raw['unit_price'])) ? (float) $raw['unit_price'] : 0;

                if ($itemId === '') {
                    $invalid[] = ['reason' => 'Missing sale item id'];
                    continue;
                }
                if (!is_finite($qty) || $qty <= 0 || $qty != floor($qty)) {
                    $invalid[] = ['id' => $itemId, 'reason' => 'Invalid quantity'];
                    continue;
                }
                if (!is_finite($unitPrice) || $unitPrice <= 0) {
                    $invalid[] = ['id' => $itemId, 'reason' => 'Invalid unit price'];
                    continue;
                }

                // The line must belong to THIS sale (and therefore to the caller).
                $existing = SaleItem::where('id', $itemId)->where('sale_id', $sale->id)->first();
                if (!$existing) {
                    $invalid[] = ['id' => $itemId, 'reason' => 'Sale item not found'];
                    continue;
                }

                $oldQty = (float) ($existing->quantity ?? 0);
                $oldUnitPrice = (float) ($existing->unit_price ?? 0);

                $changes[] = [
                    'id' => $itemId,
                    'product_id' => $existing->product_id,
                    'old_quantity' => $oldQty,
                    'old_unit_price' => $oldUnitPrice,
                    'new_quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'delta' => $qty - $oldQty,
                ];
            }

            if (count($invalid) > 0) {
                $this->log($userId, 'SALE_UPDATE_FAILED', '/api/sales/' . $sale->id, [
                    'reason' => 'Invalid items',
                    'invalid_items' => $invalid,
                ], $this->ip($request), 'failed');

                return $this->json([
                    'success' => false,
                    'error' => 'Taarifa za bidhaa hazijakamilika au si sahihi',
                    'invalidItems' => $invalid,
                    'code' => 'INVALID_ITEMS',
                ], 400);
            }

            // ---- 2. Plan the stock movement per product -------------------
            // One product may appear on more than one line of the same sale,
            // so the deltas are aggregated first (see planStockDeltas(), which
            // is pure and unit tested). Increasing a quantity sells the extra
            // units; reducing it puts those units back on the shelf.
            $productIds = [];
            foreach ($changes as $change) {
                if (!empty($change['product_id'])) {
                    $productIds[(string) $change['product_id']] = true;
                }
            }
            $productIds = array_keys($productIds);

            $stockByProduct = [];
            $productNames = [];
            if (count($productIds) > 0) {
                // One lookup for every product on the sale instead of N queries.
                $products = Product::whereIn('id', $productIds)->select(['id', 'stock', 'name'])->get()->toArray();
                foreach ($products as $product) {
                    $pid = (string) ($product['id'] ?? '');
                    if ($pid === '') {
                        continue;
                    }
                    $stockByProduct[$pid] = (float) ($product['stock'] ?? 0);
                    $productNames[$pid] = $product['name'] ?? null;
                }
            }

            // Selling more than exists must fail BEFORE anything is written.
            $plan = self::planStockDeltas($changes, $stockByProduct);
            $stockIssues = [];
            foreach ($plan['issues'] as $issue) {
                $issue['product_name'] = $productNames[(string) $issue['product_id']] ?? null;
                $stockIssues[] = $issue;
            }

            if (count($stockIssues) > 0) {
                $this->log($userId, 'SALE_UPDATE_FAILED', '/api/sales/' . $sale->id, [
                    'reason' => 'Stock issues',
                    'stock_issues' => $stockIssues,
                ], $this->ip($request), 'failed');

                return $this->json([
                    'success' => false,
                    'error' => 'Hakuna bidhaa za kutosha kwa kuongeza kiasi',
                    'stockIssues' => $stockIssues,
                    'code' => 'STOCK_ISSUES',
                ], 400);
            }

            // ---- 3. Recompute the sale total from its own lines -----------
            $existingItems = SaleItem::where('sale_id', $sale->id)->get()->toArray();
            $changesById = [];
            foreach ($changes as $change) {
                $changesById[(string) $change['id']] = $change;
            }

            $newTotal = 0.0;
            foreach ($existingItems as $line) {
                $lineId = (string) ($line['id'] ?? '');
                if (isset($changesById[$lineId])) {
                    $newTotal += $changesById[$lineId]['new_quantity'] * $changesById[$lineId]['unit_price'];
                } else {
                    $newTotal += (float) ($line['total_price'] ?? 0);
                }
            }
            $newTotal = round($newTotal, 2);

            $oldTotal = (float) ($sale->total_amount ?? 0);
            $oldNotes = (string) ($sale->notes ?? '');

            // Never drop the internal double-submit marker store() wrote into notes.
            $marker = '';
            if (strncmp($oldNotes, 'ai_dup_', 7) === 0) {
                $separator = strpos($oldNotes, ' | ');
                $marker = ($separator === false) ? $oldNotes : substr($oldNotes, 0, $separator);
            }
            $incomingNotes = trim((string) $request->input('notes', ''));
            $incomingCustomerName = trim((string) $request->input('customer_name', ''));
            if ($incomingNotes === '') {
                $newNotes = $marker;
            } elseif ($marker !== '') {
                $newNotes = $marker . ' | ' . $incomingNotes;
            } else {
                $newNotes = $incomingNotes;
            }

            // ---- 4. Commit the edit in one database transaction -----------
            $rpcItems = [];
            foreach ($changes as $change) {
                $rpcItems[] = [
                    'id' => $change['id'],
                    'quantity' => $change['new_quantity'],
                    'unit_price' => $change['unit_price'],
                ];
            }

            try {
                $result = \App\Services\Supabase::callFunction('edit_pos_sale', [
                    'p_sale_id' => $sale->id,
                    'p_seller_id' => $userId,
                    'p_business_id' => $businessId,
                    'p_branch_id' => $writeBranchId,
                    'p_items' => $rpcItems,
                    'p_notes' => $newNotes !== '' ? $newNotes : null,
                ]);
            } catch (\Throwable $e) {
                $this->log($userId, 'SALE_UPDATE_FAILED', '/api/sales/' . $sale->id, [
                    'reason' => 'Atomic sale edit failed',
                    'error' => $e->getMessage(),
                ], $this->ip($request), 'failed');

                $stockFailure = preg_match('/stock|hitoshi|kiasi|vipande|tawi/i', $e->getMessage()) === 1;

                return $this->json([
                    'success' => false,
                    'error' => $stockFailure ? $e->getMessage() : 'Imeshindikana kuhifadhi mabadiliko ya mauzo',
                    'code' => $stockFailure ? 'STOCK_ISSUES' : 'SALE_UPDATE_ERROR',
                ], $stockFailure ? 422 : 500);
            }

            $stockUpdates = is_array($result['stock_updates'] ?? null) ? $result['stock_updates'] : [];

            $updatedSale = Sale::where('id', $sale->id)->first();
            $hydrated = $updatedSale ? $this->attachRelations([$updatedSale->toArray()])[0] : null;

            // Rich details: the admin preview turns this log entry into a
            // "taarifa" (who edited which sale, from what to what).
            $itemChanges = [];
            foreach ($changes as $change) {
                $itemChanges[] = [
                    'product_id' => $change['product_id'],
                    'product_name' => $productNames[(string) $change['product_id']] ?? null,
                    'old_quantity' => $change['old_quantity'],
                    'new_quantity' => $change['new_quantity'],
                    'unit_price' => $change['unit_price'],
                ];
            }

            $this->log($userId, 'SALE_UPDATE', '/api/sales/' . $sale->id, [
                'sale_id' => $sale->id,
                'invoice_number' => $sale->invoice_number,
                'customer_name' => $incomingCustomerName,
                'old_total_amount' => $oldTotal,
                'total_amount' => $newTotal,
                'items_changed' => count($changes),
                'items' => $itemChanges,
                'stock_updates' => $stockUpdates,
            ], $this->ip($request), 'success');

            return $this->json([
                'success' => true,
                'message' => 'Mauzo yamehaririwa kikamilifu!',
                'sale' => $hydrated,
                'stock_updates' => $stockUpdates,
            ]);
        } catch (\Throwable $e) {
            $this->log($this->userId($request), 'SALE_UPDATE_ERROR', '/api/sales/' . $id, [
                'error' => $e->getMessage(),
            ], $this->ip($request), 'failed');

            return $this->dbError($e);
        }
    }

    /**
     * Pure planning step for a sale edit (no I/O - unit tested).
     *
     * Aggregates each product's stock delta across every changed line and
     * flags a plan that would break stock:
     *   - the product does not exist, or
     *   - selling the extra units would exceed the stock on hand.
     * A reduced quantity (negative delta) is always safe: it credits stock back.
     *
     * @param  array<int, array{product_id?: mixed, delta?: mixed}>  $changes
     * @param  array<string, float|int>  $stockByProduct  product id => stock on hand
     * @return array{deltas: array<string, float>, issues: array<int, array<string, mixed>>}
     */
    public static function planStockDeltas(array $changes, array $stockByProduct): array
    {
        $deltas = [];
        foreach ($changes as $change) {
            $productId = $change['product_id'] ?? null;
            if ($productId === null || $productId === '') {
                continue;
            }

            $productId = (string) $productId;
            if (!isset($deltas[$productId])) {
                $deltas[$productId] = 0.0;
            }
            $deltas[$productId] += (float) ($change['delta'] ?? 0);
        }

        $issues = [];
        foreach ($deltas as $productId => $delta) {
            if ($delta <= 0) {
                continue; // reducing a quantity only ever puts stock back
            }

            if (!array_key_exists($productId, $stockByProduct)) {
                $issues[] = ['product_id' => $productId, 'reason' => 'Product not found'];
                continue;
            }

            $available = (float) $stockByProduct[$productId];
            if ($available < $delta) {
                $issues[] = [
                    'product_id' => $productId,
                    'reason' => 'Insufficient stock',
                    'available' => $available,
                    'additional_required' => $delta,
                ];
            }
        }

        return ['deltas' => $deltas, 'issues' => $issues];
    }

    /**
     * Commit a sale that contains individually scanned physical items.
     *
     * The database function derives each product's stock allocation from where
     * the items physically are (Outside or a specific fridge), calls the
     * existing create_pos_sale() writer, and only then marks those units sold -
     * all inside one transaction. A failure (sold twice, wrong branch, reserved
     * by another cart, insufficient stock) rolls back everything, so a scan can
     * never deduct stock without a committed sale, and a sale can never leave
     * an item available.
     */
    private function storeWithScannedItems(
        Request $request,
        array $items,
        array $itemIds,
        string $userId,
        ?string $writeBranchId,
        $customer_id,
        $sale_date,
        $payment_method,
        $notes,
        string $clientSaleKey
    ) {
        $businessId = $this->businessId($request);
        if (! $businessId) {
            return $this->json([
                'success' => false,
                'error' => 'Biashara haijulikani; vipande vilivyoskaniwa haviwezi kuthibitishwa.',
                'code' => 'BUSINESS_REQUIRED',
            ], 400);
        }

        // Every product on the sale must belong to this business and branch.
        // create_pos_sale() re-checks stock and branch, but business ownership
        // is only known here.
        $issue = $this->scannedProductIssue($request, $items, $writeBranchId, $userId);
        if ($issue !== null) {
            $this->log($userId, 'SALE_CREATE_FAILED', '/api/sales', [
                'reason' => 'Scanned product access',
                'issue' => $issue,
            ], $this->ip($request), 'failed');

            return $this->json([
                'success' => false,
                'error' => 'Bidhaa iliyoskaniwa haipatikani kwenye biashara au tawi lako',
                'code' => 'PRODUCT_FORBIDDEN',
                'stockIssues' => [$issue],
            ], 403);
        }

        $saleId = Str::uuid()->toString();
        $invoice_number = $this->generateInvoiceNumber($userId);
        $clientRef = $clientSaleKey !== '' ? $clientSaleKey : ('sale-' . $saleId);

        $rpcItems = [];
        foreach ($items as $item) {
            $rpcItems[] = [
                'product_id' => $item['product_id'],
                'quantity' => (float) $item['quantity'],
                'unit_price' => (float) $item['unit_price'],
            ];
        }

        $marker = $clientSaleKey !== '' ? ('ai_dup_' . $clientSaleKey) : '';
        $rpcNotes = $marker !== ''
            ? ($marker . ($notes ? ' | ' . $notes : ''))
            : $notes;

        try {
            $result = QrScanner::commitSale(
                $saleId,
                $userId,
                $businessId,
                $writeBranchId,
                $invoice_number,
                $customer_id ?: null,
                $sale_date ?: null,
                $payment_method ?: null,
                $rpcNotes ?: null,
                $rpcItems,
                $itemIds,
                $clientRef
            );
        } catch (\Throwable $e) {
            $this->log($userId, 'SALE_CREATE_FAILED', '/api/sales', [
                'reason' => 'Scanned sale RPC failed',
                'error' => $e->getMessage(),
                'items' => $itemIds,
            ], $this->ip($request), 'failed');

            if (QrScanner::isUnavailable($e)) {
                return $this->json([
                    'success' => false,
                    'error' => 'Mfumo wa skena haujasakinishwa. Msimamizi wa mfumo aendeshe migration ya scanner.',
                    'code' => 'SCANNER_NOT_INSTALLED',
                ], 503);
            }

            return $this->json([
                'success' => false,
                'error' => $e->getMessage() ?: 'Mauzo hayakuhifadhiwa',
                'code' => QrScanner::errorCode($e->getMessage()),
            ], 422);
        }

        $saleId = (string) ($result['sale']['id'] ?? $result['sale_id'] ?? $saleId);
        $duplicate = (bool) ($result['duplicate'] ?? false);
        $saleRow = Sale::where('id', $saleId)->first();
        $hydrated = $saleRow ? $this->attachRelations([$saleRow->toArray()])[0] : ($result['sale'] ?? null);
        $stockUpdates = is_array($result['stock_updates'] ?? null) ? $result['stock_updates'] : [];

        $this->log($userId, $duplicate ? 'SALE_DUPLICATE_SUPPRESSED' : 'SALE_CREATE', '/api/sales', [
            'sale_id' => $saleId,
            'invoice_number' => $hydrated['invoice_number'] ?? $invoice_number,
            'items_count' => count($rpcItems),
            'scanned_items' => count($itemIds),
            'total_amount' => $result['total_amount'] ?? null,
            'stock_updates' => $stockUpdates,
        ], $this->ip($request), 'success');

        return $this->json([
            'success' => true,
            'duplicate' => $duplicate,
            'message' => $duplicate ? 'Mauzo haya yameshahifadhiwa tayari.' : 'Mauzo yamekamilika kikamilifu!',
            'invoice_number' => $hydrated['invoice_number'] ?? $invoice_number,
            'unit_price_included' => true,
            'scanned_items_sold' => (int) ($result['items_sold'] ?? count($itemIds)),
            'sale' => $hydrated,
            'stock_updates' => $stockUpdates,
        ], $duplicate ? 200 : 201);
    }

    /**
     * Access check for every product on a scanned sale. Returns the first
     * problem, or null when all products are sellable by this caller.
     *
     * @return array<string,mixed>|null
     */
    private function scannedProductIssue(Request $request, array $items, ?string $writeBranchId, string $userId): ?array
    {
        $sellerUser = User::where('id', $userId)->select(['business_name', 'role'])->first();

        foreach ($items as $item) {
            $product = Product::where('id', $item['product_id'])
                ->where('is_active', true)
                ->select(['id', 'name', 'seller_id', 'branch_id', 'stock'])
                ->first();

            if (! $product) {
                return ['product_id' => $item['product_id'], 'reason' => 'Product not found'];
            }
            if ($writeBranchId !== null && (string) ($product->branch_id ?? '') !== $writeBranchId) {
                return ['product_id' => $item['product_id'], 'reason' => 'Product belongs to another branch'];
            }

            if ($product->seller_id !== $userId) {
                $ownerOk = $sellerUser && $sellerUser->role === 'seller'
                    && User::where('id', $product->seller_id)
                        ->whereIn('role', Roles::BUSINESS_OWNERS)
                        ->where('status', 'approved')
                        ->where('business_name', $sellerUser->business_name)
                        ->exists();

                if (! $ownerOk) {
                    return [
                        'product_id' => $item['product_id'],
                        'product_name' => $product->name,
                        'reason' => 'Product access denied',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Commit every non-scanned sale through one database transaction.
     */
    private function storeAtomic(
        Request $request,
        array $items,
        string $userId,
        ?string $writeBranchId,
        $customer_id,
        $sale_date,
        $payment_method,
        $notes,
        string $clientSaleKey,
        string $invoice_number,
        bool $hasFridgeAllocations
    ) {
        $businessId = $this->businessId($request);
        if (! $businessId) {
            return $this->json([
                'success' => false,
                'error' => 'Biashara haijulikani; mauzo hayawezi kuthibitishwa.',
                'code' => 'BUSINESS_REQUIRED',
            ], 400);
        }

        $rpcItems = [];
        foreach ($items as $item) {
            $quantity = (float) $item['quantity'];
            $allocations = is_array($item['allocations'] ?? null) ? $item['allocations'] : [];
            $plan = FridgeStockMath::normalizeAllocations($quantity, $allocations);

            if (! $plan['valid']) {
                return $this->json([
                    'success' => false,
                    'error' => 'Mgawanyo wa vyanzo vya bidhaa si sahihi',
                    'code' => 'ALLOCATION_INVALID',
                    'errors' => $plan['errors'],
                    'product_id' => $item['product_id'],
                ], 422);
            }

            $rpcItems[] = [
                'product_id' => $item['product_id'],
                'quantity' => $quantity,
                'unit_price' => (float) $item['unit_price'],
                'allocations' => $plan['items'],
            ];
        }

        $saleId = Str::uuid()->toString();
        $rpcNotes = $notes ?: null;
        if ($clientSaleKey !== '') {
            $rpcNotes = 'ai_dup_' . $clientSaleKey . ($rpcNotes ? ' | ' . $rpcNotes : '');
        }

        try {
            $result = \App\Services\Supabase::callFunction('create_business_sale', [
                'p_sale_id' => $saleId,
                'p_seller_id' => $userId,
                'p_business_id' => $businessId,
                'p_branch_id' => $writeBranchId,
                'p_invoice_number' => $invoice_number,
                'p_customer_id' => $customer_id ?: null,
                'p_sale_date' => $sale_date ?: gmdate('Y-m-d'),
                'p_payment_method' => $payment_method ?: 'cash',
                'p_notes' => $rpcNotes,
                'p_items' => $rpcItems,
                'p_client_sale_key' => $clientSaleKey !== '' ? $clientSaleKey : null,
            ]);
        } catch (\Throwable $e) {
            $this->log($userId, 'SALE_CREATE_FAILED', '/api/sales', [
                'reason' => 'Atomic sale RPC failed',
                'error' => $e->getMessage(),
            ], $this->ip($request), 'failed');

            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'SALE_STOCK_ERROR',
            ], 422);
        }

        $saleId = (string) ($result['sale']['id'] ?? $result['sale_id'] ?? $saleId);
        $duplicate = (bool) ($result['duplicate'] ?? false);
        $saleRow = Sale::where('id', $saleId)->first();
        $hydrated = $saleRow ? $this->attachRelations([$saleRow->toArray()])[0] : ($result['sale'] ?? null);
        $stockUpdates = is_array($result['stock_updates'] ?? null) ? $result['stock_updates'] : [];

        if ($duplicate) {
            $this->log($userId, 'SALE_DUPLICATE_SUPPRESSED', '/api/sales', [
                'clientSaleKey' => $clientSaleKey,
                'sale_id' => $saleId,
            ], $this->ip($request), 'success');
        } else {
            $this->log($userId, 'SALE_CREATE', '/api/sales', [
                'sale_id' => $saleId,
                'invoice_number' => $invoice_number,
                'total_amount' => $result['total_amount'] ?? null,
                'items_count' => count($rpcItems),
                'customer_id' => $customer_id,
                'fridge_allocations' => $hasFridgeAllocations,
                'stock_updates' => $stockUpdates,
            ], $this->ip($request), 'success');
        }

        return $this->json([
            'success' => true,
            'duplicate' => $duplicate,
            'message' => $duplicate ? 'Mauzo haya yameshahifadhiwa tayari.' : 'Mauzo yamekamilika kikamilifu!',
            'invoice_number' => $hydrated['invoice_number'] ?? $invoice_number,
            'unit_price_included' => true,
            'sale' => $hydrated,
            'stock_updates' => $stockUpdates,
        ], $duplicate ? 200 : 201);
    }

    private function generateInvoiceNumber($seller_id = null)
    {
        try {
            $yearSuffix = substr((string) date('Y'), -2);

            // Only the most recent invoices matter for the next sequence
            // number. Fetching the ENTIRE history here made every sale
            // slower as the year's rows grew (and inflated request time
            // towards the PHP max_execution_time limit).
            $query = Sale::select(['invoice_number', 'created_at'])
                ->where('invoice_number', 'like', $yearSuffix . '-%')
                ->orderBy('created_at', 'desc')
                ->limit(200);

            if ($seller_id) {
                $query->where('seller_id', $seller_id);
            }

            $lastSales = $query->get()->toArray();

            if (count($lastSales) === 0) {
                return $yearSuffix . '-0001';
            }

            $maxSequence = 0;
            foreach ($lastSales as $sale) {
                if ($sale['invoice_number']) {
                    $parts = explode('-', $sale['invoice_number']);
                    if (count($parts) === 2) {
                        $sequence = (int) $parts[1];
                        if (is_numeric($parts[1]) && $sequence > $maxSequence) {
                            $maxSequence = $sequence;
                        }
                    }
                }
            }

            $newSequence = str_pad((string) ($maxSequence + 1), 4, '0', STR_PAD_LEFT);
            return $yearSuffix . '-' . $newSequence;
        } catch (\Throwable $e) {
            $yearSuffix = substr((string) date('Y'), -2);
            $timestamp = substr((string) (int) (microtime(true) * 1000), -4);
            return $yearSuffix . '-' . $timestamp;
        }
    }

    private function attachRelations(array $sales): array
    {
        $saleIds = array_column($sales, 'id');

        $items = $saleIds ? SaleItem::whereIn('sale_id', $saleIds)->get()->toArray() : [];

        $productIds = [];
        foreach ($items as $item) {
            if (!empty($item['product_id'])) {
                $productIds[] = $item['product_id'];
            }
        }
        $products = $productIds ? Product::whereIn('id', array_unique($productIds))->get()->keyBy('id')->toArray() : [];

        $custIds = [];
        foreach ($sales as $sale) {
            if (!empty($sale['customer_id'])) {
                $custIds[] = $sale['customer_id'];
            }
        }
        $customers = $custIds ? Customer::whereIn('id', array_unique($custIds))->get()->keyBy('id')->toArray() : [];

        $out = [];
        foreach ($sales as $sale) {
            $saleItems = array_values(array_filter($items, function ($item) use ($sale) {
                return (string) ($item['sale_id'] ?? '') === (string) $sale['id'];
            }));
            foreach ($saleItems as $k => $saleItem) {
                $saleItems[$k]['products'] = $products[$saleItem['product_id'] ?? null] ?? null;
            }
            $sale['sale_items'] = $saleItems;
            $sale['customers'] = $customers[$sale['customer_id'] ?? null] ?? null;
            $out[] = $sale;
        }

        return $out;
    }
}