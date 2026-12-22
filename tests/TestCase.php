<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** @var array<int, int> store id => a customer in it */
    private array $someone = [];

    /**
     * A customer to make a sale out to.
     *
     * Every sale is attached to a customer, so a test that only cares about the goods still needs somebody to sell
     * to. This makes one per store the first time it is asked for and hands back the same one after that.
     */
    protected function someCustomer(?int $storeId = null): int
    {
        $storeId ??= (int) DB::table('stores')->orderBy('id')->value('id');

        return $this->someone[$storeId] ??= (int) DB::table('customers')->insertGetId([
            'store_id' => $storeId,
            'name' => 'Counter Customer',
            'first_name' => 'Counter',
            'last_name' => 'Customer',
            'phone' => '0800'.str_pad((string) $storeId, 7, '0', STR_PAD_LEFT),
            // Room to owe, so a test about credit is not stopped at the limit before it starts.
            'credit_limit' => 100_000_000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
