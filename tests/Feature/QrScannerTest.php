<?php

namespace Tests\Feature;

use App\Services\BranchContext;
use App\Services\JwtToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Scanner behaviour is asserted end-to-end through the HTTP API, against a
 * stateful fake of PostgREST + the QR database functions. The fake enforces the
 * same rules as the SQL (unique token, one location, reserved/sold states,
 * quantity == scanned units, business/branch scope), so a controller that
 * forgets a check fails here.
 *
 * The real enforcement lives in
 * supabase/migrations/20261115000001_create_product_items_and_scanner.sql.
 */
class QrScannerTest extends TestCase
{
    use RefreshDatabase;

    private const BUSINESS = 'b-1';
    private const BRANCH = 'branch-1';
    private const ADMIN = 'admin-1';
    private const SELLER = 'seller-1';
    private const CLIENT_REF = 'cart-ref-1';

    /** @var list<array<string,mixed>> */
    private array $users = [];
    /** @var list<array<string,mixed>> */
    private array $products = [];
    /** @var list<array<string,mixed>> */
    private array $items = [];
    /** @var list<array<string,mixed>> */
    private array $sessions = [];
    /** @var list<array<string,mixed>> */
    private array $reservations = [];
    /** @var list<array<string,mixed>> */
    private array $fridges = [];
    /** @var list<array<string,mixed>> */
    private array $fridgeStock = [];
    /** @var list<array<string,mixed>> */
    private array $sales = [];
    /** @var list<array<string,mixed>> */
    private array $saleItems = [];
    /** @var list<array<string,mixed>> */
    private array $rpcCalls = [];
    /** @var list<array<string,mixed>> */
    private array $allocations = [];
    /** @var list<array<string,mixed>> */
    private array $restWrites = [];
    /** @var array<string,int> */
    private array $rpcFailures = [];
    /** @var list<array{fn:string,message:string}> */
    private array $rpcErrors = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'supabase.url' => 'http://supabase.test',
            'supabase.service_role_key' => 'service-role-key',
            'jwt.secret' => 'test-secret',
        ]);

        Cache::flush();
    }

    /* ------------------------------------------------------------------ */
    /* Fake Supabase                                                       */
    /* ------------------------------------------------------------------ */

    private function fakeSupabase(bool $scannerEnabled = true): void
    {
        $this->users = [
            [
                'id' => self::ADMIN,
                'email' => 'admin@shop.test',
                'role' => 'admin',
                'full_name' => 'Admin',
                'business_name' => 'Shop',
                'business_id' => self::BUSINESS,
                'branch_id' => null,
                'status' => 'approved',
                'language' => 'sw',
            ],
            [
                'id' => self::SELLER,
                'email' => 'seller@shop.test',
                'role' => 'seller',
                'full_name' => 'Seller',
                'business_name' => 'Shop',
                'business_id' => self::BUSINESS,
                'branch_id' => self::BRANCH,
                'status' => 'approved',
                'language' => 'sw',
            ],
            [
                'id' => 'foreign-admin',
                'email' => 'foreign@elsewhere.test',
                'role' => 'admin',
                'full_name' => 'Foreign',
                'business_name' => 'Elsewhere',
                'business_id' => 'b-other',
                'branch_id' => null,
                'status' => 'approved',
                'language' => 'sw',
            ],
        ];

        $this->products = [
            [
                'id' => 'p-1',
                'seller_id' => self::ADMIN,
                'business_id' => self::BUSINESS,
                'name' => 'Coca-Cola',
                'category' => 'Drinks',
                'price' => 1000,
                'expected_selling_price' => 1500,
                'stock' => 10,
                'branch_id' => self::BRANCH,
                'is_active' => true,
            ],
            [
                'id' => 'p-2',
                'seller_id' => self::SELLER,
                'business_id' => self::BUSINESS,
                'name' => 'Water',
                'category' => 'Drinks',
                'price' => 2000,
                'expected_selling_price' => 2500,
                'stock' => 5,
                'branch_id' => self::BRANCH,
                'is_active' => true,
            ],
            [
                'id' => 'p-branch2',
                'seller_id' => self::ADMIN,
                'business_id' => self::BUSINESS,
                'name' => 'Branch Only',
                'category' => 'Drinks',
                'price' => 500,
                'expected_selling_price' => 700,
                'stock' => 3,
                'branch_id' => 'branch-2',
                'is_active' => true,
            ],
            [
                'id' => 'p-foreign',
                'seller_id' => 'foreign-admin',
                'business_id' => 'b-other',
                'name' => 'Foreign',
                'category' => 'Drinks',
                'price' => 100,
                'expected_selling_price' => 200,
                'stock' => 9,
                'branch_id' => self::BRANCH,
                'is_active' => true,
            ],
            [
                'id' => 'p-untracked',
                'seller_id' => self::ADMIN,
                'business_id' => self::BUSINESS,
                'name' => 'Untracked',
                'category' => 'Drinks',
                'price' => 100,
                'expected_selling_price' => 200,
                'stock' => 0,
                'branch_id' => self::BRANCH,
                'is_active' => true,
            ],
        ];

        $this->items = [
            $this->item('11111111-1111-4111-8111-111111111111', 'A001', 'p-1'),
            $this->item('22222222-2222-4222-8222-222222222222', 'A002', 'p-1'),
            $this->item('33333333-3333-4333-8333-333333333333', 'A003', 'p-1'),
            $this->item('44444444-4444-4444-8444-444444444444', 'B001', 'p-2'),
            $this->item('55555555-5555-4555-8555-555555555555', 'SOLD01', 'p-1', ['status' => 'sold', 'sale_id' => 'sale-old', 'sold_at' => '2026-01-01T00:00:00Z']),
            $this->item('66666666-6666-4666-8666-666666666666', 'FR001', 'p-1', ['location' => 'fridge', 'fridge_id' => 'fridge-1']),
            $this->item('77777777-7777-4777-8777-777777777777', 'OTHER01', 'p-1', ['business_id' => 'b-other']),
            $this->item('88888888-8888-4888-8888-888888888888', 'BR2-01', 'p-branch2', ['branch_id' => 'branch-2']),
        ];

        $this->sessions = [];
        $this->reservations = [];

        $this->fridges = [
            ['id' => 'fridge-1', 'business_id' => self::BUSINESS, 'branch_id' => self::BRANCH, 'name' => 'Main Fridge', 'status' => 'active'],
            ['id' => 'fridge-2', 'business_id' => self::BUSINESS, 'branch_id' => self::BRANCH, 'name' => 'Back Fridge', 'status' => 'active'],
        ];

        $this->fridgeStock = [
            ['id' => 'fs-1', 'fridge_id' => 'fridge-1', 'product_id' => 'p-1', 'business_id' => self::BUSINESS, 'branch_id' => self::BRANCH, 'quantity' => 1, 'min_stock' => 0],
        ];

        $this->sales = [];
        $this->saleItems = [];
        $this->allocations = [];
        $this->rpcCalls = [];
        $this->restWrites = [];
        $this->rpcFailures = [];
        $this->rpcErrors = [];

        $settings = [[
            'business_id' => self::BUSINESS,
            'fridge_enabled' => true,
            'scanner_enabled' => $scannerEnabled,
            'services_enabled' => true,
            'notify_low_stock' => true,
            'notify_fridge_stock' => true,
        ]];

        $businesses = [[
            'id' => self::BUSINESS,
            'business_name' => 'Shop',
            'legacy_name_key' => 'shop',
            'business_structure' => 'branch',
        ]];

        $branches = [
            ['id' => self::BRANCH, 'business_id' => self::BUSINESS, 'branch_name' => 'Main', 'location' => 'Dar', 'status' => 'active'],
            ['id' => 'branch-2', 'business_id' => self::BUSINESS, 'branch_name' => 'Second', 'location' => 'Mwanza', 'status' => 'active'],
        ];

        Http::fake(function (Request $request) use ($settings, $businesses, $branches) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $method = strtoupper($request->method());

            if (preg_match('#/rpc/([a-z_]+)$#', $path, $m)) {
                $body = json_decode((string) $request->body(), true) ?? [];
                $this->rpcCalls[] = ['fn' => $m[1], 'params' => $body];
                [$payload, $status] = $this->handleRpc($m[1], $body);
                if ($status >= 400) {
                    $this->rpcErrors[] = [
                        'fn' => $m[1],
                        'message' => $payload['message'] ?? $payload[0]['message'] ?? (string) $payload,
                    ];
                }

                return Http::response($payload, $status);
            }

            $table = basename($path);

            $rows = match ($table) {
                'users' => $this->filter($this->users, $query),
                'businesses' => $this->filter($businesses, $query),
                'branches' => $this->filter($branches, $query),
                'business_settings' => $this->filter($settings, $query),
                'products' => $this->filter($this->products, $query),
                'product_items' => $this->filter($this->items, $query),
                'scanner_receiving_sessions' => $this->filter($this->sessions, $query),
                'product_item_reservations' => $this->filter($this->reservations, $query),
                'fridges' => $this->filter($this->fridges, $query),
                'fridge_stock' => $this->filter($this->fridgeStock, $query),
                'sales' => $this->filter($this->sales, $query),
                'sale_items' => $this->filter($this->saleItems, $query),
                'sale_item_fridge_allocations' => $this->filter($this->allocations, $query),
                'customers' => [],
                'business_blocks' => [],
                default => [],
            };

            if ($method === 'POST') {
                $this->restWrites[] = ['method' => $method, 'table' => $table];
                $body = json_decode((string) $request->body(), true) ?? [];

                if ($table === 'products') {
                    $this->products[] = $body;

                    return Http::response([$body], 201);
                }
                if ($table === 'sales') {
                    $this->sales[] = $body;

                    return Http::response([$body], 201);
                }
                if ($table === 'sale_items') {
                    foreach (is_array($body) && array_is_list($body) ? $body : [$body] as $row) {
                        $this->saleItems[] = $row;
                    }

                    return Http::response([], 201);
                }

                return Http::response([$body], 201);
            }

            if ($method === 'PATCH') {
                $this->restWrites[] = ['method' => $method, 'table' => $table];
                $body = json_decode((string) $request->body(), true) ?? [];
                foreach ($rows as $matched) {
                    foreach ($this->products as $i => $product) {
                        if ($table === 'products' && (string) $product['id'] === (string) $matched['id']) {
                            $this->products[$i] = array_merge($this->products[$i], $body);
                        }
                    }
                    foreach ($this->users as $i => $user) {
                        if ($table === 'users' && (string) $user['id'] === (string) $matched['id']) {
                            $this->users[$i] = array_merge($this->users[$i], $body);
                        }
                    }
                }

                return Http::response([], 204);
            }

            if (isset($query['select']) && is_string($query['select']) && $query['select'] !== '*') {
                $columns = array_filter(array_map('trim', explode(',', $query['select'])));
                if ($columns !== []) {
                    $rows = array_map(fn ($row) => array_intersect_key($row, array_flip($columns)), $rows);
                }
            }

            return Http::response(array_values($rows), 200);
        });
    }

    /** @return array<string,mixed> */
    private function item(string $id, string $token, string $productId, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'business_id' => $overrides['business_id'] ?? self::BUSINESS,
            'branch_id' => self::BRANCH,
            'product_id' => $productId,
            'qr_token' => $token,
            'status' => 'in_stock',
            'location' => 'outside',
            'fridge_id' => null,
            'receiving_session_id' => null,
            'receipt_reference' => null,
            'sale_id' => null,
            'received_at' => '2026-01-01T00:00:00Z',
            'sold_at' => null,
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
        ], $overrides);
    }

    /** @param list<array<string,mixed>> $rows */
    private function filter(array $rows, array $query): array
    {
        foreach ($query as $column => $raw) {
            if (! is_string($raw) || in_array($column, ['select', 'order', 'limit', 'offset', 'or'], true)) {
                continue;
            }
            $raw = urldecode($raw);

            $rows = array_values(array_filter($rows, function ($row) use ($column, $raw) {
                $value = $row[$column] ?? null;

                if (str_starts_with($raw, 'eq.')) {
                    $expected = substr($raw, 3);
                    if (is_bool($value)) {
                        return $value === in_array($expected, ['true', '1'], true);
                    }

                    return (string) $value === $expected;
                }
                if (str_starts_with($raw, 'is.null')) {
                    return $value === null;
                }
                if (str_starts_with($raw, 'not.is.null')) {
                    return $value !== null;
                }
                // The client turns '%' into '*' (PostgREST's wildcard), so both
                // spellings mean "contains".
                if (str_starts_with($raw, 'like.')) {
                    return stripos((string) $value, str_replace(['%', '*'], '', substr($raw, 5))) !== false;
                }
                if (str_starts_with($raw, 'ilike.')) {
                    $needle = str_replace(['%', '*'], '', substr($raw, 6));

                    return $needle === '' || stripos((string) $value, $needle) !== false;
                }
                if (str_starts_with($raw, 'in.(')) {
                    $list = array_map(
                        fn ($entry) => trim($entry, " \t\n\r\0\x0B\""),
                        explode(',', trim(substr($raw, 3), '()'))
                    );

                    return in_array((string) $value, $list, true);
                }

                return (string) $value === $raw;
            }));
        }

        return $rows;
    }

    /* ------------------------------------------------------------------ */
    /* Fake database functions (same rules as the SQL migration)           */
    /* ------------------------------------------------------------------ */

    /** @return array{0:array<string,mixed>|list<array<string,mixed>>,1:int} */
    private function handleRpc(string $fn, array $p): array
    {
        if (($this->rpcFailures[$fn] ?? 0) > 0) {
            $this->rpcFailures[$fn]--;

            return $this->rpcError('Stock update failed; transaction rolled back.');
        }

        return match ($fn) {
            'qr_open_receiving_session' => $this->rpcOpenSession($p),
            'qr_receive_item' => $this->rpcReceiveItem($p),
            'qr_complete_receiving' => $this->rpcCompleteReceiving($p),
            'qr_cancel_receiving' => $this->rpcCancelReceiving($p),
            'qr_reserve_item' => $this->rpcReserveItem($p),
            'qr_release_sale_items' => $this->rpcReleaseItems($p),
            'qr_commit_sale' => $this->rpcCommitSale($p),
            'qr_commit_business_sale' => $this->rpcCommitBusinessSale($p),
            'qr_move_item_to_fridge' => $this->rpcMoveToFridge($p),
            'qr_move_item_out_of_fridge' => $this->rpcMoveOutOfFridge($p),
            'qr_item_stock_summary' => $this->rpcSummary($p),
            'receive_product_stock' => $this->rpcReceiveStock($p),
            'create_business_sale' => $this->rpcCreateBusinessSale($p),
            'edit_pos_sale' => $this->rpcEditSale($p),
            default => [['message' => 'Could not find the function public.' . $fn], 404],
        };
    }

    /** @return array{0:array<string,mixed>,1:int} */
    private function rpcError(string $message, int $status = 422): array
    {
        return [['message' => $message, 'code' => 'P0001'], $status];
    }

    private function userRow(string $id): ?array
    {
        foreach ($this->users as $user) {
            if ((string) $user['id'] === $id) {
                return $user;
            }
        }

        return null;
    }

    private function itemIndex(string $id): ?int
    {
        foreach ($this->items as $i => $item) {
            if ((string) $item['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    private function itemByToken(string $token): ?int
    {
        foreach ($this->items as $i => $item) {
            if (mb_strtolower((string) $item['qr_token']) === mb_strtolower(trim($token))) {
                return $i;
            }
        }

        return null;
    }

    private function productIndex(string $id): ?int
    {
        foreach ($this->products as $i => $product) {
            if ((string) $product['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    private function fridgeStockIndex(string $fridgeId, string $productId): ?int
    {
        foreach ($this->fridgeStock as $i => $row) {
            if ((string) $row['fridge_id'] === $fridgeId && (string) $row['product_id'] === $productId) {
                return $i;
            }
        }

        return null;
    }

    private function reservationFor(string $itemId): ?array
    {
        foreach ($this->reservations as $row) {
            if ((string) $row['product_item_id'] === $itemId && $row['released_at'] === null) {
                return $row;
            }
        }

        return null;
    }

    private function assertWritable(string $userId, string $businessId): ?array
    {
        $user = $this->userRow($userId);
        if (! $user || $user['status'] !== 'approved' || (string) $user['business_id'] !== $businessId) {
            return $this->rpcError('Huna ruhusa ya kufanya operesheni hii.', 42501);
        }

        return null;
    }

    private function rpcOpenSession(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');
        $productId = (string) ($p['p_product_id'] ?? '');
        $branchId = $p['p_branch_id'] ?? null;

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }

        $user = $this->userRow($userId);
        if (! in_array($user['role'], ['admin', 'super_admin', 'system_admin'], true)) {
            return $this->rpcError('Huna ruhusa ya kupokea stock.', 42501);
        }

        $index = $this->productIndex($productId);
        if ($index === null) {
            return $this->rpcError('Bidhaa haipatikani.', 404);
        }
        if ($branchId !== null && (string) ($this->products[$index]['branch_id'] ?? '') !== (string) $branchId) {
            return $this->rpcError('Bidhaa ni ya tawi lingine.', 422);
        }

        foreach ($this->sessions as $session) {
            if ((string) $session['product_id'] === $productId
                && (string) $session['business_id'] === $businessId
                && (string) ($session['branch_id'] ?? '') === (string) ($branchId ?? '')
                && (string) $session['created_by'] === $userId
                && $session['status'] === 'open') {
                return [['success' => true, 'session' => $session, 'resumed' => true], 200];
            }
        }

        $session = [
            'id' => Str::uuid()->toString(),
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'product_id' => $productId,
            'status' => 'open',
            'scanned_count' => 0,
            'created_by' => $userId,
            'created_at' => now()->toISOString(),
            'updated_at' => now()->toISOString(),
        ];
        $this->sessions[] = $session;

        return [['success' => true, 'session' => $session, 'resumed' => false], 200];
    }

    private function sessionIndex(string $id): ?int
    {
        foreach ($this->sessions as $i => $session) {
            if ((string) $session['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    private function rpcReceiveItem(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');
        $sessionId = (string) ($p['p_session_id'] ?? '');
        $token = trim((string) ($p['p_qr_token'] ?? ''));

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }
        if ($token === '') {
            return $this->rpcError('QR code si sahihi.', 422);
        }

        $sIndex = $this->sessionIndex($sessionId);
        if ($sIndex === null) {
            return $this->rpcError('Kipindi hakipatikani.', 404);
        }
        $session = $this->sessions[$sIndex];
        if ((string) $session['business_id'] !== $businessId) {
            return $this->rpcError('Kipindi ni cha biashara nyingine.', 403);
        }
        if ((string) ($session['branch_id'] ?? '') !== (string) ($p['p_branch_id'] ?? '')) {
            return $this->rpcError('Kipindi ni cha tawi lingine.', 403);
        }
        if ($session['status'] !== 'open') {
            return $this->rpcError('Kipindi hiki kimeshakamilika au kimeghairiwa.', 409);
        }
        if ((string) $session['product_id'] !== (string) ($p['p_product_id'] ?? '')) {
            return $this->rpcError('Kipande hiki ni cha bidhaa tofauti.', 422);
        }

        if ($this->itemByToken($token) !== null) {
            return $this->rpcError('QR hii tayari imesajiliwa kwenye mfumo.', 409);
        }

        $item = $this->item(Str::uuid()->toString(), $token, (string) $session['product_id'], [
            'status' => 'pending',
            'receiving_session_id' => $sessionId,
            'received_at' => null,
        ]);
        $this->items[] = $item;

        $this->sessions[$sIndex]['scanned_count'] = count($this->pendingOf($sessionId));

        return [[
            'success' => true,
            'item' => $item,
            'scanned_count' => $this->sessions[$sIndex]['scanned_count'],
        ], 200];
    }

    /** @return list<array<string,mixed>> */
    private function pendingOf(string $sessionId): array
    {
        return array_values(array_filter($this->items, fn ($item) => (string) ($item['receiving_session_id'] ?? '') === $sessionId && $item['status'] === 'pending'));
    }

    private function rpcCompleteReceiving(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');
        $sessionId = (string) ($p['p_session_id'] ?? '');

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }

        $sIndex = $this->sessionIndex($sessionId);
        if ($sIndex === null) {
            return $this->rpcError('Kipindi hakipatikani.', 404);
        }
        $session = $this->sessions[$sIndex];
        if ($session['status'] !== 'open') {
            return $this->rpcError('Kipindi hiki kimeshakamilika.', 409);
        }

        $pending = $this->pendingOf($sessionId);
        if ($pending === []) {
            return $this->rpcError('Hakuna kipande kilichoskaniwa kwenye kipindi hiki.', 422);
        }

        $pIndex = $this->productIndex((string) $session['product_id']);
        if ($pIndex === null) {
            return $this->rpcError('Bidhaa haipatikani.', 404);
        }

        $quantity = count($pending);
        $before = (int) $this->products[$pIndex]['stock'];
        $after = $before + $quantity;
        $this->products[$pIndex]['stock'] = $after;

        foreach ($this->items as $i => $item) {
            if ((string) ($item['receiving_session_id'] ?? '') === $sessionId && $item['status'] === 'pending') {
                $this->items[$i]['status'] = 'in_stock';
                $this->items[$i]['location'] = 'outside';
                $this->items[$i]['received_at'] = now()->toISOString();
            }
        }

        $this->sessions[$sIndex]['status'] = 'completed';

        return [[
            'success' => true,
            'session_id' => $sessionId,
            'product_id' => $session['product_id'],
            'quantity' => $quantity,
            'stock_before' => $before,
            'stock_after' => $after,
            'receiving_reference' => 'RCV-TEST-' . $sessionId,
        ], 200];
    }

    private function rpcCancelReceiving(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }

        $sIndex = $this->sessionIndex((string) ($p['p_session_id'] ?? ''));
        if ($sIndex === null) {
            return $this->rpcError('Kipindi hakipatikani.', 404);
        }
        if ($this->sessions[$sIndex]['status'] === 'completed') {
            return $this->rpcError('Kipindi hiki kimeshakamilika; stock haiwezi kughairiwa.', 409);
        }

        $sessionId = (string) $this->sessions[$sIndex]['id'];
        $removed = 0;
        foreach ($this->items as $i => $item) {
            if ((string) ($item['receiving_session_id'] ?? '') === $sessionId && $item['status'] === 'pending') {
                unset($this->items[$i]);
                $removed++;
            }
        }
        $this->items = array_values($this->items);

        $this->sessions[$sIndex]['status'] = 'cancelled';

        return [['success' => true, 'removed' => $removed], 200];
    }

    private function rpcReserveItem(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');
        $productId = (string) ($p['p_product_id'] ?? '');
        $branchId = $p['p_branch_id'] ?? null;
        $clientRef = (string) ($p['p_client_ref'] ?? '');
        $token = trim((string) ($p['p_qr_token'] ?? ''));

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }
        if ($clientRef === '') {
            return $this->rpcError('Kumbukumbu ya mauzo inahitajika.', 422);
        }

        $index = $this->itemByToken($token);
        if ($index === null) {
            return $this->rpcError('QR hii haijasajiliwa kwenye mfumo.', 404);
        }
        $item = $this->items[$index];

        if ((string) $item['business_id'] !== $businessId) {
            return $this->rpcError('Kipande ni cha biashara nyingine.', 403);
        }
        if ((string) $item['product_id'] !== $productId) {
            $name = $this->products[$this->productIndex((string) $item['product_id']) ?? 0]['name'] ?? '';

            return $this->rpcError('Kipande hiki ni cha bidhaa tofauti (' . $name . ').', 422);
        }
        if ($branchId !== null && (string) ($item['branch_id'] ?? '') !== (string) $branchId) {
            return $this->rpcError('Kipande hiki ni cha tawi lingine.', 403);
        }

        switch ($item['status']) {
            case 'sold':
                return $this->rpcError('Kipande hiki kimeshauzwa.', 422);
            case 'pending':
                return $this->rpcError('Kipande hiki hakijakamilika kupokelewa.', 422);
            case 'void':
                return $this->rpcError('Kipande hiki kimeondolewa kwenye mfumo.', 422);
            case 'reserved':
                $reservation = $this->reservationFor((string) $item['id']);
                if ($reservation && (string) $reservation['client_ref'] === $clientRef) {
                    return $this->rpcError('Kipande hiki tayari kiko kwenye mauzo haya.', 409);
                }

                return $this->rpcError('Kipande hiki kimehifadhiwa kwenye mauzo mengine.', 409);
        }

        $this->reservations[] = [
            'id' => Str::uuid()->toString(),
            'product_item_id' => (string) $item['id'],
            'business_id' => $businessId,
            'client_ref' => $clientRef,
            'expires_at' => now()->addMinutes(30)->toISOString(),
            'released_at' => null,
        ];
        $this->items[$index]['status'] = 'reserved';

        return [[
            'success' => true,
            'item_id' => (string) $item['id'],
            'location' => $item['location'],
            'fridge_id' => $item['fridge_id'],
            'expires_at' => now()->addMinutes(30)->toISOString(),
        ], 200];
    }

    private function rpcReleaseItems(array $p): array
    {
        $released = 0;
        foreach ((array) ($p['p_item_ids'] ?? []) as $itemId) {
            $index = $this->itemIndex((string) $itemId);
            if ($index === null) {
                continue;
            }
            if (($this->items[$index]['status'] ?? '') !== 'reserved') {
                continue;
            }
            foreach ($this->reservations as $r => $row) {
                if ((string) $row['product_item_id'] === (string) $itemId && $row['released_at'] === null) {
                    $this->reservations[$r]['released_at'] = now()->toISOString();
                    $released++;
                }
            }
            $this->items[$index]['status'] = 'in_stock';
        }

        return [['success' => true, 'released' => $released], 200];
    }

    private function rpcCreateBusinessSale(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $sellerId = (string) ($p['p_seller_id'] ?? '');
        $branchId = $p['p_branch_id'] ?? null;
        $clientKey = trim((string) ($p['p_client_sale_key'] ?? ''));
        if ($clientKey !== '' && (strlen($clientKey) > 80 || preg_match('/[|\s]/', $clientKey))) {
            return $this->rpcError('Client sale key contains invalid characters.');
        }
        $notes = (string) ($p['p_notes'] ?? '');
        $marker = preg_match('/^ai_dup_([^|\s]+)/', $notes, $matches) === 1 ? $matches[1] : null;
        if ($clientKey === '' && $marker !== null) {
            $clientKey = $marker;
        }
        if ($clientKey !== '' && $marker !== null && $marker !== $clientKey) {
            return $this->rpcError('Client sale key does not match the sale notes marker.');
        }
        if ($clientKey !== '' && $marker === null) {
            $p['p_notes'] = 'ai_dup_' . $clientKey . ($notes !== '' ? ' | ' . $notes : '');
        }

        if ($deny = $this->assertWritable($sellerId, $businessId)) {
            return $deny;
        }

        if ($clientKey !== '') {
            foreach ($this->sales as $sale) {
                if ((string) $sale['seller_id'] === $sellerId
                    && (string) ($sale['client_sale_key'] ?? '') === $clientKey) {
                    return [[
                        'success' => true,
                        'duplicate' => true,
                        'sale' => $sale,
                        'sale_id' => $sale['id'],
                        'invoice_number' => $sale['invoice_number'],
                        'total_amount' => $sale['total_amount'],
                        'stock_updates' => $this->stockUpdatesForSale($sale['id']),
                    ], 200];
                }
            }
        }

        $lines = array_values((array) ($p['p_items'] ?? []));
        if ($lines === []) {
            return $this->rpcError('Bidhaa za kuuza zinahitajika');
        }

        $totals = [];
        $outsideNeeds = [];
        $normalized = [];
        foreach ($lines as $line) {
            $productId = (string) ($line['product_id'] ?? '');
            $quantity = (float) ($line['quantity'] ?? 0);
            $unitPrice = (float) ($line['unit_price'] ?? 0);
            $index = $this->productIndex($productId);
            if ($index === null) {
                return $this->rpcError('Bidhaa haipatikani.', 404);
            }
            $product = $this->products[$index];
            if ((string) ($product['business_id'] ?? '') !== $businessId) {
                return $this->rpcError('Bidhaa ni ya biashara nyingine.', 403);
            }
            if (($product['is_active'] ?? true) === false) {
                return $this->rpcError('Bidhaa haipatikani.');
            }
            if ($branchId !== null && (string) ($product['branch_id'] ?? '') !== (string) $branchId) {
                return $this->rpcError('Bidhaa ni ya tawi lingine.');
            }
            if ($quantity <= 0 || $quantity != floor($quantity) || !is_finite($unitPrice) || $unitPrice <= 0) {
                return $this->rpcError('Kiasi au bei si sahihi.');
            }

            $allocations = array_key_exists('allocations', $line)
                ? (array) $line['allocations']
                : [['fridge_id' => null, 'quantity' => $quantity]];
            $allocated = 0.0;
            $outside = 0.0;
            $seen = [];
            foreach ($allocations as $allocation) {
                $fridgeId = $allocation['fridge_id'] ?? null;
                $fridgeId = $fridgeId === '' ? null : $fridgeId;
                $allocatedQty = (float) ($allocation['quantity'] ?? 0);
                if ($allocatedQty <= 0 || $allocatedQty != floor($allocatedQty) || !is_finite($allocatedQty)) {
                    return $this->rpcError('Kiasi cha mgawanyo si sahihi.');
                }
                $source = $fridgeId === null ? '__outside__' : (string) $fridgeId;
                if (isset($seen[$source])) {
                    return $this->rpcError('Chanzo kimeorodheshwa zaidi ya mara moja.');
                }
                $seen[$source] = true;
                $allocated += $allocatedQty;

                if ($fridgeId === null) {
                    $outside += $allocatedQty;
                    continue;
                }

                $fridge = null;
                foreach ($this->fridges as $row) {
                    if ((string) $row['id'] === (string) $fridgeId) {
                        $fridge = $row;
                        break;
                    }
                }
                if (! $fridge || ($fridge['status'] ?? 'active') !== 'active'
                    || (string) $fridge['business_id'] !== $businessId
                    || (string) ($fridge['branch_id'] ?? '') !== (string) ($branchId ?? '')) {
                    return $this->rpcError('Friji haipatikani kwa bidhaa.');
                }
                $stockIndex = $this->fridgeStockIndex((string) $fridgeId, $productId);
                if ($stockIndex === null || (float) $this->fridgeStock[$stockIndex]['quantity'] < $allocatedQty) {
                    return $this->rpcError('Stock ya friji haitoshi.');
                }
            }
            if (abs($allocated - $quantity) > 0.0005) {
                return $this->rpcError('Mgawanyo wa vyanzo haujakamilika.');
            }

            $totals[$productId] = ($totals[$productId] ?? 0.0) + $quantity;
            $outsideNeeds[$productId] = ($outsideNeeds[$productId] ?? 0.0) + $outside;
            $normalized[] = [
                'product_id' => $productId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'allocations' => $allocations,
            ];
        }

        foreach ($totals as $productId => $quantity) {
            $index = $this->productIndex($productId);
            if ((float) $this->products[$index]['stock'] < $quantity) {
                return $this->rpcError('Stock haitoshi kwa ' . $this->products[$index]['name'] . '.');
            }
            $outside = (float) $this->products[$index]['stock']
                - $this->insideQuantity($productId, $businessId, $branchId);
            if (($outsideNeeds[$productId] ?? 0.0) > $outside + 0.0005) {
                return $this->rpcError('Stock ya nje haitoshi.');
            }
        }

        $saleId = (string) ($p['p_sale_id'] ?? Str::uuid());
        $now = now()->toISOString();
        $total = 0.0;
        $saleLines = [];
        foreach ($normalized as $line) {
            $lineTotal = round($line['quantity'] * $line['unit_price'], 2);
            $total += $lineTotal;
            $lineId = (string) Str::uuid();
            $saleLines[] = [
                'id' => $lineId,
                'sale_id' => $saleId,
                'product_id' => $line['product_id'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'total_price' => $lineTotal,
                'created_at' => $now,
            ];
            foreach ($line['allocations'] as $allocation) {
                $fridgeId = $allocation['fridge_id'] ?? null;
                $fridgeId = $fridgeId === '' ? null : $fridgeId;
                $quantity = (float) $allocation['quantity'];
                if ($fridgeId !== null) {
                    $stockIndex = $this->fridgeStockIndex((string) $fridgeId, $line['product_id']);
                    $this->fridgeStock[$stockIndex]['quantity'] -= $quantity;
                }
                $this->allocations[] = [
                    'id' => (string) Str::uuid(),
                    'sale_id' => $saleId,
                    'sale_item_id' => $lineId,
                    'business_id' => $businessId,
                    'branch_id' => $branchId,
                    'product_id' => $line['product_id'],
                    'fridge_id' => $fridgeId,
                    'quantity' => $quantity,
                ];
            }
        }
        foreach ($totals as $productId => $quantity) {
            $index = $this->productIndex($productId);
            $this->products[$index]['stock'] = (float) $this->products[$index]['stock'] - $quantity;
        }

        $sale = [
            'id' => $saleId,
            'seller_id' => $sellerId,
            'branch_id' => $branchId,
            'customer_id' => $p['p_customer_id'] ?? null,
            'sale_date' => $p['p_sale_date'] ?? gmdate('Y-m-d'),
            'total_amount' => $total,
            'payment_method' => $p['p_payment_method'] ?? 'cash',
            'notes' => $p['p_notes'] ?? null,
            'client_sale_key' => $clientKey !== '' ? $clientKey : null,
            'invoice_number' => $p['p_invoice_number'] ?? 'INV-TEST',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->sales[] = $sale;
        foreach ($saleLines as $line) {
            $this->saleItems[] = $line;
        }

        return [[
            'success' => true,
            'duplicate' => false,
            'sale' => $sale,
            'sale_id' => $saleId,
            'invoice_number' => $sale['invoice_number'],
            'total_amount' => $total,
            'items_count' => count($saleLines),
            'stock_updates' => $this->stockUpdatesForSale($saleId),
        ], 201];
    }

    private function rpcEditSale(array $p): array
    {
        $products = $this->products;
        $fridgeStock = $this->fridgeStock;
        $sales = $this->sales;
        $saleItems = $this->saleItems;
        $allocations = $this->allocations;

        try {
            $saleId = (string) ($p['p_sale_id'] ?? '');
            $sellerId = (string) ($p['p_seller_id'] ?? '');
            $businessId = (string) ($p['p_business_id'] ?? '');
            $branchId = $p['p_branch_id'] ?? null;
            if ($deny = $this->assertWritable($sellerId, $businessId)) {
                return $deny;
            }

            $saleIndex = null;
            foreach ($this->sales as $index => $sale) {
                if ((string) $sale['id'] === $saleId) {
                    $saleIndex = $index;
                    break;
                }
            }
            if ($saleIndex === null || (string) $this->sales[$saleIndex]['seller_id'] !== $sellerId) {
                throw new RuntimeException('Mauzo hayakupatikana');
            }
            if ($branchId !== null
                && (string) ($this->sales[$saleIndex]['branch_id'] ?? '') !== (string) $branchId) {
                throw new RuntimeException('Mauzo ni ya tawi lingine');
            }

            $incoming = array_values((array) ($p['p_items'] ?? []));
            $seen = [];
            $changes = [];
            foreach ($incoming as $raw) {
                $lineId = (string) ($raw['id'] ?? '');
                $quantity = (float) ($raw['quantity'] ?? 0);
                $unitPrice = (float) ($raw['unit_price'] ?? 0);
                if (isset($seen[$lineId]) || !is_finite($quantity) || $quantity <= 0 || $quantity != floor($quantity)
                    || !is_finite($unitPrice) || $unitPrice <= 0) {
                    throw new RuntimeException('Kiasi au bei si sahihi');
                }
                $seen[$lineId] = true;
                $lineIndex = null;
                foreach ($this->saleItems as $index => $line) {
                    if ((string) $line['id'] === $lineId && (string) $line['sale_id'] === $saleId) {
                        $lineIndex = $index;
                        break;
                    }
                }
                if ($lineIndex === null) {
                    throw new RuntimeException('Mstari wa mauzo haupatikani');
                }
                $line = $this->saleItems[$lineIndex];
                if (abs($quantity - (float) $line['quantity']) > 0.0005) {
                    foreach ($this->items as $item) {
                        if ((string) ($item['sale_id'] ?? '') === $saleId
                            && (string) $item['product_id'] === (string) $line['product_id']
                            && ($item['status'] ?? '') === 'sold') {
                            throw new RuntimeException('Kiasi cha vipande vilivyoskaniwa hakiwezi kubadilishwa');
                        }
                    }
                }
                $changes[] = ['index' => $lineIndex, 'line' => $line, 'quantity' => $quantity, 'unit_price' => $unitPrice];
            }

            $deltas = [];
            $outside = [];
            foreach ($changes as $change) {
                $line = $change['line'];
                $productId = (string) $line['product_id'];
                $productIndex = $this->productIndex($productId);
                if ($productIndex === null) {
                    throw new RuntimeException('Bidhaa haipatikani');
                }
                if (! isset($outside[$productId])) {
                    $outside[$productId] = (float) $this->products[$productIndex]['stock']
                        - $this->insideQuantity($productId, $businessId, $this->sales[$saleIndex]['branch_id'] ?? null);
                }
                $deltas[$productId] = ($deltas[$productId] ?? 0.0)
                    + $change['quantity'] - (float) $line['quantity'];
            }
            foreach ($deltas as $productId => $delta) {
                $productIndex = $this->productIndex($productId);
                if ($delta > 0 && (float) $this->products[$productIndex]['stock'] + 0.0005 < $delta) {
                    throw new RuntimeException('Stock haitoshi kwa ' . $this->products[$productIndex]['name']);
                }
            }

            foreach ($changes as $change) {
                $line = $change['line'];
                $lineAllocations = array_values(array_filter($this->allocations, fn ($a) => (string) $a['sale_item_id'] === (string) $line['id']));
                if ($lineAllocations === []) {
                    $lineAllocations = [[
                        'id' => (string) Str::uuid(),
                        'sale_id' => $saleId,
                        'sale_item_id' => $line['id'],
                        'business_id' => $businessId,
                        'branch_id' => $this->sales[$saleIndex]['branch_id'] ?? null,
                        'product_id' => $line['product_id'],
                        'fridge_id' => null,
                        'quantity' => (float) $line['quantity'],
                    ]];
                    $this->allocations[] = $lineAllocations[0];
                }
                $allocated = array_sum(array_column($lineAllocations, 'quantity'));
                if (abs($allocated - (float) $line['quantity']) > 0.0005) {
                    throw new RuntimeException('Mgawanyo wa vyanzo vya mauzo haujakamilika');
                }
                foreach ($lineAllocations as $allocation) {
                    if ((float) $allocation['quantity'] <= 0
                        || (string) $allocation['sale_id'] !== $saleId
                        || (string) $allocation['product_id'] !== (string) $line['product_id']) {
                        throw new RuntimeException('Mgawanyo wa vyanzo vya mauzo si sahihi');
                    }
                }
            }

            foreach ($changes as $change) {
                $line = $change['line'];
                $toReturn = (float) $line['quantity'] - $change['quantity'];
                if ($toReturn <= 0.0005) {
                    continue;
                }
                $lineAllocations = array_values(array_filter($this->allocations, fn ($a) => (string) $a['sale_item_id'] === (string) $line['id']));
                usort($lineAllocations, fn ($a, $b) => ($a['fridge_id'] === null ? 0 : 1) <=> ($b['fridge_id'] === null ? 0 : 1));
                foreach ($lineAllocations as $allocation) {
                    if ($toReturn <= 0.0005) {
                        break;
                    }
                    $take = min((float) $allocation['quantity'], $toReturn);
                    if (($allocation['fridge_id'] ?? null) === null) {
                        $outside[(string) $line['product_id']] += $take;
                    } else {
                        $stockIndex = $this->fridgeStockIndex((string) $allocation['fridge_id'], (string) $line['product_id']);
                        if ($stockIndex === null) {
                            throw new RuntimeException('Friji ya chanzo ya mauzo haipatikani');
                        }
                        $this->fridgeStock[$stockIndex]['quantity'] += $take;
                    }
                    foreach ($this->allocations as $index => $row) {
                        if ((string) $row['id'] !== (string) $allocation['id']) {
                            continue;
                        }
                        if ((float) $row['quantity'] - $take <= 0.0005) {
                            unset($this->allocations[$index]);
                        } else {
                            $this->allocations[$index]['quantity'] -= $take;
                        }
                        break;
                    }
                    $toReturn -= $take;
                }
                if ($toReturn > 0.0005) {
                    throw new RuntimeException('Mgawanyo wa vyanzo haujakamilika');
                }
            }
            foreach ($changes as $change) {
                $line = $change['line'];
                $expected = min((float) $line['quantity'], $change['quantity']);
                $remainingAllocation = array_sum(array_column(array_values(array_filter(
                    $this->allocations,
                    fn ($a) => (string) $a['sale_item_id'] === (string) $line['id']
                )), 'quantity'));
                if (abs($remainingAllocation - $expected) > 0.0005) {
                    throw new RuntimeException('Mgawanyo wa vyanzo haujakamilika baada ya kurudisha bidhaa');
                }
            }
            $this->allocations = array_values($this->allocations);

            foreach ($changes as $change) {
                $line = $change['line'];
                $toAdd = $change['quantity'] - (float) $line['quantity'];
                if ($toAdd <= 0.0005) {
                    continue;
                }
                $productId = (string) $line['product_id'];
                $fridgeAllocations = array_values(array_filter($this->allocations, fn ($a) =>
                    (string) $a['sale_item_id'] === (string) $line['id'] && ($a['fridge_id'] ?? null) !== null
                ));
                foreach ($fridgeAllocations as $allocation) {
                    if ($toAdd <= 0.0005) {
                        break;
                    }
                    $stockIndex = $this->fridgeStockIndex((string) $allocation['fridge_id'], $productId);
                    if ($stockIndex === null || (float) $this->fridgeStock[$stockIndex]['quantity'] <= 0) {
                        continue;
                    }
                    $take = min((float) $this->fridgeStock[$stockIndex]['quantity'], $toAdd);
                    $this->fridgeStock[$stockIndex]['quantity'] -= $take;
                    foreach ($this->allocations as $index => $row) {
                        if ((string) $row['id'] === (string) $allocation['id']) {
                            $this->allocations[$index]['quantity'] += $take;
                            break;
                        }
                    }
                    $toAdd -= $take;
                }
                foreach ($this->fridgeStock as $poolIndex => $poolStock) {
                    if ($toAdd <= 0.0005 || (float) $poolStock['quantity'] <= 0
                        || (string) $poolStock['product_id'] !== $productId
                        || (string) $poolStock['business_id'] !== $businessId
                        || (string) ($poolStock['branch_id'] ?? '') !== (string) ($this->sales[$saleIndex]['branch_id'] ?? '')) {
                        continue;
                    }
                    $active = false;
                    foreach ($this->fridges as $fridge) {
                        if ((string) $fridge['id'] === (string) $poolStock['fridge_id']
                            && ($fridge['status'] ?? 'active') === 'active') {
                            $active = true;
                            break;
                        }
                    }
                    if (! $active) {
                        continue;
                    }
                    $take = min((float) $poolStock['quantity'], $toAdd);
                    $this->fridgeStock[$poolIndex]['quantity'] -= $take;
                    $allocationIndex = null;
                    foreach ($this->allocations as $index => $row) {
                        if ((string) $row['sale_item_id'] === (string) $line['id']
                            && (string) ($row['fridge_id'] ?? '') === (string) $poolStock['fridge_id']) {
                            $allocationIndex = $index;
                            break;
                        }
                    }
                    if ($allocationIndex === null) {
                        $this->allocations[] = [
                            'id' => (string) Str::uuid(),
                            'sale_id' => $saleId,
                            'sale_item_id' => $line['id'],
                            'business_id' => $businessId,
                            'branch_id' => $this->sales[$saleIndex]['branch_id'] ?? null,
                            'product_id' => $productId,
                            'fridge_id' => $poolStock['fridge_id'],
                            'quantity' => $take,
                        ];
                    } else {
                        $this->allocations[$allocationIndex]['quantity'] += $take;
                    }
                    $toAdd -= $take;
                }
                if ($toAdd > 0.0005) {
                    if ($outside[$productId] + 0.0005 < $toAdd) {
                        throw new RuntimeException('Stock ya nje haitoshi');
                    }
                    $outsideIndex = null;
                    foreach ($this->allocations as $index => $row) {
                        if ((string) $row['sale_item_id'] === (string) $line['id'] && ($row['fridge_id'] ?? null) === null) {
                            $outsideIndex = $index;
                            break;
                        }
                    }
                    if ($outsideIndex === null) {
                        $this->allocations[] = [
                            'id' => (string) Str::uuid(),
                            'sale_id' => $saleId,
                            'sale_item_id' => $line['id'],
                            'business_id' => $businessId,
                            'branch_id' => $this->sales[$saleIndex]['branch_id'] ?? null,
                            'product_id' => $productId,
                            'fridge_id' => null,
                            'quantity' => $toAdd,
                        ];
                    } else {
                        $this->allocations[$outsideIndex]['quantity'] += $toAdd;
                    }
                    $outside[$productId] -= $toAdd;
                }
                $allocated = array_sum(array_column(array_values(array_filter(
                    $this->allocations,
                    fn ($a) => (string) $a['sale_item_id'] === (string) $line['id']
                )), 'quantity'));
                if (abs($allocated - $change['quantity']) > 0.0005) {
                    throw new RuntimeException('Mgawanyo wa vyanzo vya mauzo haujakamilika');
                }
            }

            foreach ($deltas as $productId => $delta) {
                if (abs($delta) <= 0.0005) {
                    continue;
                }
                $productIndex = $this->productIndex($productId);
                $this->products[$productIndex]['stock'] -= $delta;
            }
            $total = 0.0;
            foreach ($changes as $change) {
                $index = $change['index'];
                $this->saleItems[$index]['quantity'] = $change['quantity'];
                $this->saleItems[$index]['unit_price'] = $change['unit_price'];
                $this->saleItems[$index]['total_price'] = round($change['quantity'] * $change['unit_price'], 2);
            }
            foreach ($this->saleItems as $line) {
                if ((string) $line['sale_id'] === $saleId) {
                    $total += (float) $line['total_price'];
                }
            }
            $this->sales[$saleIndex]['total_amount'] = round($total, 2);
            if (($p['p_notes'] ?? null) !== null) {
                $this->sales[$saleIndex]['notes'] = $p['p_notes'];
            }
            $this->sales[$saleIndex]['updated_at'] = now()->toISOString();

            return [[
                'success' => true,
                'sale' => $this->sales[$saleIndex],
                'sale_id' => $saleId,
                'total_amount' => $this->sales[$saleIndex]['total_amount'],
                'stock_updates' => $this->stockUpdatesForSale($saleId),
            ], 200];
        } catch (\Throwable $e) {
            $this->products = $products;
            $this->fridgeStock = $fridgeStock;
            $this->sales = $sales;
            $this->saleItems = $saleItems;
            $this->allocations = $allocations;

            return $this->rpcError($e->getMessage());
        }
    }

    private function insideQuantity(string $productId, string $businessId, ?string $branchId): float
    {
        $quantity = 0.0;
        foreach ($this->fridgeStock as $row) {
            if ((string) $row['product_id'] !== $productId
                || (string) $row['business_id'] !== $businessId
                || (string) ($row['branch_id'] ?? '') !== (string) ($branchId ?? '')) {
                continue;
            }
            foreach ($this->fridges as $fridge) {
                if ((string) $fridge['id'] === (string) $row['fridge_id']
                    && ($fridge['status'] ?? 'active') === 'active') {
                    $quantity += (float) $row['quantity'];
                    break;
                }
            }
        }

        return $quantity;
    }

    private function stockUpdatesForSale(string $saleId): array
    {
        $productIds = [];
        foreach ($this->saleItems as $line) {
            if ((string) $line['sale_id'] === $saleId) {
                $productIds[(string) $line['product_id']] = true;
            }
        }
        $updates = [];
        foreach (array_keys($productIds) as $productId) {
            $index = $this->productIndex($productId);
            if ($index !== null) {
                $updates[] = ['product_id' => $productId, 'stock' => $this->products[$index]['stock']];
            }
        }

        return $updates;
    }

    private function rpcCommitBusinessSale(array $p): array
    {
        $userId = (string) ($p['p_seller_id'] ?? '');
        $key = trim((string) ($p['p_client_ref'] ?? ''));
        if ($key === '' || strlen($key) > 80 || preg_match('/[|\s]/', $key)) {
            return $this->rpcError('Kumbukumbu ya mauzo si sahihi.');
        }

        foreach ($this->sales as $sale) {
            if ((string) $sale['seller_id'] === $userId
                && (string) ($sale['client_sale_key'] ?? '') === $key) {
                $itemsSold = count(array_filter($this->items, fn ($item) =>
                    (string) ($item['sale_id'] ?? '') === (string) $sale['id']
                    && ($item['status'] ?? '') === 'sold'
                ));

                return [[
                    'success' => true,
                    'duplicate' => true,
                    'sale' => $sale,
                    'sale_id' => $sale['id'],
                    'invoice_number' => $sale['invoice_number'],
                    'total_amount' => $sale['total_amount'],
                    'items_sold' => $itemsSold,
                    'stock_updates' => $this->stockUpdatesForSale($sale['id']),
                ], 200];
            }
        }

        $notes = (string) ($p['p_notes'] ?? '');
        $marker = preg_match('/^ai_dup_([^|\s]+)/', $notes, $matches) === 1 ? $matches[1] : null;
        if ($marker !== null && $marker !== $key) {
            return $this->rpcError('Client sale key does not match the sale notes marker.');
        }
        if ($marker === null) {
            $p['p_notes'] = 'ai_dup_' . $key . ($notes !== '' ? ' | ' . $notes : '');
        }

        return $this->rpcCommitSale($p);
    }

    private function rpcCommitSale(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_seller_id'] ?? '');
        $clientRef = (string) ($p['p_client_ref'] ?? '');
        $itemIds = array_values(array_map('strval', (array) ($p['p_item_ids'] ?? [])));

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }
        if ($itemIds === []) {
            return $this->rpcError('Hakuna kipande kilichoskaniwa.', 422);
        }
        if ($clientRef === '') {
            return $this->rpcError('Kumbukumbu ya mauzo inahitajika.', 422);
        }
        if (count($itemIds) !== count(array_unique($itemIds))) {
            return $this->rpcError('Kipande hiki kimeskaniwa mara zaidi ya moja.', 422);
        }

        $lines = [];
        foreach ((array) ($p['p_items'] ?? []) as $line) {
            $quantity = (float) ($line['quantity'] ?? 0);
            $unitPrice = (float) ($line['unit_price'] ?? 0);
            if (!is_finite($quantity) || $quantity <= 0 || $quantity != floor($quantity)
                || !is_finite($unitPrice) || $unitPrice <= 0) {
                return $this->rpcError('Kiasi au bei si sahihi.');
            }
            $lines[(string) ($line['product_id'] ?? '')] = $line;
        }

        $grouped = [];
        foreach ($itemIds as $itemId) {
            $index = $this->itemIndex($itemId);
            if ($index === null) {
                return $this->rpcError('QR hii haijasajiliwa kwenye mfumo.', 404);
            }
            $item = $this->items[$index];

            if ((string) $item['business_id'] !== $businessId) {
                return $this->rpcError('Kipande ni cha biashara nyingine.', 403);
            }
            if ($item['status'] === 'sold' || ! empty($item['sale_id'])) {
                return $this->rpcError('Kipande hiki kimeshauzwa.', 422);
            }
            if ($item['status'] === 'pending') {
                return $this->rpcError('Kipande hiki hakijakamilika kupokelewa.', 422);
            }
            if ($item['status'] === 'void') {
                return $this->rpcError('Kipande hiki kimeondolewa kwenye mfumo.', 422);
            }
            if ($item['status'] === 'reserved') {
                $reservation = $this->reservationFor($itemId);
                if (! $reservation || (string) $reservation['client_ref'] !== $clientRef) {
                    return $this->rpcError('Kipande hiki kimehifadhiwa kwenye mauzo mengine.', 409);
                }
            }
            if (! isset($lines[(string) $item['product_id']])) {
                return $this->rpcError('Kipande hiki ni cha bidhaa tofauti.', 422);
            }

            $grouped[(string) $item['product_id']][] = ['index' => $index, 'item' => $item];
        }

        foreach ($grouped as $productId => $group) {
            if ((float) $lines[$productId]['quantity'] !== (float) count($group)) {
                return $this->rpcError('Kiasi cha bidhaa hakiendani na vipande vilivyoskaniwa.', 422);
            }
        }

        foreach ($grouped as $productId => $group) {
            $pIndex = $this->productIndex((string) $productId);
            if ($pIndex === null) {
                return $this->rpcError('Bidhaa haipatikani.', 404);
            }
            if ((float) $this->products[$pIndex]['stock'] < (float) $lines[$productId]['quantity']) {
                return $this->rpcError('Stock haitoshi kwa ' . $this->products[$pIndex]['name'] . '.', 422);
            }

            $perFridge = [];
            foreach ($group as $entry) {
                if (($entry['item']['location'] ?? 'outside') === 'fridge') {
                    $perFridge[(string) $entry['item']['fridge_id']] = ($perFridge[(string) $entry['item']['fridge_id']] ?? 0) + 1;
                }
            }
            foreach ($perFridge as $fridgeId => $count) {
                $fsIndex = $this->fridgeStockIndex((string) $fridgeId, (string) $productId);
                if ($fsIndex === null || (float) $this->fridgeStock[$fsIndex]['quantity'] < $count) {
                    return $this->rpcError('Stock ya friji haitoshi.', 422);
                }
            }
        }

        $saleId = (string) $p['p_sale_id'];
        $now = now()->toISOString();
        $total = 0.0;
        $lineRows = [];

        foreach ($grouped as $productId => $group) {
            $line = $lines[$productId];
            $quantity = (float) $line['quantity'];
            $unitPrice = (float) $line['unit_price'];
            $lineTotal = round($quantity * $unitPrice, 2);
            $total += $lineTotal;

            $pIndex = $this->productIndex((string) $productId);
            $this->products[$pIndex]['stock'] = (float) $this->products[$pIndex]['stock'] - $quantity;

            $perFridge = [];
            foreach ($group as $entry) {
                if (($entry['item']['location'] ?? 'outside') === 'fridge') {
                    $perFridge[(string) $entry['item']['fridge_id']] = ($perFridge[(string) $entry['item']['fridge_id']] ?? 0) + 1;
                }
            }
            foreach ($perFridge as $fridgeId => $count) {
                $fsIndex = $this->fridgeStockIndex((string) $fridgeId, (string) $productId);
                $this->fridgeStock[$fsIndex]['quantity'] -= $count;
            }

            $lineRows[] = [
                'id' => Str::uuid()->toString(),
                'sale_id' => $saleId,
                'product_id' => (string) $productId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $lineTotal,
                'created_at' => $now,
            ];
            $lineId = $lineRows[array_key_last($lineRows)]['id'];

            $scannerAllocations = [];
            $outsideQuantity = $quantity - array_sum($perFridge);
            if ($outsideQuantity > 0) {
                $scannerAllocations[] = ['fridge_id' => null, 'quantity' => $outsideQuantity];
            }
            foreach ($perFridge as $fridgeId => $count) {
                $scannerAllocations[] = ['fridge_id' => (string) $fridgeId, 'quantity' => (float) $count];
            }
            foreach ($scannerAllocations as $allocation) {
                $this->allocations[] = [
                    'id' => (string) Str::uuid(),
                    'sale_id' => $saleId,
                    'sale_item_id' => $lineId,
                    'business_id' => $businessId,
                    'branch_id' => $p['p_branch_id'] ?? null,
                    'product_id' => (string) $productId,
                    'fridge_id' => $allocation['fridge_id'],
                    'quantity' => $allocation['quantity'],
                ];
            }

            foreach ($group as $entry) {
                $this->items[$entry['index']]['status'] = 'sold';
                $this->items[$entry['index']]['sale_id'] = $saleId;
                $this->items[$entry['index']]['sold_at'] = $now;
            }
        }

        $this->sales[] = [
            'id' => $saleId,
            'seller_id' => $userId,
            'branch_id' => $p['p_branch_id'] ?? null,
            'customer_id' => $p['p_customer_id'] ?? null,
            'sale_date' => $p['p_sale_date'] ?? gmdate('Y-m-d'),
            'total_amount' => $total,
            'payment_method' => $p['p_payment_method'] ?? 'cash',
            'notes' => $p['p_notes'] ?? null,
            'client_sale_key' => $clientRef,
            'invoice_number' => $p['p_invoice_number'] ?? 'INV-TEST',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $sale = $this->sales[array_key_last($this->sales)];
        foreach ($lineRows as $row) {
            $this->saleItems[] = $row;
        }

        foreach ($itemIds as $itemId) {
            foreach ($this->reservations as $r => $row) {
                if ((string) $row['product_item_id'] === $itemId && $row['released_at'] === null) {
                    $this->reservations[$r]['released_at'] = $now;
                }
            }
        }

        return [[
            'success' => true,
            'duplicate' => false,
            'sale' => $sale,
            'sale_id' => $saleId,
            'invoice_number' => $sale['invoice_number'],
            'total_amount' => $total,
            'items_count' => count($lineRows),
            'items_sold' => count($itemIds),
            'stock_updates' => $this->stockUpdatesForSale($saleId),
        ], 201];
    }

    private function rpcMoveToFridge(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');
        $fridgeId = (string) ($p['p_fridge_id'] ?? '');
        $productId = (string) ($p['p_product_id'] ?? '');

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }

        $index = $this->itemByToken((string) ($p['p_qr_token'] ?? ''));
        if ($index === null) {
            return $this->rpcError('QR hii haijasajiliwa kwenye mfumo.', 404);
        }
        $item = $this->items[$index];

        if ((string) $item['business_id'] !== $businessId) {
            return $this->rpcError('Kipande ni cha biashara nyingine.', 403);
        }
        if ((string) $item['product_id'] !== $productId) {
            return $this->rpcError('Kipande hiki ni cha bidhaa tofauti.', 422);
        }
        if ($item['status'] !== 'in_stock') {
            return $this->rpcError($item['status'] === 'sold' ? 'Kipande hiki kimeshauzwa.' : 'Kipande hiki hakipatikani.', 422);
        }
        if (($item['location'] ?? 'outside') === 'fridge') {
            return $this->rpcError('Kipande hiki kiko kwenye friji; hakinaweza kuhamishwa kwenye friji nyingine bila kutolewa kwanza.', 422);
        }

        $fridge = null;
        foreach ($this->fridges as $row) {
            if ((string) $row['id'] === $fridgeId && (string) $row['business_id'] === $businessId) {
                $fridge = $row;
            }
        }
        if (! $fridge) {
            return $this->rpcError('Friji haipatikani.', 404);
        }

        $fsIndex = $this->fridgeStockIndex($fridgeId, $productId);
        if ($fsIndex === null) {
            $this->fridgeStock[] = [
                'id' => Str::uuid()->toString(),
                'fridge_id' => $fridgeId,
                'product_id' => $productId,
                'business_id' => $businessId,
                'branch_id' => $p['p_branch_id'] ?? null,
                'quantity' => 0,
                'min_stock' => 0,
            ];
            $fsIndex = count($this->fridgeStock) - 1;
        }
        $this->fridgeStock[$fsIndex]['quantity'] = (float) $this->fridgeStock[$fsIndex]['quantity'] + 1;

        $this->items[$index]['location'] = 'fridge';
        $this->items[$index]['fridge_id'] = $fridgeId;

        $pIndex = $this->productIndex($productId);

        return [[
            'success' => true,
            'item_id' => (string) $item['id'],
            'qr_token' => (string) $item['qr_token'],
            'location' => 'fridge',
            'fridge_id' => $fridgeId,
            'fridge_quantity' => (float) $this->fridgeStock[$fsIndex]['quantity'],
            'business_stock' => (float) ($this->products[$pIndex]['stock'] ?? 0),
        ], 200];
    }

    private function rpcMoveOutOfFridge(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $userId = (string) ($p['p_user_id'] ?? '');
        $fridgeId = (string) ($p['p_fridge_id'] ?? '');
        $productId = (string) ($p['p_product_id'] ?? '');

        if ($deny = $this->assertWritable($userId, $businessId)) {
            return $deny;
        }

        $index = $this->itemByToken((string) ($p['p_qr_token'] ?? ''));
        if ($index === null) {
            return $this->rpcError('QR hii haijasajiliwa kwenye mfumo.', 404);
        }
        $item = $this->items[$index];

        if ((string) $item['business_id'] !== $businessId) {
            return $this->rpcError('Kipande ni cha biashara nyingine.', 403);
        }
        if ((string) $item['product_id'] !== $productId) {
            return $this->rpcError('Kipande hiki ni cha bidhaa tofauti.', 422);
        }
        if (($item['location'] ?? 'outside') !== 'fridge') {
            return $this->rpcError('Kipande hiki hakiko kwenye friji.', 422);
        }
        if ((string) ($item['fridge_id'] ?? '') !== $fridgeId) {
            return $this->rpcError('Kipande hiki hakiko kwenye friji uliyochagua.', 422);
        }

        $fsIndex = $this->fridgeStockIndex($fridgeId, $productId);
        if ($fsIndex === null || (float) $this->fridgeStock[$fsIndex]['quantity'] < 1) {
            return $this->rpcError('Stock ya friji haitoshi.', 422);
        }
        $this->fridgeStock[$fsIndex]['quantity'] = (float) $this->fridgeStock[$fsIndex]['quantity'] - 1;

        $this->items[$index]['location'] = 'outside';
        $this->items[$index]['fridge_id'] = null;

        $pIndex = $this->productIndex($productId);

        return [[
            'success' => true,
            'item_id' => (string) $item['id'],
            'qr_token' => (string) $item['qr_token'],
            'location' => 'outside',
            'fridge_id' => null,
            'fridge_quantity' => (float) $this->fridgeStock[$fsIndex]['quantity'],
            'business_stock' => (float) ($this->products[$pIndex]['stock'] ?? 0),
        ], 200];
    }

    private function rpcSummary(array $p): array
    {
        $businessId = (string) ($p['p_business_id'] ?? '');
        $rows = [];

        foreach ($this->products as $product) {
            if ((string) ($product['business_id'] ?? '') !== $businessId) {
                continue;
            }
            $outside = 0;
            $fridge = 0;
            $sold = 0;
            foreach ($this->items as $item) {
                if ((string) $item['product_id'] !== (string) $product['id']
                    || (string) $item['business_id'] !== $businessId) {
                    continue;
                }
                if ($item['status'] === 'sold') {
                    $sold++;
                } elseif ($item['status'] === 'in_stock' && ($item['location'] ?? 'outside') === 'fridge') {
                    $fridge++;
                } elseif ($item['status'] === 'in_stock') {
                    $outside++;
                }
            }
            $rows[] = [
                'product_id' => $product['id'],
                'product_name' => $product['name'],
                'business_stock' => (float) $product['stock'],
                'outside_items' => $outside,
                'fridge_items' => $fridge,
                'sold_items' => $sold,
            ];
        }

        return [$rows, 200];
    }

    private function rpcReceiveStock(array $p): array
    {
        $index = $this->productIndex((string) ($p['p_product_id'] ?? ''));
        if ($index === null) {
            return $this->rpcError('Bidhaa haipatikani.', 404);
        }

        $before = (int) $this->products[$index]['stock'];
        $quantity = (int) ($p['p_quantity'] ?? 0);
        $this->products[$index]['stock'] = $before + $quantity;

        return [[
            'success' => true,
            'quantity' => $quantity,
            'stock_before' => $before,
            'stock_after' => $before + $quantity,
            'receiving_reference' => 'RCV-MANUAL',
        ], 200];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function token(string $userId, string $email, string $role, ?string $branchId, string $context): string
    {
        return JwtToken::encode([
            'userId' => $userId,
            'email' => $email,
            'role' => $role,
            'business_id' => self::BUSINESS,
            'business_structure' => 'branch',
            'branch_id' => $branchId,
            'branch_context' => $context,
        ]);
    }

    private function sellerToken(): string
    {
        return $this->token(self::SELLER, 'seller@shop.test', 'seller', self::BRANCH, BranchContext::INDIVIDUAL);
    }

    private function adminToken(): string
    {
        return $this->token(self::ADMIN, 'admin@shop.test', 'admin', self::BRANCH, BranchContext::INDIVIDUAL);
    }

    private function stockOf(string $id): float
    {
        $index = $this->productIndex($id);

        return $index === null ? -1.0 : (float) $this->products[$index]['stock'];
    }

    private function itemStatus(string $id): string
    {
        $index = $this->itemIndex($id);

        return $index === null ? 'missing' : (string) $this->items[$index]['status'];
    }

    private function itemLocation(string $id): string
    {
        $index = $this->itemIndex($id);

        return $index === null ? 'missing' : (string) ($this->items[$index]['location'] ?? 'outside');
    }

    private function fridgeQty(string $fridgeId, string $productId): float
    {
        $index = $this->fridgeStockIndex($fridgeId, $productId);

        return $index === null ? 0.0 : (float) $this->fridgeStock[$index]['quantity'];
    }

    private function countItems(): int
    {
        return count($this->items);
    }

    /* ------------------------------------------------------------------ */
    /* 3. Administrator receiving                                          */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_seller_cannot_start_a_scanner_receiving_session(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/receiving/start', ['product_id' => 'p-1'])
            ->assertStatus(403)
            ->assertJsonFragment(['code' => 'STOCK_RECEIVING_FORBIDDEN']);

        $this->assertSame([], $this->sessions);
        $this->assertSame([], $this->rpcCalls);
        $this->assertSame(10.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function one_scan_adds_exactly_one_unit_only_after_completion(): void
    {
        $this->fakeSupabase();

        $start = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/start', ['product_id' => 'p-1'])
            ->assertStatus(201)
            ->assertJsonPath('product.name', 'Coca-Cola')
            ->assertJsonPath('session.scanned_count', 0);

        $sessionId = $start->json('session.id');

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/scan', ['session_id' => $sessionId, 'qr_token' => 'NEW-001'])
            ->assertStatus(201)
            ->assertJsonPath('scanned_count', 1)
            ->assertJsonPath('item.status', 'pending');

        // A pending session is NOT stock yet.
        $this->assertSame(10.0, $this->stockOf('p-1'));

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/complete', ['session_id' => $sessionId])
            ->assertOk()
            ->assertJsonPath('quantity', 1)
            ->assertJsonPath('stock_before', 10)
            ->assertJsonPath('stock_after', 11);

        $this->assertSame(11.0, $this->stockOf('p-1'));
        $newItem = null;
        foreach ($this->items as $item) {
            if ($item['qr_token'] === 'NEW-001') {
                $newItem = $item;
            }
        }
        $this->assertNotNull($newItem);
        $this->assertSame('in_stock', $newItem['status']);
        $this->assertSame('outside', $newItem['location']);
        $this->assertSame('p-1', $newItem['product_id'], 'The scan must link the unit to the selected product, not create a product.');
        $this->assertCount(5, $this->products, 'Scanning must never register products.');
    }

    #[Test]
    public function multiple_scans_add_the_scanned_number_of_units(): void
    {
        $this->fakeSupabase();

        $sessionId = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/start', ['product_id' => 'p-1'])
            ->json('session.id');

        foreach (['NEW-001', 'NEW-002', 'NEW-003'] as $token) {
            $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
                ->postJson('/api/scanner/receiving/scan', ['session_id' => $sessionId, 'qr_token' => $token])
                ->assertStatus(201);
        }

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/complete', ['session_id' => $sessionId])
            ->assertOk()
            ->assertJsonPath('quantity', 3);

        $this->assertSame(13.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function an_already_registered_qr_is_rejected_and_never_counted(): void
    {
        $this->fakeSupabase();

        $sessionId = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/start', ['product_id' => 'p-1'])
            ->json('session.id');

        // 'a001' is an existing unit in a different case: the token space is
        // case-insensitive, so it must be refused.
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/scan', ['session_id' => $sessionId, 'qr_token' => 'a001'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'QR_ALREADY_REGISTERED']);

        $before = $this->countItems();

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/complete', ['session_id' => $sessionId])
            ->assertStatus(422);

        $this->assertSame($before, $this->countItems());
        $this->assertSame(10.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function cancelling_a_receiving_session_leaves_no_stock_and_frees_the_token(): void
    {
        $this->fakeSupabase();

        $sessionId = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/start', ['product_id' => 'p-1'])
            ->json('session.id');

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/scan', ['session_id' => $sessionId, 'qr_token' => 'NEW-001'])
            ->assertStatus(201);

        $before = $this->countItems();

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/cancel', ['session_id' => $sessionId])
            ->assertOk()
            ->assertJsonPath('removed', 1);

        $this->assertSame(10.0, $this->stockOf('p-1'), 'A cancelled session must not add stock.');
        $this->assertSame($before - 1, $this->countItems(), 'No orphaned pending item may survive.');
        $this->assertSame('cancelled', $this->sessions[0]['status']);

        // The token was never registered, so it can be used by a new session.
        $newSession = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/start', ['product_id' => 'p-1'])
            ->json('session.id');

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/scanner/receiving/scan', ['session_id' => $newSession, 'qr_token' => 'NEW-001'])
            ->assertStatus(201);
    }

    #[Test]
    public function manual_receiving_still_works(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken())
            ->postJson('/api/products/p-1/stock', ['quantity' => 3])
            ->assertStatus(201)
            ->assertJsonPath('product.stock', 13);

        $this->assertSame(13.0, $this->stockOf('p-1'));
    }

    /* ------------------------------------------------------------------ */
    /* 4. Seller sales                                                     */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function a_valid_scan_adds_one_unit_and_claims_the_item(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', [
                'product_id' => 'p-1',
                'qr_token' => 'A001',
                'client_ref' => self::CLIENT_REF,
            ])
            ->assertStatus(201)
            ->assertJsonPath('item.product_name', 'Coca-Cola')
            ->assertJsonPath('item.location', 'outside');

        $this->assertSame('reserved', $this->itemStatus('11111111-1111-4111-8111-111111111111'));
        $this->assertSame(10.0, $this->stockOf('p-1'), 'Scanning into a cart must not deduct stock.');

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', [
                'product_id' => 'p-1',
                'qr_token' => 'A002',
                'client_ref' => self::CLIENT_REF,
            ])
            ->assertStatus(201);

        $this->assertSame('reserved', $this->itemStatus('22222222-2222-4222-8222-222222222222'));
        $this->assertSame(2, count(array_filter($this->reservations, fn ($r) => $r['released_at'] === null)));
    }

    #[Test]
    public function scanning_the_same_item_twice_in_one_cart_is_rejected(): void
    {
        $this->fakeSupabase();

        $payload = ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => self::CLIENT_REF];

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', $payload)
            ->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', $payload)
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'ITEM_DUPLICATE']);

        $this->assertSame(1, count($this->reservations));
    }

    #[Test]
    public function an_item_claimed_by_another_cart_is_rejected(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => 'cart-A'])
            ->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => 'cart-B'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'ITEM_RESERVED']);
    }

    #[Test]
    public function an_item_of_another_product_is_rejected(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'B001', 'client_ref' => self::CLIENT_REF])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'PRODUCT_MISMATCH']);

        $this->assertSame('in_stock', $this->itemStatus('44444444-4444-4444-8444-444444444444'));
    }

    #[Test]
    public function an_already_sold_item_is_rejected(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'SOLD01', 'client_ref' => self::CLIENT_REF])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'ITEM_SOLD']);

        $this->assertSame('sold', $this->itemStatus('55555555-5555-4555-8555-555555555555'));
    }

    #[Test]
    public function a_scanned_sale_requires_a_client_reference(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'CLIENT_REF_REQUIRED']);
    }

    #[Test]
    public function releasing_a_cancelled_cart_leaves_stock_untouched(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => self::CLIENT_REF])
            ->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/release', ['item_ids' => ['11111111-1111-4111-8111-111111111111'], 'client_ref' => self::CLIENT_REF])
            ->assertOk()
            ->assertJsonPath('released', 1);

        $this->assertSame('in_stock', $this->itemStatus('11111111-1111-4111-8111-111111111111'));
        $this->assertSame(10.0, $this->stockOf('p-1'));

        // The released unit can be sold by a new cart.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => 'cart-new'])
            ->assertStatus(201);
    }

    #[Test]
    public function committing_a_scanned_sale_marks_the_units_sold_and_deducts_stock_once(): void
    {
        $this->fakeSupabase();

        foreach (['A001', 'A002'] as $token) {
            $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
                ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => $token, 'client_ref' => self::CLIENT_REF])
                ->assertStatus(201);
        }

        $payload = [
            'clientSaleKey' => self::CLIENT_REF,
            'payment_method' => 'cash',
            'items' => [[
                'product_id' => 'p-1',
                'quantity' => 2,
                'unit_price' => 1500,
                'item_ids' => ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'],
            ]],
        ];

        $first = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', $payload)
            ->assertStatus(201)
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('scanned_items_sold', 2)
            ->assertJsonPath('stock_updates.0.stock', 8);
        $saleId = $first->json('sale.id');

        $this->assertSame('sold', $this->itemStatus('11111111-1111-4111-8111-111111111111'));
        $this->assertSame('sold', $this->itemStatus('22222222-2222-4222-8222-222222222222'));
        $this->assertSame(8.0, $this->stockOf('p-1'), 'Exactly the sold units are deducted.');
        $this->assertCount(1, $this->sales);

        // A retried submission returns the original sale: no second deduction,
        // no double sale of the same physical units.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('sale.id', $saleId)
            ->assertJsonPath('scanned_items_sold', 2)
            ->assertJsonPath('stock_updates.0.stock', 8);

        $this->assertSame(8.0, $this->stockOf('p-1'));
        $this->assertCount(1, $this->sales);
        $this->assertCount(1, $this->saleItems);
        $this->assertCount(1, $this->allocations);
        $this->assertSame(2.0, (float) $this->allocations[0]['quantity']);
        $this->assertSame(2, collect($this->rpcCalls)->where('fn', 'qr_commit_business_sale')->count());
        $this->assertSame(0, collect($this->rpcCalls)->where('fn', 'qr_commit_sale')->count());

        // The same units can never be sold again by another cart.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => 'cart-later'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'ITEM_SOLD']);
    }

    #[Test]
    public function selling_a_fridge_item_deducts_that_fridge_and_keeps_the_invariant(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'FR001', 'client_ref' => self::CLIENT_REF])
            ->assertStatus(201)
            ->assertJsonPath('item.fridge_name', 'Main Fridge');

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'clientSaleKey' => self::CLIENT_REF,
                'items' => [[
                    'product_id' => 'p-1',
                    'quantity' => 1,
                    'unit_price' => 1500,
                    'item_ids' => ['66666666-6666-4666-8666-666666666666'],
                ]],
            ])
            ->assertStatus(201);

        $this->assertSame('sold', $this->itemStatus('66666666-6666-4666-8666-666666666666'));
        $this->assertSame(9.0, $this->stockOf('p-1'));
        $this->assertSame(0.0, $this->fridgeQty('fridge-1', 'p-1'), 'The unit came out of the fridge it was in.');
        $this->assertCount(1, $this->allocations);
        $this->assertSame('fridge-1', $this->allocations[0]['fridge_id']);
        $this->assertSame(1.0, (float) $this->allocations[0]['quantity']);
    }

    #[Test]
    public function a_line_quantity_that_does_not_match_the_scanned_units_is_rejected(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => self::CLIENT_REF])
            ->assertStatus(201);

        // Manual 2 + one scanned unit would count the same physical item twice.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'clientSaleKey' => self::CLIENT_REF,
                'items' => [[
                    'product_id' => 'p-1',
                    'quantity' => 2,
                    'unit_price' => 1500,
                    'item_ids' => ['11111111-1111-4111-8111-111111111111'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'QUANTITY_MISMATCH']);

        $this->assertSame(10.0, $this->stockOf('p-1'));
        $this->assertSame('reserved', $this->itemStatus('11111111-1111-4111-8111-111111111111'));
        $this->assertSame([], $this->sales);
    }

    #[Test]
    public function a_manual_sale_without_scanned_items_still_works(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'items' => [[
                    'product_id' => 'p-2',
                    'quantity' => 1,
                    'unit_price' => 2500,
                ]],
            ])
            ->assertStatus(201);

        $this->assertSame(4.0, $this->stockOf('p-2'));
    }

    #[Test]
    public function a_manual_sale_uses_one_atomic_rpc_per_attempt_and_a_retry_deducts_once(): void
    {
        $this->fakeSupabase();
        $payload = [
            'clientSaleKey' => 'manual-cart-1',
            'items' => [[
                'product_id' => 'p-2',
                'quantity' => 2,
                'unit_price' => 2500,
            ]],
        ];

        $first = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', $payload)
            ->assertStatus(201)
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('stock_updates.0.stock', 3);

        $saleId = $first->json('sale.id');
        $this->assertSame(3.0, $this->stockOf('p-2'));
        $this->assertCount(1, $this->sales);

        $payload['items'][0]['quantity'] = 1;
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('sale.id', $saleId)
            ->assertJsonPath('sale.total_amount', 5000);

        $this->assertSame(3.0, $this->stockOf('p-2'));
        $this->assertCount(1, $this->sales);
        $this->assertSame(2, collect($this->rpcCalls)->where('fn', 'create_business_sale')->count());
        $this->assertSame([], array_values(array_filter(
            $this->restWrites,
            fn ($write) => in_array($write['table'], ['sales', 'sale_items', 'products'], true)
        )));
    }

    #[Test]
    public function similar_client_keys_do_not_collide_and_invalid_keys_are_rejected(): void
    {
        $this->fakeSupabase();
        $token = $this->sellerToken();

        foreach (['cart-1', 'cart-10'] as $key) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/sales', [
                    'clientSaleKey' => $key,
                    'items' => [['product_id' => 'p-2', 'quantity' => 1, 'unit_price' => 2500]],
                ])
                ->assertStatus(201)
                ->assertJsonPath('duplicate', false);
        }

        $this->assertSame(3.0, $this->stockOf('p-2'));
        $this->assertCount(2, $this->sales);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/sales', [
                'clientSaleKey' => 'invalid key',
                'items' => [['product_id' => 'p-2', 'quantity' => 1, 'unit_price' => 2500]],
            ])
            ->assertStatus(400)
            ->assertJsonPath('code', 'INVALID_CLIENT_SALE_KEY');

        $this->assertSame(3.0, $this->stockOf('p-2'));
        $this->assertCount(2, $this->sales);
    }

    #[Test]
    public function fractional_quantities_and_negative_allocations_leave_stock_unchanged(): void
    {
        $this->fakeSupabase();
        $token = $this->sellerToken();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/sales', [
                'clientSaleKey' => 'fractional-cart',
                'items' => [['product_id' => 'p-2', 'quantity' => 1.5, 'unit_price' => 2500]],
            ])
            ->assertStatus(400)
            ->assertJsonPath('code', 'INVALID_ITEMS');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/sales', [
                'clientSaleKey' => 'negative-allocation-cart',
                'items' => [[
                    'product_id' => 'p-2',
                    'quantity' => 2,
                    'unit_price' => 2500,
                    'allocations' => [
                        ['fridge_id' => null, 'quantity' => -1],
                        ['fridge_id' => 'fridge-1', 'quantity' => 3],
                    ],
                ]],
            ])
            ->assertStatus(422);

        $this->assertSame(5.0, $this->stockOf('p-2'));
        $this->assertSame([], $this->sales);
        $this->assertSame([], $this->saleItems);
        $this->assertSame([], $this->allocations);
    }

    #[Test]
    public function legacy_sale_allocations_are_backfilled_before_a_quantity_increase(): void
    {
        $this->fakeSupabase();
        $token = $this->sellerToken();
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/sales', [
                'clientSaleKey' => 'legacy-allocation-cart',
                'items' => [['product_id' => 'p-2', 'quantity' => 1, 'unit_price' => 2500]],
            ])
            ->assertStatus(201)
            ->json('sale.id');
        $lineId = $this->saleItems[0]['id'];
        $this->allocations = [];

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 2, 'unit_price' => 2500]],
            ])
            ->assertOk()
            ->assertJsonPath('stock_updates.0.stock', 3);

        $this->assertSame(3.0, $this->stockOf('p-2'));
        $this->assertCount(1, $this->allocations);
        $this->assertNull($this->allocations[0]['fridge_id']);
        $this->assertSame(2.0, (float) $this->allocations[0]['quantity']);
    }

    #[Test]
    public function a_multi_line_edit_pools_returned_fridge_units_without_changing_total_stock(): void
    {
        $this->fakeSupabase();
        $this->fridgeStock[0]['quantity'] = 3.0;
        $token = $this->sellerToken();
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/sales', [
                'clientSaleKey' => 'pooled-edit-cart',
                'items' => [
                    [
                        'product_id' => 'p-1', 'quantity' => 2, 'unit_price' => 1500,
                        'allocations' => [['fridge_id' => 'fridge-1', 'quantity' => 2]],
                    ],
                    [
                        'product_id' => 'p-1', 'quantity' => 1, 'unit_price' => 1500,
                        'allocations' => [['fridge_id' => null, 'quantity' => 1]],
                    ],
                ],
            ])
            ->assertStatus(201)
            ->json('sale.id');
        $firstLine = $this->saleItems[0]['id'];
        $secondLine = $this->saleItems[1]['id'];
        $this->assertSame(7.0, $this->stockOf('p-1'));
        $this->assertSame(1.0, $this->fridgeQty('fridge-1', 'p-1'));

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [
                    ['id' => $firstLine, 'quantity' => 1, 'unit_price' => 1500],
                    ['id' => $secondLine, 'quantity' => 2, 'unit_price' => 1500],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('sale.total_amount', 4500)
            ->assertJsonPath('stock_updates.0.stock', 7);

        $this->assertSame(7.0, $this->stockOf('p-1'));
        $this->assertSame(1.0, $this->fridgeQty('fridge-1', 'p-1'));
        $this->assertSame(3.0, (float) array_sum(array_column($this->allocations, 'quantity')));
    }

    #[Test]
    public function sale_creation_and_a_no_op_edit_use_the_same_money_rounding(): void
    {
        $this->fakeSupabase();
        $token = $this->sellerToken();
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/sales', [
                'clientSaleKey' => 'rounding-cart',
                'items' => [['product_id' => 'p-2', 'quantity' => 3, 'unit_price' => 0.333]],
            ])
            ->assertStatus(201)
            ->assertJsonPath('sale.total_amount', 1)
            ->json('sale.id');
        $lineId = $this->saleItems[0]['id'];

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 3, 'unit_price' => 0.333]],
            ])
            ->assertOk()
            ->assertJsonPath('sale.total_amount', 1);

        $this->assertSame(2.0, $this->stockOf('p-2'));
        $this->assertSame(1.0, (float) $this->saleItems[0]['total_price']);
    }

    #[Test]
    public function a_failed_atomic_sale_leaves_no_sale_or_stock_change(): void
    {
        $this->fakeSupabase();
        $this->rpcFailures['create_business_sale'] = 1;

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'clientSaleKey' => 'failed-cart',
                'items' => [[
                    'product_id' => 'p-2',
                    'quantity' => 2,
                    'unit_price' => 2500,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SALE_STOCK_ERROR');

        $this->assertSame(5.0, $this->stockOf('p-2'));
        $this->assertSame([], $this->sales);
        $this->assertSame([], $this->saleItems);
    }

    #[Test]
    public function sale_quantity_edits_move_only_the_difference_and_price_edits_do_not_move_stock(): void
    {
        $this->fakeSupabase();
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'clientSaleKey' => 'edit-cart',
                'items' => [[
                    'product_id' => 'p-2',
                    'quantity' => 2,
                    'unit_price' => 2500,
                ]],
            ])
            ->assertStatus(201)
            ->json('sale.id');
        $lineId = $this->saleItems[0]['id'];

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 4, 'unit_price' => 2500]],
            ])
            ->assertOk()
            ->assertJsonPath('sale.sale_items.0.quantity', 4)
            ->assertJsonPath('sale.total_amount', 10000)
            ->assertJsonPath('stock_updates.0.stock', 1);
        $this->assertSame(1.0, $this->stockOf('p-2'));

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 1, 'unit_price' => 3000]],
            ])
            ->assertOk()
            ->assertJsonPath('sale.total_amount', 3000)
            ->assertJsonPath('stock_updates.0.stock', 4);
        $this->assertSame(4.0, $this->stockOf('p-2'));

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 1, 'unit_price' => 3200]],
            ])
            ->assertOk()
            ->assertJsonPath('sale.total_amount', 3200);
        $this->assertSame(4.0, $this->stockOf('p-2'));
        $this->assertSame(3, collect($this->rpcCalls)->where('fn', 'edit_pos_sale')->count());
        $this->assertSame([], array_values(array_filter(
            $this->restWrites,
            fn ($write) => in_array($write['table'], ['sales', 'sale_items', 'products'], true)
        )));
    }

    #[Test]
    public function an_atomic_sale_edit_failure_rolls_back_the_quantity_and_stock(): void
    {
        $this->fakeSupabase();
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'items' => [[
                    'product_id' => 'p-2',
                    'quantity' => 1,
                    'unit_price' => 2500,
                ]],
            ])
            ->assertStatus(201)
            ->json('sale.id');
        $lineId = $this->saleItems[0]['id'];
        $this->rpcFailures['edit_pos_sale'] = 1;

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 2, 'unit_price' => 2500]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'STOCK_ISSUES');

        $this->assertSame(4.0, $this->stockOf('p-2'));
        $this->assertSame(1.0, (float) $this->saleItems[0]['quantity']);
        $this->assertSame(2500.0, (float) $this->sales[0]['total_amount']);
    }

    #[Test]
    public function scanned_sale_quantity_cannot_be_edited_but_its_price_can(): void
    {
        $this->fakeSupabase();
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', [
                'product_id' => 'p-1',
                'qr_token' => 'A001',
                'client_ref' => self::CLIENT_REF,
            ])
            ->assertStatus(201);
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'clientSaleKey' => self::CLIENT_REF,
                'items' => [[
                    'product_id' => 'p-1',
                    'quantity' => 1,
                    'unit_price' => 1500,
                    'item_ids' => ['11111111-1111-4111-8111-111111111111'],
                ]],
            ])
            ->assertStatus(201)
            ->json('sale.id');
        $lineId = $this->saleItems[0]['id'];

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 2, 'unit_price' => 1500]],
            ]);
        $this->assertSame(422, $response->status(), $response->content() . ' RPC errors: ' . json_encode($this->rpcErrors) . ' RPC calls: ' . json_encode($this->rpcCalls));
        $response->assertJsonPath('code', 'STOCK_ISSUES');
        $this->assertSame(9.0, $this->stockOf('p-1'));
        $this->assertSame(1.0, (float) $this->saleItems[0]['quantity']);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 1, 'unit_price' => 1600]],
            ])
            ->assertOk()
            ->assertJsonPath('sale.total_amount', 1600);
        $this->assertSame(9.0, $this->stockOf('p-1'));
        $this->assertSame('sold', $this->itemStatus('11111111-1111-4111-8111-111111111111'));
    }

    #[Test]
    public function editing_a_fridge_sale_returns_and_consumes_its_original_source(): void
    {
        $this->fakeSupabase();
        $this->fridgeStock[0]['quantity'] = 3.0;
        $saleId = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'clientSaleKey' => 'fridge-edit-cart',
                'items' => [[
                    'product_id' => 'p-1',
                    'quantity' => 2,
                    'unit_price' => 1500,
                    'allocations' => [['fridge_id' => 'fridge-1', 'quantity' => 2]],
                ]],
            ])
            ->assertStatus(201)
            ->json('sale.id');
        $lineId = $this->saleItems[0]['id'];
        $this->assertSame(8.0, $this->stockOf('p-1'));
        $this->assertSame(1.0, $this->fridgeQty('fridge-1', 'p-1'));

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 1, 'unit_price' => 1500]],
            ])
            ->assertOk();
        $this->assertSame(9.0, $this->stockOf('p-1'));
        $this->assertSame(2.0, $this->fridgeQty('fridge-1', 'p-1'));

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->putJson('/api/sales/' . $saleId, [
                'sale_items' => [['id' => $lineId, 'quantity' => 3, 'unit_price' => 1500]],
            ])
            ->assertOk()
            ->assertJsonPath('stock_updates.0.stock', 7);
        $this->assertSame(7.0, $this->stockOf('p-1'));
        $this->assertSame(0.0, $this->fridgeQty('fridge-1', 'p-1'));
        $this->assertSame(3.0, (float) array_sum(array_column($this->allocations, 'quantity')));
    }

    /* ------------------------------------------------------------------ */
    /* 5-6. Fridge / freezer transfers                                     */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function scanning_into_a_fridge_moves_one_item_without_changing_business_stock(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/in', ['fridge_id' => 'fridge-1', 'product_id' => 'p-1', 'qr_token' => 'A001'])
            ->assertStatus(201)
            ->assertJsonPath('result.location', 'fridge')
            ->assertJsonPath('result.fridge_quantity', 2);

        $this->assertSame('fridge', $this->itemLocation('11111111-1111-4111-8111-111111111111'));
        $this->assertSame(2.0, $this->fridgeQty('fridge-1', 'p-1'));
        $this->assertSame(10.0, $this->stockOf('p-1'), 'A transfer never changes Business Stock.');
    }

    #[Test]
    public function scanning_out_of_a_fridge_returns_the_item_to_outside_stock(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/out', ['fridge_id' => 'fridge-1', 'product_id' => 'p-1', 'qr_token' => 'FR001'])
            ->assertStatus(201)
            ->assertJsonPath('result.location', 'outside')
            ->assertJsonPath('result.fridge_quantity', 0);

        $this->assertSame('outside', $this->itemLocation('66666666-6666-4666-8666-666666666666'));
        $this->assertSame(10.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function an_item_cannot_be_removed_from_a_fridge_it_is_not_in(): void
    {
        $this->fakeSupabase();

        // 66666666-6666-4666-8666-666666666666 lives in fridge-1, not fridge-2.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/out', ['fridge_id' => 'fridge-2', 'product_id' => 'p-1', 'qr_token' => 'FR001'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'FRIDGE_MISMATCH']);

        // An outside item cannot be removed from a fridge either.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/out', ['fridge_id' => 'fridge-1', 'product_id' => 'p-1', 'qr_token' => 'A002'])
            ->assertStatus(422);

        $this->assertSame(1.0, $this->fridgeQty('fridge-1', 'p-1'));
        $this->assertSame(10.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function an_item_already_in_one_fridge_cannot_be_added_to_another(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/in', ['fridge_id' => 'fridge-2', 'product_id' => 'p-1', 'qr_token' => 'FR001'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'FRIDGE_MISMATCH']);

        $this->assertSame('fridge-1', $this->items[$this->itemIndex('66666666-6666-4666-8666-666666666666')]['fridge_id']);
        $this->assertSame(0.0, $this->fridgeQty('fridge-2', 'p-1'));
    }

    #[Test]
    public function two_fridges_are_tracked_separately(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/in', ['fridge_id' => 'fridge-2', 'product_id' => 'p-1', 'qr_token' => 'A001'])
            ->assertStatus(201);

        $this->assertSame(1.0, $this->fridgeQty('fridge-1', 'p-1'));
        $this->assertSame(1.0, $this->fridgeQty('fridge-2', 'p-1'));
        $this->assertSame(10.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function a_sold_item_cannot_be_transferred_into_a_fridge(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/fridge/in', ['fridge_id' => 'fridge-1', 'product_id' => 'p-1', 'qr_token' => 'SOLD01'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'ITEM_SOLD']);

        $this->assertSame(1.0, $this->fridgeQty('fridge-1', 'p-1'));
    }

    /* ------------------------------------------------------------------ */
    /* 7. Order page global scanning                                       */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function order_scanning_identifies_the_product_without_any_selection(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'A001'])
            ->assertOk()
            ->assertJsonPath('product.id', 'p-1')
            ->assertJsonPath('product.name', 'Coca-Cola')
            ->assertJsonPath('product.expected_selling_price', 1500)
            ->assertJsonPath('item.location', 'outside');

        $this->assertSame('in_stock', $this->itemStatus('11111111-1111-4111-8111-111111111111'), 'Adding to an order cart must not reserve or sell.');
        $this->assertSame(10.0, $this->stockOf('p-1'), 'Order scanning never moves stock.');
    }

    #[Test]
    public function order_scanning_maps_each_item_to_its_own_product_line(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'A001'])
            ->assertOk()
            ->assertJsonPath('product.id', 'p-1');

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'A002'])
            ->assertOk()
            ->assertJsonPath('product.id', 'p-1');

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'B001'])
            ->assertOk()
            ->assertJsonPath('product.id', 'p-2')
            ->assertJsonPath('product.name', 'Water');
    }

    #[Test]
    public function order_scanning_rejects_an_item_already_in_the_cart(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'A001', 'cart_item_ids' => ['11111111-1111-4111-8111-111111111111']])
            ->assertStatus(409)
            ->assertJsonFragment(['code' => 'ITEM_DUPLICATE']);
    }

    #[Test]
    public function order_scanning_rejects_unknown_sold_reserved_and_foreign_items(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'NO-SUCH-CODE'])
            ->assertStatus(404)
            ->assertJsonFragment(['code' => 'QR_UNKNOWN']);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'SOLD01'])
            ->assertStatus(409)
            ->assertJsonFragment(['code' => 'ITEM_SOLD']);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'OTHER01'])
            ->assertStatus(404)
            ->assertJsonFragment(['code' => 'QR_UNKNOWN']);

        // Claimed by an open sale cart elsewhere.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A003', 'client_ref' => 'other-cart'])
            ->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'A003'])
            ->assertStatus(409)
            ->assertJsonFragment(['code' => 'ITEM_RESERVED']);
    }

    /* ------------------------------------------------------------------ */
    /* 12-13. Security, scope and the scanner setting                      */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function item_tracking_is_scoped_to_the_business_and_branch(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'OTHER01'])
            ->assertStatus(404)
            ->assertJsonFragment(['code' => 'QR_UNKNOWN']);

        // Tracked unit of a product that lives in another branch: the item is
        // known, but it is not sellable in this branch context.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/order/scan', ['qr_token' => 'BR2-01'])
            ->assertStatus(404)
            ->assertJsonFragment(['code' => 'PRODUCT_UNAVAILABLE']);
    }

    #[Test]
    public function scanner_operations_are_refused_when_the_feature_is_off(): void
    {
        $this->fakeSupabase(false);

        $calls = [
            ['post', '/api/scanner/receiving/start', ['product_id' => 'p-1'], $this->adminToken()],
            ['post', '/api/scanner/sale/scan', ['product_id' => 'p-1', 'qr_token' => 'A001', 'client_ref' => self::CLIENT_REF], $this->sellerToken()],
            ['post', '/api/scanner/fridge/in', ['fridge_id' => 'fridge-1', 'product_id' => 'p-1', 'qr_token' => 'A001'], $this->sellerToken()],
            ['post', '/api/scanner/order/scan', ['qr_token' => 'A001'], $this->sellerToken()],
            ['get', '/api/scanner/identify?qr_token=A001', [], $this->sellerToken()],
        ];

        foreach ($calls as [$verb, $url, $body, $token]) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->json($verb, $url, $body)
                ->assertStatus(403)
                ->assertJsonFragment(['code' => 'FEATURE_DISABLED']);
        }

        $this->assertSame([], $this->rpcCalls, 'Nothing may reach the database while the module is off.');
        $this->assertSame('in_stock', $this->itemStatus('11111111-1111-4111-8111-111111111111'));
        $this->assertSame(10.0, $this->stockOf('p-1'));
    }

    #[Test]
    public function a_scanned_sale_is_refused_when_the_feature_is_off(): void
    {
        $this->fakeSupabase(false);

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/sales', [
                'items' => [[
                    'product_id' => 'p-1',
                    'quantity' => 1,
                    'unit_price' => 1500,
                    'item_ids' => ['11111111-1111-4111-8111-111111111111'],
                ]],
            ])
            ->assertStatus(403)
            ->assertJsonFragment(['code' => 'FEATURE_DISABLED']);

        $this->assertSame(10.0, $this->stockOf('p-1'));
        $this->assertSame([], $this->sales);
    }

    #[Test]
    public function a_product_of_another_business_cannot_be_scanned(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->postJson('/api/scanner/sale/scan', [
                'product_id' => 'p-foreign',
                'qr_token' => 'A001',
                'client_ref' => self::CLIENT_REF,
            ])
            ->assertStatus(404)
            ->assertJsonFragment(['code' => 'PRODUCT_NOT_FOUND']);
    }

    #[Test]
    public function verification_reconciles_tracked_units_with_the_stock_ledger(): void
    {
        $this->fakeSupabase();

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->getJson('/api/scanner/verify')
            ->assertOk();

        $rows = collect($response->json('products'))->keyBy('product_id');

        // Tracked units: A001-A003 outside + FR001 in a fridge = 4 of 10 stock.
        $this->assertSame(3, $rows['p-1']['outside_items']);
        $this->assertSame(1, $rows['p-1']['fridge_items']);
        $this->assertSame(4, $rows['p-1']['tracked_items']);
        $this->assertFalse($rows['p-1']['consistent']);

        // An untracked product is not flagged: it legitimately has no item rows.
        $this->assertTrue($rows['p-untracked']['consistent']);
        $this->assertSame(0, $rows['p-untracked']['tracked_items']);
    }

    #[Test]
    public function identifying_a_token_returns_the_unit_and_its_location(): void
    {
        $this->fakeSupabase();

        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->getJson('/api/scanner/identify?qr_token=FR001')
            ->assertOk()
            ->assertJsonPath('item.location', 'fridge')
            ->assertJsonPath('item.fridge_name', 'Main Fridge')
            ->assertJsonPath('product.id', 'p-1');

        // The dmk1: prefix and a printed label URL both resolve to the token.
        $this->withHeader('Authorization', 'Bearer ' . $this->sellerToken())
            ->getJson('/api/scanner/identify?qr_token=dmk1:A001')
            ->assertOk()
            ->assertJsonPath('item.id', '11111111-1111-4111-8111-111111111111');
    }
}
