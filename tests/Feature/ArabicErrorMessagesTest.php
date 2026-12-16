<?php

it('returns validation errors in Arabic', function () {
    actingAsMerchant();

    $response = $this->postJson('/api/installment-create', [])->assertStatus(422);

    expect($response->json('message'))->toBe('حقل العميل مطلوب.');
});

it('returns framework errors in Arabic', function () {
    $this->getJson('/api/installment-list')
        ->assertStatus(401)
        ->assertJsonPath('message', 'غير مصرح، يرجى تسجيل الدخول');

    $this->getJson('/api/no-such-route')
        ->assertStatus(404)
        ->assertJsonPath('message', 'العنصر المطلوب غير موجود');
});
