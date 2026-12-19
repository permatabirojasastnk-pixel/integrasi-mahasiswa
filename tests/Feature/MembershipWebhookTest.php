<?php

namespace Tests\Feature;

use App\Models\Mahasiswa;
use App\Models\Membership;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MembershipWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function seedBase(): array
    {
        $mahasiswa = Mahasiswa::create([
            'nim' => '230001',
            'nama' => 'Ayu Lestari',
            'angkatan' => 2023,
            'jurusan' => 'Teknologi Informasi',
        ]);

        $basic = MembershipPlan::create([
            'nama' => 'Basic',
            'harga' => 10000,
            'durasi_hari' => 30,
        ]);

        $premium = MembershipPlan::create([
            'nama' => 'Premium',
            'harga' => 20000,
            'durasi_hari' => 30,
        ]);

        return [$mahasiswa, $basic, $premium];
    }

    private function makeSignature(string $orderId, string $statusCode, string $grossAmount): string
    {
        return hash('sha512', $orderId.$statusCode.$grossAmount.config('services.midtrans.server_key'));
    }

    public function test_rest_mahasiswa_plans_and_create_membership_pending(): void
    {
        [$mahasiswa, , $premium] = $this->seedBase();

        $this->getJson('/api/mahasiswa')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.nim', '230001');

        $this->getJson('/api/membership-plans')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('1.nama', 'Premium')
            ->assertJsonPath('1.harga', 20000);

        $create = $this->postJson('/api/memberships', [
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
        ]);

        $create->assertStatus(201)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('mahasiswa.nim', '230001')
            ->assertJsonPath('plan.nama', 'Premium')
            ->assertJsonPath('start_date', null)
            ->assertJsonPath('end_date', null);

        $membershipId = $create->json('id');

        $this->getJson("/api/memberships/{$membershipId}")
            ->assertOk()
            ->assertJsonPath('id', $membershipId)
            ->assertJsonPath('status', 'pending');
    }

    public function test_create_snap_transaction_uses_plan_price_and_persists_snap_token(): void
    {
        [$mahasiswa, , $premium] = $this->seedBase();

        $membership = Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
            'status' => 'pending',
        ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'fake-snap-token-123',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/fake-snap-token-123',
            ], 201),
        ]);

        $response = $this->postJson("/api/memberships/{$membership->id}/snap", [
            'gross_amount' => 1, // must be ignored in favor of plan price
        ]);

        $response->assertOk()
            ->assertJsonPath('gross_amount', 20000)
            ->assertJsonPath('snap_token', 'fake-snap-token-123')
            ->assertJsonPath('redirect_url', 'https://app.sandbox.midtrans.com/snap/v2/vtweb/fake-snap-token-123');

        $orderId = $response->json('order_id');
        $this->assertMatchesRegularExpression('/^MEM-'.$membership->id.'-\d+$/', $orderId);

        Http::assertSent(function (Request $request) use ($orderId) {
            $expectedAuth = 'Basic '.base64_encode(config('services.midtrans.server_key').':');

            return $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
                && $request->header('Authorization') === [$expectedAuth]
                && $request['transaction_details']['order_id'] === $orderId
                && $request['transaction_details']['gross_amount'] === 20000
                && $request['customer_details']['first_name'] === 'Ayu Lestari';
        });

        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'order_id' => $orderId,
            'snap_token' => 'fake-snap-token-123',
            'status' => 'pending',
        ]);
    }

    public function test_webhook_rejects_invalid_signature_with_403_without_changing_data(): void
    {
        [$mahasiswa, , $premium] = $this->seedBase();

        $membership = Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
            'status' => 'pending',
            'order_id' => 'MEM-1-1700000001',
        ]);

        $response = $this->postJson('/api/webhooks/midtrans', [
            'order_id' => $membership->order_id,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid-signature',
        ]);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Invalid signature']);

        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'status' => 'pending',
            'start_date' => null,
            'end_date' => null,
        ]);
    }

    public function test_webhook_activates_membership_on_valid_settlement_notification(): void
    {
        Carbon::setTestNow('2026-12-19 10:00:00');
        [$mahasiswa, , $premium] = $this->seedBase();

        $membership = Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
            'status' => 'pending',
            'order_id' => 'MEM-1-1700000002',
        ]);

        $response = $this->postJson('/api/webhooks/midtrans', [
            'order_id' => $membership->order_id,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'signature_key' => $this->makeSignature($membership->order_id, '200', '20000.00'),
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Notification processed')
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('membership.status', 'active')
            ->assertJsonPath('membership.start_date', '2026-12-19')
            ->assertJsonPath('membership.end_date', '2027-01-18');

        Carbon::setTestNow();
    }

    public function test_webhook_duplicate_success_notification_is_idempotent(): void
    {
        Carbon::setTestNow('2026-12-19 10:00:00');
        [$mahasiswa, , $premium] = $this->seedBase();

        $membership = Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
            'status' => 'pending',
            'order_id' => 'MEM-1-1700000003',
        ]);

        $payload = [
            'order_id' => $membership->order_id,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'signature_key' => $this->makeSignature($membership->order_id, '200', '20000.00'),
        ];

        $this->postJson('/api/webhooks/midtrans', $payload)->assertOk();

        // Advance time by 5 days and replay the same notification
        Carbon::setTestNow(now()->addDays(5));

        $replay = $this->postJson('/api/webhooks/midtrans', $payload);

        $replay->assertOk()
            ->assertJsonPath('message', 'Notification already processed')
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('membership.status', 'active')
            ->assertJsonPath('membership.start_date', '2026-12-19')
            ->assertJsonPath('membership.end_date', '2027-01-18');

        Carbon::setTestNow();
    }

    public function test_webhook_returns_404_when_order_id_not_found_without_modifying_other_memberships(): void
    {
        [$mahasiswa, , $premium] = $this->seedBase();

        $existing = Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
            'status' => 'pending',
            'order_id' => 'MEM-1-1700000004',
        ]);

        $unknownOrderId = 'MEM-99999-0000000000';

        $response = $this->postJson('/api/webhooks/midtrans', [
            'order_id' => $unknownOrderId,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature($unknownOrderId, '200', '20000.00'),
        ]);

        $response->assertStatus(404)
            ->assertJson(['message' => 'Order not found']);

        $this->assertDatabaseHas('memberships', [
            'id' => $existing->id,
            'status' => 'pending',
        ]);
    }

    public function test_webhook_handles_capture_fraud_challenge_and_expire_status(): void
    {
        [$mahasiswa, $basic] = $this->seedBase();

        $membership = Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $basic->id,
            'status' => 'pending',
            'order_id' => 'MEM-1-1700000005',
        ]);

        // capture + fraud_status=challenge must NOT activate
        $this->postJson('/api/webhooks/midtrans', [
            'order_id' => $membership->order_id,
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'transaction_status' => 'capture',
            'fraud_status' => 'challenge',
            'signature_key' => $this->makeSignature($membership->order_id, '200', '10000.00'),
        ])->assertOk()
            ->assertJsonPath('membership.status', 'pending');

        // expire sets status to expired
        $this->postJson('/api/webhooks/midtrans', [
            'order_id' => $membership->order_id,
            'status_code' => '202',
            'gross_amount' => '10000.00',
            'transaction_status' => 'expire',
            'signature_key' => $this->makeSignature($membership->order_id, '202', '10000.00'),
        ])->assertOk()
            ->assertJsonPath('membership.status', 'expired');
    }

    public function test_graphql_queries_mahasiswa_with_memberships_and_plans(): void
    {
        [$mahasiswa, , $premium] = $this->seedBase();

        Membership::create([
            'mahasiswa_id' => $mahasiswa->id,
            'membership_plan_id' => $premium->id,
            'status' => 'active',
            'start_date' => '2026-12-19',
            'end_date' => '2027-01-18',
            'order_id' => 'MEM-1-1700000006',
        ]);

        $gql = $this->postJson('/graphql', [
            'query' => <<<'GQL'
query MahasiswaDanMembership($id: ID!) {
    membershipPlans {
        id
        nama
        harga
        durasi_hari
    }
    mahasiswa(id: $id) {
        id
        nim
        nama
        memberships {
            id
            status
            order_id
            start_date
            end_date
            plan {
                nama
                harga
            }
        }
    }
}
GQL,
            'variables' => ['id' => $mahasiswa->id],
        ]);

        $gql->assertOk()
            ->assertJsonCount(2, 'data.membershipPlans')
            ->assertJsonPath('data.mahasiswa.nim', '230001')
            ->assertJsonPath('data.mahasiswa.memberships.0.status', 'active')
            ->assertJsonPath('data.mahasiswa.memberships.0.plan.nama', 'Premium')
            ->assertJsonPath('data.mahasiswa.memberships.0.plan.harga', 20000);
    }
}
