<?php

use App\Models\Customer;
use App\Models\Installment;
use App\Models\InstallmentItem;

it('filters dashboard figures by month and year', function () {
    $this->travelTo('2026-06-15');
    $merchant = actingAsMerchant();
    $customer = Customer::factory()->forMerchant($merchant)->create();
    $installment = Installment::factory()->forCustomer($customer)->create([
        'user_id' => $merchant->id,
        'status' => 'active',
    ]);
    $factory = InstallmentItem::factory()->forInstallment($installment);
    $factory->create(['amount' => 100, 'due_date' => '2026-05-10', 'status' => 'overdue', 'paid_at' => null]);
    $factory->create(['amount' => 200, 'due_date' => '2026-06-30', 'status' => 'pending', 'paid_at' => null]);
    $factory->create(['amount' => 400, 'due_date' => '2025-03-01', 'status' => 'paid', 'paid_amount' => 400, 'paid_at' => '2026-05-20']);

    $this->getJson('/api/dashboard?year=2026&month=5')->assertOk()
        ->assertJsonPath('data.outstanding', fn ($value) => (float) $value === 100.0)
        ->assertJsonPath('data.totalCollected', fn ($value) => (float) $value === 400.0)
        ->assertJsonPath('data.overdue', 1);

    $this->getJson('/api/dashboard?year=2026')->assertOk()
        ->assertJsonPath('data.outstanding', fn ($value) => (float) $value === 300.0);

    $this->getJson('/api/dashboard?year=2024')->assertOk()
        ->assertJsonPath('data.totalInstallments', 0);

    $this->getJson('/api/dashboard')->assertOk()
        ->assertJsonPath('data.period', null)
        ->assertJsonPath('data.outstanding', fn ($value) => (float) $value === 300.0);
});
