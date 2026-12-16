<?php

use App\Models\Customer;
use App\Models\Installment;
use App\Models\InstallmentItem;
use App\Services\InstallmentService;

it('lists partially paid items, including late ones marked overdue', function () {
    $merchant = actingAsMerchant();
    $customer = Customer::factory()->forMerchant($merchant)->create();
    $installment = Installment::factory()->forCustomer($customer)->create([
        'user_id' => $merchant->id,
        'status' => 'active',
    ]);
    $factory = InstallmentItem::factory()->forInstallment($installment);

    $upcoming = $factory->create([
        'amount' => 500, 'paid_amount' => 200, 'paid_at' => null,
        'status' => 'partial', 'due_date' => now()->addMonth()->toDateString(),
    ]);
    $late = $factory->create([
        'amount' => 500, 'paid_amount' => 100, 'paid_at' => null,
        'status' => 'overdue', 'due_date' => now()->subDays(5)->toDateString(),
    ]);
    $factory->create([
        'amount' => 500, 'paid_amount' => null, 'paid_at' => null, 'status' => 'pending',
    ]);
    $factory->create([
        'amount' => 500, 'paid_amount' => 500, 'paid_at' => now(), 'status' => 'paid',
    ]);

    $service = app(InstallmentService::class);

    expect($service->getPartialItems($merchant)->pluck('id')->all())->toBe([$late->id, $upcoming->id])
        ->and($service->getDashboardAnalytics($merchant)['partial'])->toBe(2);

    $this->getJson('/api/installment-partial')->assertOk()->assertJsonCount(2, 'data');
});
